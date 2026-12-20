<?php
// Path: src/Club/ClubOfficeRecords.php
// 機能: 事務局限定の登録日・クラブ備考と入金日の訂正。古い画面や別の請求からの上書きを防ぐ。
declare(strict_types=1);
namespace Jmrc\Club;

use Jmrc\Auth\HttpFailure;
use Jmrc\Card\SecretBox;
use PDO;

final class ClubOfficeRecords
{
    public function __construct(private readonly PDO $db, private readonly array $config) {}

    private function query(string $sql,array $args):\PDOStatement
    {
        $s=$this->db->prepare($sql);
        $s->execute($args);
        return $s;
    }

    /** 事務局を兼任する人も実際のOFFICE権限で判定。承認者・運営委員だけでは連絡先を開けない。 */
    public function allowed(int $actor,bool $lock=false):bool
    {
        return (bool)$this->query("SELECT g.id FROM portal_user_role_grants g
          JOIN users u ON u.id=g.user_id AND u.email_verified=1
          JOIN portal_account_controls c ON c.user_id=u.id AND c.status='active'
          JOIN portal_roles r ON r.id=g.role_id AND r.code='OFFICE'
          JOIN portal_role_permissions p ON p.role_id=r.id AND p.permission_code='club.registration.write'
          WHERE g.user_id=? AND g.scope_type='global' AND g.status='active'
          AND (g.approved_by IS NOT NULL OR g.bootstrap_approval_ref IS NOT NULL)
          AND g.revoked_at IS NULL AND g.valid_from<=UTC_TIMESTAMP(6)
          AND (g.valid_until IS NULL OR UTC_TIMESTAMP(6)<g.valid_until) LIMIT 1".($lock?' FOR UPDATE':''),[$actor])->fetchColumn();
    }

    /** 暦どおりに入力された日だけを受け付ける。過去の未入力欄を今日の日付で補わない。 */
    public static function day(mixed $value,bool $deadline=false):string
    {
        $zone=new \DateTimeZone('Asia/Tokyo');
        $today=(new \DateTimeImmutable('now',$zone))->format('Y-m-d');
        if(!is_string($value)||!preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/D',$value)
            ||\DateTimeImmutable::createFromFormat('!Y-m-d',$value,$zone)?->format('Y-m-d')!==$value
            ||($deadline?$value<$today:$value>$today)){
            throw new HttpFailure(422,$deadline?'不足分の支払期限に今日以降の日付を入力してください。':'今日までの正しい日付を入力してください。');
        }
        return $value;
    }

    /** 内部クラブIDの最初の年度行を共通の保存場所にする。別年度からも同じメモを読み書きする。 */
    private function anchor(int $intake,bool $lock):array
    {
        return $this->query("SELECT a.id,a.club_id,a.office_note_cipher,a.note_revision
            FROM portal_club_intakes i JOIN portal_club_years cy ON cy.id=i.club_year_id
            JOIN portal_club_years a ON a.club_id=cy.club_id
            WHERE i.id=? AND i.review_state='linked' ORDER BY a.id LIMIT 1".($lock?' FOR UPDATE':''),[$intake])
            ->fetch(PDO::FETCH_ASSOC)?:throw new HttpFailure(409,'クラブの照合を先に済ませてください。');
    }

    private function box():SecretBox
    {
        if(empty($this->config['data_key'])){throw new HttpFailure(503,'備考を安全に保存する設定を確認してください。');}
        return new SecretBox($this->config['data_key']);
    }

    public function note(int $actor,int $intake):array
    {
        if(!$this->allowed($actor)){throw new HttpFailure(403,'事務局だけが確認できます。');}
        $a=$this->anchor($intake,false);
        return [(int)$a['note_revision'],$a['office_note_cipher']===null?'':$this->box()->open($a['office_note_cipher'],'jmrc:club:note:'.$a['club_id'])];
    }

    /** 申請者が訂正した版や別の担当者が先に保存した日付・備考には上書きしない。 */
    public function save(int $actor,int $intake,string $action,array $input):void
    {
        $this->db->beginTransaction();
        try{
            if(!$this->allowed($actor,true)){throw new HttpFailure(403,'事務局の権限が必要です。');}
            if(!ClubIntakePolicy::enabled($this->config)){throw new HttpFailure(503,'クラブの記録は準備中です。');}
            $revision=filter_var($input['revision']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
            if($revision===false){throw new HttpFailure(422,'画面を開き直してください。');}
            if($action==='jaf_dates'){
                $first=($input['first_on']??null)===''?null:self::day($input['first_on']??null);
                $current=($input['current_on']??null)===''?null:self::day($input['current_on']??null);
                if(($first===null&&$current===null)||($first&&$current&&$first>$current)){
                    throw new HttpFailure(422,'判明した日付を入力してください。初回登録日は当年度の登録・更新日以前です。');
                }
                $changed=$this->query('UPDATE portal_club_intakes SET jaf_first_on=?,jaf_current_on=?,jaf_revision=jaf_revision+1
                    WHERE id=? AND row_version=? AND jaf_revision=?',[$first,$current,$intake,(int)($input['row_version']??0),$revision]);
            }elseif($action==='office_note'){
                $a=$this->anchor($intake,true);
                $raw=$input['note']??null;
                if(!is_string($raw)||!mb_check_encoding($raw,'UTF-8')||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$raw)||mb_strlen($raw)>2000){
                    throw new HttpFailure(422,'備考は2,000文字以内で入力してください。');
                }
                $text=trim(\Jmrc\Input\TextInput::normalize($raw));
                $sealed=$text===''?null:$this->box()->seal($text,'jmrc:club:note:'.$a['club_id']);
                $changed=$this->query('UPDATE portal_club_years SET office_note_cipher=?,note_revision=note_revision+1 WHERE id=? AND note_revision=?',[$sealed,$a['id'],$revision]);
            }else{throw new HttpFailure(422,'保存する項目を選択してください。');}
            if(!$changed->rowCount()){throw new HttpFailure(409,'別の操作で更新されました。画面を開き直してください。');}
            $this->query("INSERT INTO portal_audit_events(actor_user_id,action,entity_type,entity_id,request_id,changes_redacted,occurred_at)
                VALUES(?,?,'club_intake',?,?,'{}',UTC_TIMESTAMP(6))",[$actor,strtoupper($action),$intake,bin2hex(random_bytes(16))]);
            $this->db->commit();
        }catch(\Throwable $e){$this->db->rollBack();throw $e;}
    }

    /** 手動入金の原記録日時と取引番号は不変。確定済みの銀行明細と食い違う訂正は止める。 */
    public function correct(int $actor,int $line,array $in):void
    {
        $this->db->beginTransaction();
        try{
            if(!$this->allowed($actor,true)){throw new HttpFailure(403,'事務局の権限が必要です。');}
            (new ClubDuties($this->db))->requireDuty($actor,'record','billing.correct');
            $payment=filter_var($in['payment']??null,FILTER_VALIDATE_INT);
            $p=$this->query("SELECT p.id,p.received_at,p.passbook_on,p.date_history FROM portal_payments p
                JOIN portal_allocations a ON p.id=a.payment_id JOIN portal_invoice_lines l ON l.id=a.invoice_line_id
                WHERE p.id=? AND l.id=? AND l.club_year_id IS NOT NULL AND p.status='confirmed' AND p.source_type='manual'
                LIMIT 1 FOR UPDATE",[$payment,$line])->fetch(PDO::FETCH_ASSOC);
            if(!$p){throw new HttpFailure(409,'この請求の手入力の入金を選んでください。');}
            $log=json_decode($p['date_history']??'[]',true,512,JSON_THROW_ON_ERROR);
            if((string)count($log)!==($in['revision']??null)){throw new HttpFailure(409,'日付が訂正されています。画面を開き直してください。');}
            $received=self::day($in['received_on']??null);
            $seen=self::day($in['passbook_on']??null);
            if($seen<$received){throw new HttpFailure(422,'通帳の確認日は入金日以降にしてください。');}
            $old=(new \DateTimeImmutable($p['received_at'],new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Asia/Tokyo'))->format('Y-m-d');
            if($old===$received&&$seen===$p['passbook_on']){throw new HttpFailure(409,'日付に変更がありません。');}
            if($this->query("SELECT 1 FROM portal_yucho_rows WHERE (payment_id=? OR duplicate_payment_id=?) AND status IN ('confirmed','duplicate') AND reviewed_date<>? LIMIT 1 FOR UPDATE",[$payment,$payment,$received])->fetchColumn()){
                throw new HttpFailure(409,'照合済みの銀行明細と入金日が異なります。');
            }
            $log[]=['actor'=>$actor,'at'=>gmdate('Y-m-d H:i:s'),'from'=>[$old,$p['passbook_on']],'to'=>[$received,$seen]];
            $stamp=$received===$old?$p['received_at']:(new \DateTimeImmutable($received.'T00:00:00+09:00'))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
            $this->query('UPDATE portal_payments SET received_at=?,passbook_on=?,date_history=? WHERE id=?',[$stamp,$seen,json_encode($log,JSON_THROW_ON_ERROR),$payment]);
            $this->db->commit();
        }catch(\Throwable $e){$this->db->rollBack();throw $e;}
    }
}
