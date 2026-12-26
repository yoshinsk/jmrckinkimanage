<?php
// Path: src/Club/ClubFeeParts.php
// 機能: N61。同じ請求に含まれる年会費と入会金を、事務局が入金番号ごとに指定して検算する。
declare(strict_types=1);
namespace Jmrc\Club;

use Jmrc\Auth\HttpFailure;
use Jmrc\Operations\AccountingWorkflow;
use PDO;

require_once __DIR__.'/../Operations/AccountingWorkflow.php';

final class ClubFeeParts
{
    public function __construct(private readonly PDO $db,private readonly array $config){}

    private function query(string $sql,array $args):\PDOStatement
    {
        $s=$this->db->prepare($sql);
        $s->execute($args);
        return $s;
    }

    /** 事務局の明示権限と入金記録権限の両方が必要。リンクの表示と直接アクセスを同じ条件にする。 */
    public function allowed(int $actor,bool $lock=false):bool
    {
        return (new ClubOfficeRecords($this->db,$this->config))->allowed($actor,$lock)
            && (new ClubDuties($this->db))->allowed($actor,'record');
    }

    /** 別請求の追加入会金や返金不足分は対象外。内訳は入力された順ではなく、入金記録の日時と入金番号の順に確認する。 */
    public function inspect(int $actor,int $intake,?array $input=null,bool $save=false):array
    {
        $enabled=($this->config['club_fee_parts_enabled']??false)===true;
        if($save&&(!$enabled||!ClubIntakePolicy::enabled($this->config))){
            throw new HttpFailure(409,'内訳の正式保存はまだ開始していません。');
        }
        $this->db->beginTransaction();
        try{
            if(!$this->allowed($actor,$save)){throw new HttpFailure(403,'事務局の入金担当者だけが確認できます。');}
            $lock=$save?' FOR UPDATE':'';
            $bill=$this->query("SELECT t.id,t.year,t.annual_yen,t.joining_yen,c.invoice_line_id,i.account_id
                FROM portal_club_intakes t JOIN portal_club_charges c ON c.club_year_id=t.club_year_id
                JOIN portal_invoices i ON i.id=c.invoice_id AND i.payer_club_year_id=c.club_year_id
                JOIN portal_invoice_lines l ON l.id=c.invoice_line_id AND l.invoice_id=i.id AND l.club_year_id=c.club_year_id
                WHERE t.id=? AND t.review_state='linked' AND t.annual_yen>0 AND t.joining_yen>0
                  AND i.payer_user_id IS NULL AND i.status IN ('issued','finalized') AND l.purpose_code='club_fee'
                  AND l.amount_yen=c.amount_yen AND c.amount_yen=t.annual_yen+t.joining_yen".$lock,[$intake])
                ->fetch(PDO::FETCH_ASSOC);
            if(!$bill){throw new HttpFailure(404,'年会費と入会金を一緒に請求した明細がありません。');}
            $line=(int)$bill['invoice_line_id'];
            $payments=$this->query("SELECT p.id,p.amount_yen,p.status,p.account_id,p.received_at,p.confirmed_at,p.passbook_on,
                    p.source_type,a.id AS allocation_id,a.amount_yen AS applied,a.reverses_id,
                    DATE(p.received_at+INTERVAL 9 HOUR) AS paid_on,DATE(p.confirmed_at+INTERVAL 9 HOUR) AS confirmed_on
                FROM portal_allocations a JOIN portal_payments p ON p.id=a.payment_id
                WHERE a.invoice_line_id=? ORDER BY p.received_at,p.id,a.id".$lock,[$line])->fetchAll(PDO::FETCH_ASSOC);
            if(!$payments){throw new HttpFailure(409,'入金確認後に内訳を指定できます。');}

            // 保留中の本番では新しい表を参照しない。照合結果を業務記録やセッションに残さない。
            $saved=$enabled?$this->query("SELECT * FROM portal_club_fee_parts WHERE invoice_line_id=?".$lock,[$line])
                ->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC):[];
            // N33と同じく銀行明細の日付を優先する。重複取込で日付が異なる場合は合算しない。
            foreach($payments as $index=>$payment){
                $days=$this->query("SELECT reviewed_date FROM portal_yucho_rows
                    WHERE (payment_id=? OR duplicate_payment_id=?) AND status IN ('confirmed','duplicate')".$lock,
                    [$payment['id'],$payment['id']])->fetchAll(PDO::FETCH_COLUMN);
                if($days){
                    if(count(array_unique($days))!==1||!$days[0]){
                        throw new HttpFailure(409,'銀行明細の入金日が一致しません。事務局で照合してください。');
                    }
                    $payments[$index]['paid_on']=$days[0];
                    $payments[$index]['bank_date']=true;
                }
            }
            $version=hash('sha256',json_encode([$bill,$payments,$saved,$enabled],JSON_THROW_ON_ERROR));
            if($input!==null&&($input['version']??null)!==$version){
                throw new HttpFailure(409,'入金または内訳が変わりました。画面を開き直してください。');
            }
            $annual=(int)$bill['annual_yen'];$joining=(int)$bill['joining_yen'];
            $rows=[];$pending=[];
            foreach($payments as $p){
                $id=(int)$p['id'];
                // 取消、未充当、まとめ振込、返金、日付が確定しない旧明細は、推測でどちらかに振り分けない。
                if($p['status']!=='confirmed'||!$p['confirmed_on']||$p['paid_on']>$p['confirmed_on']
                    ||$p['account_id']!=$bill['account_id']||$p['reverses_id']!==null||$p['applied']!=$p['amount_yen']
                    ||($p['source_type']==='manual'&&empty($p['bank_date'])&&$p['received_at']===$p['confirmed_at'])
                    ||$this->query('SELECT id FROM portal_allocations WHERE payment_id=? AND id<>? LIMIT 1'.$lock,[$id,$p['allocation_id']])->fetchColumn()
                    ||$this->query("SELECT id FROM portal_refunds WHERE payment_id=? AND status IN ('requested','approved','paid') LIMIT 1".$lock,[$id])->fetchColumn()){
                    throw new HttpFailure(409,'入金ID '.$id.' の日付、充当、訂正、返金を先に確認してください。内訳は保存していません。');
                }
                $part=$saved[$id]??null;
                if($part&&($part['allocation_id']!=$p['allocation_id']||$part['paid_on']!==$p['paid_on']||$part['received_yen']!=$p['applied'])){
                    throw new HttpFailure(409,'保存後に入金内容が変わりました。事務局で照合してください。');
                }
                $rows[$id]=['date'=>$p['paid_on'],'amount'=>(int)$p['applied'],'allocation'=>(int)$p['allocation_id'],'saved'=>(bool)$part];
                if(!$part){$pending[]=$id;continue;}
                $annual-=(int)$part['annual_yen'];$joining-=(int)$part['joining_yen'];
                $rows[$id]+=['annual'=>(int)$part['annual_yen'],'joining'=>(int)$part['joining_yen']];
            }
            if($annual<0||$joining<0||count($saved)+count($pending)!==count($rows)){
                throw new HttpFailure(409,'保存済みの内訳と請求が一致しません。事務局で照合してください。');
            }
            // 入力は未登録の入金の二つの金額だけ受け取る。残額・日付・対象金額はDBから決める。
            if($input!==null){
                $parts=$input['parts']??null;
                if(!$pending||!is_array($parts)||array_keys($parts)!==$pending){
                    throw new HttpFailure(409,'対象の入金を開き直してください。');
                }
                foreach($pending as $id){
                    $part=$parts[$id];
                    if(!is_array($part)){throw new HttpFailure(422,'内訳を入力してください。');}
                    $split=AccountingWorkflow::feeSplit(['annual_due'=>$annual,'joining_due'=>$joining,
                        'received'=>$rows[$id]['amount'],'paid_on'=>$rows[$id]['date'],
                        'annual'=>$part['annual']??null,'joining'=>$part['joining']??null]);
                    $annual=$split['annual_left'];$joining=$split['joining_left'];
                    $rows[$id]+=['annual'=>$split['annual'],'joining'=>$split['joining']];
                }
            }
            if($save){
                if(!$input||($input['checked']??null)!=='1'){throw new HttpFailure(422,'内訳を確認してください。');}
                // 入金番号と充当番号はともに一意。確認中の別担当者による上書きも認めない。
                foreach($pending as $id){
                    $row=$rows[$id];
                    $this->query('INSERT INTO portal_club_fee_parts(payment_id,allocation_id,invoice_line_id,paid_on,received_yen,annual_yen,joining_yen,recorded_by,recorded_at)
                        VALUES(?,?,?,?,?,?,?,?,UTC_TIMESTAMP(6))',[$id,$row['allocation'],$line,$row['date'],$row['amount'],$row['annual'],$row['joining'],$actor]);
                    $this->query("INSERT INTO portal_audit_events(actor_user_id,action,entity_type,entity_id,request_id,changes_redacted,occurred_at)
                        VALUES(?,'CLUB_FEE_PARTS_RECORDED','payment',?,?,'{}',UTC_TIMESTAMP(6))",[$actor,$id,bin2hex(random_bytes(16))]);
                }
            }
            $this->db->commit();
            return compact('bill','rows','annual','joining','pending','version','enabled');
        }catch(\Throwable $e){
            if($this->db->inTransaction()){$this->db->rollBack();}
            throw $e;
        }
    }
}
