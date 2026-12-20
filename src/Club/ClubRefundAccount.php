<?php
// Path: src/Club/ClubRefundAccount.php
// 機能: N54～N63。返金額の入力・承認と、代表者本人による口座確認を分けて管理する。
declare(strict_types=1);
namespace Jmrc\Club;
require_once __DIR__.'/../Mail/ClubActivityMail.php';
use Jmrc\Mail\ClubActivityMail;

use Jmrc\Auth\HttpFailure;
use Jmrc\Card\SecretBox;
use PDO;

require_once __DIR__.'/ClubOfficeRecords.php';
final class ClubRefundAccount
{
    public function __construct(private readonly PDO $db, private readonly ?string $key,
        private readonly bool $amountsEnabled=false) {}

    private function query(string $sql,array $args=[]): \PDOStatement
    {
        $s=$this->db->prepare($sql);
        $s->execute($args);
        return $s;
    }

    /** 兼任者も明示された有効な役職で判定。事務局相当の権限や申請者というだけでは許可しない。 */
    private function roles(?int $club=null,bool $lock=false,bool $approver=false): array
    {
        $scope=$club===null ? "r.code='OFFICE' AND g.scope_type='global'"
            : "r.code='CLUB_REP' AND g.scope_type='club' AND g.scope_club_id=?";
        if($approver){$scope="r.code='APPROVER' AND g.scope_type='global'";}
        $permission=$approver?'club.registration.approve':'club.registration.write';
        return $this->query("SELECT g.id,g.user_id FROM portal_user_role_grants g
            JOIN portal_roles r ON r.id=g.role_id
            JOIN portal_role_permissions p ON p.role_id=r.id AND p.permission_code=?
            JOIN users u ON u.id=g.user_id AND u.email_verified=1
            JOIN portal_account_controls c ON c.user_id=u.id AND c.status='active'
            WHERE $scope AND g.status='active' AND g.revoked_at IS NULL
            AND (g.approved_by IS NOT NULL OR g.bootstrap_approval_ref IS NOT NULL)
            AND g.valid_from<=UTC_TIMESTAMP(6) AND (g.valid_until IS NULL OR UTC_TIMESTAMP(6)<g.valid_until)"
            .($lock?' FOR UPDATE':''),$club===null?[$permission]:[$permission,$club])->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** 未充当の振込は、事務局が指定した申請・請求と元の入金を毎回照合する。 */
    private function matchInvoice(array $f,array $input,string $lock): ?array
    {
        $row=$this->query("SELECT cy.id,cy.club_id,cy.year,cy.name_full,cy.rep_name,cy.application_id,i.id invoice_id
            FROM portal_invoices i JOIN portal_club_years cy ON cy.id=i.payer_club_year_id AND cy.application_id=i.application_id
            JOIN portal_invoice_lines l ON l.invoice_id=i.id AND l.club_year_id=cy.id AND l.purpose_code='club_fee'
            JOIN portal_allocations a ON a.invoice_line_id=l.id AND a.reverses_id IS NULL
            JOIN portal_payments p ON p.id=a.payment_id AND p.status='confirmed' AND p.account_id=i.account_id
            LEFT JOIN portal_allocations rev ON rev.reverses_id=a.id
            WHERE i.status NOT IN ('draft','cancelled') AND rev.id IS NULL AND p.id<>? AND i.account_id=?
            AND i.invoice_no=? AND cy.application_id=? AND p.id=? LIMIT 1".$lock,
            [$f['payment_id'],$f['account_id'],$input['invoice'],$input['application'],$input['original']])->fetch(PDO::FETCH_ASSOC);
        return $row?:null;
    }

    /** 一つの入金に異なるクラブや個人会費が混じるときは手動指定も禁止する。 */
    private function target(int $refund,bool $lock): ?array
    {
        $suffix=$lock?' FOR UPDATE':'';
        $f=$this->query("SELECT f.id refund,f.status refund_status,f.payment_id,f.amount_yen,f.requested_by,f.row_version,p.account_id,
            p.received_at,p.amount_yen received,b.purpose_code bank_purpose
            FROM portal_refunds f JOIN portal_payments p ON p.id=f.payment_id AND p.status='confirmed'
            JOIN portal_bank_accounts b ON b.id=p.account_id
            WHERE f.id=? AND f.status IN ('requested','approved') AND f.paid_at IS NULL AND f.amount_yen<=p.amount_yen".$suffix,
            [$refund])->fetch(PDO::FETCH_ASSOC);
        if(!$f){return null;}
        $rows=$this->query("SELECT cy.id,cy.club_id,cy.name_full,cy.rep_name,cy.application_id,cy.year,
            i.id invoice_id,i.payer_club_year_id,l.purpose_code,i.status
            FROM portal_allocations a LEFT JOIN portal_allocations rev ON rev.reverses_id=a.id
            JOIN portal_invoice_lines l ON l.id=a.invoice_line_id JOIN portal_invoices i ON i.id=l.invoice_id
            LEFT JOIN portal_club_years cy ON cy.id=l.club_year_id
            WHERE a.payment_id=? AND a.reverses_id IS NULL AND rev.id IS NULL".$suffix,[$f['payment_id']])->fetchAll(PDO::FETCH_ASSOC);
        $proof=$this->query("SELECT * FROM portal_club_refund_reviews WHERE refund_id=? AND step='match'".$suffix,[$refund])->fetch(PDO::FETCH_ASSOC);
        if($proof){
            if($rows || $proof['payment_id']!==$f['payment_id']){return null;}
            $saved=(new SecretBox($this->key))->open($proof['basis_cipher'],'jmrc:club-refund:match:'.$refund);
            $cy=$this->matchInvoice($f,json_decode($saved,true,512,JSON_THROW_ON_ERROR),$suffix);
            return $cy && $cy['id']===$proof['club_year_id'] && $cy['invoice_id']===$proof['invoice_id'] ? $cy+$f : null;
        }
        if(!$rows){return $f['bank_purpose']==='club_fee' ? $f : null;}
        foreach($rows as $row){
            if(!$row['id'] || $row['id']!==$rows[0]['id'] || $row['id']!==$row['payer_club_year_id']
                || $row['purpose_code']!=='club_fee' || $row['status']==='cancelled'){return null;}
        }
        return $rows[0]+$f;
    }

    /** 申請書の代表者メールと照合する。連絡先・代理申請者のIDは本人確認に流用しない。 */
    private function representative(array $cy,string $email,string $lock): int
    {
        $intake=$this->query("SELECT id,payload_cipher FROM portal_club_intakes WHERE club_year_id=?
            AND application_id=? AND review_state='linked'".$lock,[$cy['id'],$cy['application_id']])->fetch(PDO::FETCH_ASSOC);
        if(!$intake){return 0;}
        $data=(new SecretBox($this->key))->open($intake['payload_cipher'],'jmrc:club-intake:v1:'.$intake['id']);
        $registered=json_decode($data,true,512,JSON_THROW_ON_ERROR)['rep_email']??'';
        if(strcasecmp($registered,$email)!==0){return 0;}
        $users=$this->query("SELECT u.id FROM users u JOIN portal_account_controls c ON c.user_id=u.id
            WHERE u.email=? AND u.email_verified=1 AND c.status='active'".$lock,[$email])->fetchAll(PDO::FETCH_COLUMN);
        return count($users)===1?(int)$users[0]:0;
    }

    /** 権限、手続きの段階、本人確認を再判定し、口座の内容は取得しない。 */
    private function item(int $actor,int $refund,bool $office,bool $lock): ?array
    {
        $cy=$this->target($refund,$lock);
        if(!$cy){return null;}
        $suffix=$lock?' FOR UPDATE':'';
        $request=$this->query('SELECT club_year_id,representative_id,grant_id,requested_at,confirmed_at
            FROM portal_club_refund_accounts WHERE refund_id=?'.$suffix,[$refund])->fetch(PDO::FETCH_ASSOC);
        if(!isset($cy['id'])){
            return $office && !$request ? $cy+['unmatched'=>true,'valid'=>false,'request'=>null] : null;
        }
        $reps=$this->roles((int)$cy['club_id'],$lock);
        $grant=count($reps)===1?(int)array_key_first($reps):0;
        $rep=(int)($reps[$grant]??0);
        $proof=$this->query("SELECT * FROM portal_club_refund_reviews WHERE refund_id=? AND step='verify'".$suffix,[$refund])->fetch(PDO::FETCH_ASSOC);
        if($proof){
            // この返金だけの登録。既存の代表権の追加・変更があれば再利用しない。
            $email=(new SecretBox($this->key))->open($proof['basis_cipher'],'jmrc:club-refund:verify:'.$refund);
            $rep=!$reps && $proof['club_year_id']===$cy['id'] && $proof['payment_id']===$cy['payment_id']
                && $this->representative($cy,$email,$suffix)===(int)$proof['representative_id']?(int)$proof['representative_id']:0;
        }
        $valid=$rep && (!$request || ((int)$request['club_year_id']===(int)$cy['id']
            && (int)$request['representative_id']===$rep && (int)$request['grant_id']===$grant));
        $owner=$valid && $request && $rep===$actor;
        if(!$office && !$owner){return null;}
        return $cy+['year_id'=>(int)$cy['id'],'name'=>$cy['name_full'],'unmatched'=>false,
            'can_verify'=>!$request && !$reps && !$proof,'grant'=>$grant,'rep'=>$rep,'valid'=>$valid,
            'request'=>$request,'office'=>$office,'owner'=>$owner];
    }

    /** 根拠は返金番号と用途に結び付けて暗号化し、確認者・時刻とともに追記する。 */
    private function record(array $row,int $actor,string $step,?string $basis=null):void
    {
        $cipher=$basis===null?null:(new SecretBox($this->key))->seal($basis,'jmrc:club-refund:'.$step.':'.$row['refund']);
        $this->query("INSERT INTO portal_club_refund_reviews
            (refund_id,step,payment_id,club_year_id,invoice_id,representative_id,actor_id,basis_cipher,occurred_at)
            VALUES(?,?,?,?,?,?,?,?,UTC_TIMESTAMP(6))",[$row['refund'],$step,$row['payment_id'],$row['id'],
                $row['invoice_id'],$row['rep']??null,$actor,$cipher]);
    }

    /** 照合と本人確認は別々に確定し、いずれも依頼を自動送信しない。 */
    private function verify(array $row,int $actor,string $action,array $input):void
    {
        if(($input['checked']??null)!=='1'){throw new HttpFailure(422,'照合が終わったらチェックを入れてください。');}
        if($action==='match' && $row['unmatched']){
            $values=[];
            foreach(['invoice','application','original','basis'] as $key){
                $value=$input[$key]??null;
                if(!is_string($value) || trim($value)==='' || strlen($value)>1200
                    || (in_array($key,['application','original'],true) && !preg_match('/^[1-9][0-9]{0,17}$/D',$value))){
                    throw new HttpFailure(422,'申請番号、請求番号、元の入金番号、照合した根拠を確認してください。');
                }
                $values[$key]=trim($value);
            }
            $cy=$this->matchInvoice($row,$values,' FOR UPDATE');
            if(!$cy){throw new HttpFailure(422,'記録が一致しません。クラブへ確認してください。');}
            $this->record($row+$cy,$actor,'match',json_encode($values,JSON_THROW_ON_ERROR));
        }elseif($action==='verify' && !empty($row['can_verify'])){
            $email=$input['email']??null;
            if(!is_string($email) || !filter_var($email,FILTER_VALIDATE_EMAIL) || ($input['rep_name']??null)!==$row['rep_name']
                || !($row['rep']=$this->representative($row,$email,' FOR UPDATE')) || $row['rep']===$actor){
                throw new HttpFailure(422,'代表者の氏名と本人の登録メールを確認してください。本人と確認できるまで依頼はできません。');
            }
            $this->record($row,$actor,'verify',$email);
        }else{throw new HttpFailure(403,'この返金先は指定できません。');}
    }

    /** 完了・却下後は入力欄も閲覧操作も出さない。事務局には未照合の返金も表示する。 */
    public function listing(int $actor):array
    {
        $office=in_array($actor,array_map('intval',$this->roles()),true);
        $sql="SELECT f.id FROM portal_refunds f LEFT JOIN portal_club_refund_accounts a ON a.refund_id=f.id
              WHERE f.status IN ('requested','approved') AND f.paid_at IS NULL";
        $ids=$this->query($sql.($office?'':' AND a.representative_id=?').' ORDER BY f.id DESC',$office?[]:[$actor])->fetchAll(PDO::FETCH_COLUMN);
        $rows=[];
        foreach($ids as $id){
            $row=$this->item($actor,(int)$id,$office,false);
            if($row){$rows[]=$row;}
        }
        // 承認者だけの人には口座・代表者の照合記録を返さない。
        $approver=$this->amountsEnabled && in_array($actor,array_map('intval',$this->roles(null,false,true)),true);
        $pending=[];
        if($approver){
            $ids=$this->query("SELECT id FROM portal_refunds WHERE status='requested' AND requested_by<>?
                AND confirmed_by IS NULL AND paid_at IS NULL ORDER BY id",[$actor])->fetchAll(PDO::FETCH_COLUMN);
            foreach($ids as $id){
                $item=$this->target((int)$id,false);
                if(isset($item['id']) && $item['refund_status']==='requested'){
                    $pending[]=['history'=>$this->history((int)$id)]+array_intersect_key($item,array_flip(['refund','payment_id','received','amount_yen','name_full','year','row_version']));
                }
            }
        }
        return ['office'=>$office,'items'=>$rows,'amounts'=>$this->amountsEnabled,'pending'=>$pending,
            'returned'=>$office && $this->amountsEnabled?$this->returned():[],
            'restorable'=>$office&&$this->amountsEnabled?$this->restorable():[],
            'overdue'=>$office&&$this->amountsEnabled?$this->overdue():[],
            'reviews'=>$office && $this->amountsEnabled?array_map(static function($r){unset($r['account_snapshot_cipher']);return $r;},$this->shortfalls()):[]];
    }

    /** 同じ入金の申請を直列化する。処理中は別の申請を作らず、支払済みの金額も差し引く。 */
    private function checkBalance(int $payment,int $amount,?int $current):void
    {
        $balance=$this->query("SELECT amount_yen FROM portal_payments WHERE id=? AND status='confirmed' FOR UPDATE",[$payment])->fetchColumn();
        if(!$balance){throw new HttpFailure(422,'確認済みの入金番号を指定してください。');}
        foreach($this->query("SELECT id,status,amount_yen FROM portal_refunds WHERE payment_id=? AND status<>'rejected' FOR UPDATE",[$payment]) as $row){
            if((int)$row['id']===$current){continue;}
            if($row['status']!=='paid'){throw new HttpFailure(409,'この入金には処理中の返金があります。');}
            $balance-=(int)$row['amount_yen'];
        }
        if($amount>$balance){throw new HttpFailure(422,'返金額が入金の残額を超えています。');}
    }

    /** N63。実際に返金済みで年会費に充当されたものだけを確認する。未充当の二重振込を除く。 */
    private function shortfalls(?int $refund=null):array
    {
        return $this->query("SELECT f.id,f.payment_id,f.amount_yen,cy.name_full,cy.year,cy.id club_year_id,
            cy.application_id,i.account_id,i.account_snapshot_cipher,t.id intake,
            LEAST(f.amount_yen,COALESCE(t.annual_yen,ch.amount_yen),
                (SELECT SUM(a.amount_yen) FROM portal_allocations a WHERE a.payment_id=f.payment_id AND a.invoice_line_id=ch.invoice_line_id)
                - COALESCE((SELECT SUM(sf.amount_yen) FROM portal_refund_shortfalls sf JOIN portal_refunds prev ON prev.id=sf.refund_id
                    WHERE prev.payment_id=f.payment_id AND sf.club_year_id=cy.id),0)) AS maximum
            FROM portal_refunds f JOIN portal_club_refund_reviews proof ON proof.refund_id=f.id AND proof.step='paid'
            JOIN portal_payments p ON p.id=f.payment_id AND p.status='confirmed'
            JOIN portal_club_charges ch ON ch.club_year_id=proof.club_year_id AND ch.invoice_id=proof.invoice_id
            JOIN portal_club_years cy ON cy.id=ch.club_year_id
            JOIN portal_invoices i ON i.id=ch.invoice_id AND i.status IN ('issued','finalized')
            LEFT JOIN portal_club_intakes t ON t.club_year_id=cy.id AND t.review_state='linked'
            WHERE f.status='paid' AND f.paid_at IS NOT NULL
            AND EXISTS(SELECT 1 FROM portal_allocations a WHERE a.payment_id=f.payment_id AND a.invoice_line_id=ch.invoice_line_id
                AND a.reverses_id IS NULL AND NOT EXISTS(SELECT 1 FROM portal_allocations x WHERE x.reverses_id=a.id))
            AND NOT EXISTS(SELECT 1 FROM portal_refund_shortfalls s WHERE s.refund_id=f.id)".
            ($refund===null?' ORDER BY f.id':' AND f.id=? FOR UPDATE'),$refund===null?[]:[$refund])->fetchAll(PDO::FETCH_ASSOC);
    }

    /** N64。期限を過ぎた未納の不足分だけを提示し、表示時には資格を変更しない。 */
    private function overdue(?int $refund=null):array
    {
        return $this->query("SELECT s.refund_id,s.invoice_id,s.club_year_id,cy.name_full,cy.year,i.invoice_no,i.due_at,
            s.amount_yen-COALESCE((SELECT SUM(a.amount_yen) FROM portal_allocations a
                JOIN portal_payments p ON p.id=a.payment_id AND p.status='confirmed' WHERE a.invoice_line_id=s.invoice_line_id),0) AS remaining
            FROM portal_refund_shortfalls s JOIN portal_invoices i ON i.id=s.invoice_id AND i.payer_club_year_id=s.club_year_id
            JOIN portal_club_years cy ON cy.id=s.club_year_id
            WHERE i.status='issued' AND i.due_at<UTC_TIMESTAMP(6) AND cy.status='approved' AND cy.shortfall_suspended_at IS NULL".
            ($refund===null?' ORDER BY i.due_at':' AND s.refund_id=? FOR UPDATE'),$refund===null?[]:[$refund])->fetchAll(PDO::FETCH_ASSOC);
    }

    /** N68。停止の原因になった請求が完済され、他の不足分も残っていない年度だけを扱う。 */
    private function restorable(?int $refund=null):array
    {
        return $this->query("SELECT s.refund_id,s.club_year_id,cy.year,cy.name_full,cy.row_version,i.invoice_no
            FROM portal_club_years cy JOIN portal_refund_shortfalls s
              ON s.club_year_id=cy.id AND s.invoice_id=cy.suspension_invoice_id
            JOIN portal_invoices i ON i.id=s.invoice_id AND i.payer_club_year_id=cy.id
            WHERE cy.shortfall_suspended_at IS NOT NULL AND cy.status='approved' AND i.status='finalized'
            AND s.amount_yen=(SELECT SUM(a.amount_yen) FROM portal_allocations a JOIN portal_payments p ON p.id=a.payment_id
              WHERE a.invoice_line_id=s.invoice_line_id AND p.status='confirmed')
            AND NOT EXISTS(SELECT 1 FROM portal_refund_shortfalls f JOIN portal_invoices b ON b.id=f.invoice_id
              WHERE f.club_year_id=cy.id AND b.status='issued')".
            ($refund===null?' ORDER BY cy.year,cy.id':' AND s.refund_id=? FOR UPDATE'),$refund===null?[]:[$refund])->fetchAll(PDO::FETCH_ASSOC);
    }

    /** 入金と復帰は別の操作。事務局の権限、未納額、停止時の版を再確認してから解除する。 */
    public function restore(int $actor,int $refund,array $input):void
    {
        $this->db->beginTransaction();
        try{
            if(!$this->amountsEnabled||!in_array($actor,array_map('intval',$this->roles(null,true)),true)){
                throw new HttpFailure(403,'事務局の確認が必要です。');
            }
            $r=$this->restorable($refund)[0]??throw new HttpFailure(409,'停止理由と入金状況を確認してください。');
            $state=(new ClubEligibility($this->db))->evaluate((int)$r['club_year_id']);
            if(($input['checked']??null)!=='1'||($input['version']??null)!==(string)$r['row_version']
                ||!$state['shortfall_suspended']||!$state['paid']||!$state['approved']||$state['refund_hold']){
                throw new HttpFailure(409,'最新の入金と年度承認を確認してください。');
            }
            $this->query("UPDATE portal_club_years SET shortfall_suspended_at=NULL,suspension_invoice_id=NULL,
                suspended_by=NULL,row_version=row_version+1 WHERE id=?",[$r['club_year_id']]);
            if(!(new ClubEligibility($this->db))->evaluate((int)$r['club_year_id'])['ready']){
                throw new HttpFailure(409,'年度とクラブ区分を確認してください。');
            }
            $this->query("INSERT INTO portal_audit_events(actor_user_id,action,entity_type,entity_id,request_id,changes_redacted,occurred_at)
                VALUES(?,'SHORTFALL_RESTORED','club_year',?,?,'{}',UTC_TIMESTAMP(6))",[$actor,$r['club_year_id'],'refund:'.$refund]);
            $this->db->commit();
        }catch(\Throwable $e){$this->db->rollBack();throw $e;}
    }

    /** N69。年度承認・請求・所属履歴を残し、所属の効力だけをクラブ資格に連動させる。 */
    public function suspend(int $actor,int $refund,array $input):void
    {
        $this->db->beginTransaction();
        try{
            if(!$this->amountsEnabled||!in_array($actor,array_map('intval',$this->roles(null,true)),true)){
                throw new HttpFailure(403,'事務局の確認が必要です。');
            }
            $r=$this->overdue($refund)[0]??throw new HttpFailure(409,'期限と入金状況を確認してください。');
            if(($input['checked']??null)!=='1'||(string)$r['remaining']!==($input['remaining']??null)||(int)$r['remaining']<=0){
                throw new HttpFailure(409,'未入金額と銀行明細をもう一度確認してください。');
            }
            $this->query("UPDATE portal_club_years SET shortfall_suspended_at=UTC_TIMESTAMP(6),suspension_invoice_id=?,suspended_by=?,row_version=row_version+1 WHERE id=?",[$r['invoice_id'],$actor,$r['club_year_id']]);
            $this->query("INSERT INTO portal_audit_events(actor_user_id,action,entity_type,entity_id,request_id,changes_redacted,occurred_at)
                VALUES(?,'SHORTFALL_SUSPENDED','club_year',?,?,'{}',UTC_TIMESTAMP(6))",[$actor,$r['club_year_id'],'refund:'.$refund]);
            $this->db->commit();
        }catch(\Throwable $e){$this->db->rollBack();throw $e;}
    }

    /** 事務局の明示確認で不足分だけを銀行振込で請求。元請求、年度承認、所属は変えない。 */
    public function assess(int $actor,int $refund,array $input):void
    {
        $this->db->beginTransaction();
        try{
            if(!$this->amountsEnabled || !in_array($actor,array_map('intval',$this->roles(null,true)),true)){
                throw new HttpFailure(403,'事務局の確認が必要です。');
            }
            $row=$this->shortfalls($refund)[0]??throw new HttpFailure(409,'対象の返金と不足分の確認状況を確認してください。');
            $raw=$input['shortage']??null;
            if(!is_string($raw)||!preg_match('/^(0|[1-9][0-9]{0,17})$/D',$raw)||(int)$raw>(int)$row['maximum']
                ||($input['checked']??null)!=='1'){
                throw new HttpFailure(422,'確認した年会費の不足額を入力してください。不足がなければ0円です。');
            }
            $amount=(int)$raw;
            $invoice=$line=null;
            if($amount>0){
                // 選んだ日本時間の日付の末尾までを期限とし、当日の停止を防ぐ。
                $day=ClubOfficeRecords::day($input['due_on']??null,true);
                $due=(new \DateTimeImmutable($day.'T23:59:59.999999+09:00'))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
                $this->query("INSERT INTO portal_invoices(application_id,invoice_no,payer_club_year_id,status,account_id,account_snapshot_cipher,idempotency_key,issued_at,due_at)
                    VALUES(?,?,?,'issued',?,?,?,UTC_TIMESTAMP(6),?)",[$row['application_id'],'CLUB-REFUND-'.$refund,$row['club_year_id'],
                        $row['account_id'],$row['account_snapshot_cipher'],'club-refund:'.$refund,$due]);
                $invoice=(int)$this->db->lastInsertId();
                $this->query("INSERT INTO portal_invoice_lines(invoice_id,purpose_code,club_year_id,description,quantity,unit_amount_yen,amount_yen)
                    VALUES(?,'club_fee',?,?,1,?,?)",[$invoice,$row['club_year_id'],'年会費不足分（返金番号 '.$refund.'）',$amount,$amount]);
                $line=(int)$this->db->lastInsertId();
            }
            $this->query('INSERT INTO portal_refund_shortfalls(refund_id,club_year_id,actor_id,amount_yen,invoice_id,invoice_line_id) VALUES(?,?,?,?,?,?)',
                [$refund,$row['club_year_id'],$actor,$amount,$invoice,$line]);
            $this->query("INSERT INTO portal_audit_events(actor_user_id,action,entity_type,entity_id,request_id,changes_redacted,occurred_at)
                VALUES(?,?,'club_year',?,?,'{}',UTC_TIMESTAMP(6))",[$actor,$amount?'REFUND_SHORTFALL_INVOICED':'REFUND_NO_SHORTFALL',$row['club_year_id'],'refund:'.$refund]);
            $this->db->commit();
            if($invoice!==null){ClubActivityMail::send($this->db,$actor,'invoice','year',(int)$row['club_year_id'],$invoice,$invoice);}
        }catch(\Throwable $e){$this->db->rollBack();throw $e;}
    }

    /** N62。理由は監査ログには書かず、元の返金と操作に結び付けて保存する。 */
    private function revision(int $refund,int $yearId,string $step,int $actor,mixed $basis,?int $next=null):void
    {
        $reason=is_string($basis)?trim(\Jmrc\Input\TextInput::normalize($basis)):'';
        if($reason==='' || mb_strlen($reason)>500 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/',$reason)){
            throw new HttpFailure(422,'差し戻す理由または訂正の根拠を500文字以内で入力してください。');
        }
        $cipher=(new SecretBox($this->key))->seal($reason,"jmrc:refund:$refund:$step");
        $this->query('INSERT INTO portal_refund_revisions(refund_id,club_year_id,step,successor_id,actor_id,basis_cipher) VALUES(?,?,?,?,?,?)',
            [$refund,$yearId,$step,$next,$actor,$cipher]);
    }

    /** 新しい返金番号から前の金額と根拠を確認する。返金口座は取得しない。 */
    private function history(int $refund):array
    {
        $rows=$this->query("SELECT a.refund_id,f.amount_yen,a.basis_cipher reason,b.basis_cipher basis
            FROM portal_refund_revisions a JOIN portal_refunds f ON f.id=a.refund_id
            JOIN portal_refund_revisions b ON b.refund_id=a.refund_id AND b.step='correct'
            WHERE a.step='return' AND b.successor_id=?",[$refund])->fetchAll(PDO::FETCH_ASSOC);
        foreach($rows as &$r){
            $box=new SecretBox($this->key);
            $r['reason']=$box->open($r['reason'],'jmrc:refund:'.$r['refund_id'].':return');
            $r['basis']=$box->open($r['basis'],'jmrc:refund:'.$r['refund_id'].':correct');
        }
        return $rows;
    }

    /** 再提出前の案件。事務局だけに表示し、元の口座確認は新しい申請には持ち越さない。 */
    private function returned(?int $payment=null):array
    {
        $rows=$this->query("SELECT f.id,r.club_year_id,f.payment_id,f.amount_yen,f.row_version,r.basis_cipher,cy.name_full
            FROM portal_refund_revisions r JOIN portal_refunds f ON f.id=r.refund_id
            JOIN portal_club_years cy ON cy.id=r.club_year_id
            LEFT JOIN portal_refund_revisions c ON c.refund_id=f.id AND c.step='correct'
            WHERE r.step='return' AND c.refund_id IS NULL AND f.status='rejected' AND f.paid_at IS NULL".
            ($payment===null?' ORDER BY f.id':' AND f.payment_id=? FOR UPDATE'),$payment===null?[]:[$payment])->fetchAll(PDO::FETCH_ASSOC);
        foreach($rows as &$r){
            $r['reason']=(new SecretBox($this->key))->open($r['basis_cipher'],'jmrc:refund:'.$r['id'].':return');
            unset($r['basis_cipher']);
        }
        return $rows;
    }

    /** N60。既存の承認者と事務局の役職を毎回照合する。申請者自身の承認は禁止。 */
    public function amount(int $actor,string $action,array $input):void
    {
        if(!$this->amountsEnabled || !in_array($action,['propose','approve','return','correct'],true)){
            throw new HttpFailure(403,'返金額の登録・承認はまだ利用できません。');
        }
        $approve=in_array($action,['approve','return'],true);
        $id=static function(string $key)use($input):int{
            $raw=$input[$key]??null;
            $v=is_string($raw)&&preg_match('/^[1-9][0-9]{0,17}$/D',$raw)?filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
            if(!$v){throw new HttpFailure(422,'番号と返金額を正の整数で入力してください。');}
            return $v;
        };
        $this->db->beginTransaction();
        try{
            if(!in_array($actor,array_map('intval',$this->roles(null,true,$approve)),true)){
                throw new HttpFailure(403,'この役職では操作できません。');
            }
            $payment=$id('payment');
            $amount=$id('amount');
            $refund=$approve?$id('refund'):null;
            if(($input['checked']??null)!=='1'){throw new HttpFailure(422,'入金番号と金額を確認してください。');}
            $this->checkBalance($payment,$amount,$refund);
            $back=$this->returned($payment);
            if(!$approve){
                if($action==='correct'){
                    if(count($back)!==1 || (int)$back[0]['id']!==$id('refund') || (int)$back[0]['row_version']!==$id('version')){
                        throw new HttpFailure(409,'差し戻された返金番号を確認してください。');
                    }
                }elseif($back){
                    throw new HttpFailure(409,'この入金は差し戻し欄から訂正してください。');
                }
                $this->query("INSERT INTO portal_refunds(payment_id,amount_yen,requested_by,reason)
                    VALUES(?,?,?,'クラブ会費の返金')",[$payment,$amount,$actor]);
                $refund=(int)$this->db->lastInsertId();
            }
            if($action==='correct'){
                $prior=(int)$back[0]['id'];
                $this->revision($prior,(int)$back[0]['club_year_id'],'correct',$actor,$input['basis']??null,$refund);
                // 二重振込の紐付けは同じ入金・同じクラブで再検証する。口座と本人確認は再依頼する。
                $proof=$this->query("SELECT * FROM portal_club_refund_reviews WHERE refund_id=? AND step='match' FOR UPDATE",[$prior])->fetch(PDO::FETCH_ASSOC);
                if($proof){
                    $basis=(new SecretBox($this->key))->open($proof['basis_cipher'],'jmrc:club-refund:match:'.$prior);
                    $this->record(['refund'=>$refund,'payment_id'=>$payment,'id'=>$proof['club_year_id'],'invoice_id'=>$proof['invoice_id']],$actor,'match',$basis);
                }
            }
            // 対象外の入金は仮の行もロールバック。未充当の二重振込は照合が済むまで承認させない。
            $row=$this->target($refund,true);
            if(!$row || (int)$row['payment_id']!==$payment || (int)$row['amount_yen']!==$amount){
                throw new HttpFailure(422,'返金対象のクラブ会費と金額を確認してください。');
            }
            if($action==='correct' && (int)($row['id']??0)!==(int)$back[0]['club_year_id']){
                throw new HttpFailure(409,'元のクラブと入金の照合を確認してください。');
            }
            if($approve){
                if((int)$row['requested_by']===$actor){throw new HttpFailure(403,'自分で入力した金額は承認できません。');}
                if(!isset($row['id'])){throw new HttpFailure(409,'事務局で返金先のクラブを照合してください。');}
                $return=$action==='return';
                $updated=$this->query("UPDATE portal_refunds SET status=?,confirmed_by=?,row_version=row_version+1
                    WHERE id=? AND status='requested' AND paid_at IS NULL AND confirmed_by IS NULL AND row_version=?",
                    [$return?'rejected':'approved',$return?null:$actor,$refund,$id('version')]);
                if($updated->rowCount()!==1){throw new HttpFailure(409,'一覧を開き直し、承認状況を確認してください。');}
                if($return){$this->revision($refund,(int)$row['id'],'return',$actor,$input['reason']??null);}
            }
            $event=match($action){'return'=>'RETURNED','correct'=>'CORRECTED','approve'=>'APPROVED',default=>'REQUESTED'};
            $this->query("INSERT INTO portal_audit_events(actor_user_id,action,entity_type,entity_id,request_id,changes_redacted,occurred_at)
                VALUES(?,?,'club_refund',?,?,'{}',UTC_TIMESTAMP(6))",[$actor,'CLUB_REFUND_'.$event,$refund,bin2hex(random_bytes(16))]);
            $this->db->commit();
        }catch(\Throwable $e){$this->db->rollBack();throw $e;}
    }

    /** 照会・更新は全てCSRF検証済みのPOST。返金完了・代表交代・同時送信と直列化する。 */
    public function act(int $actor,int $refund,string $action,array $input): ?array
    {
        $this->db->beginTransaction();
        try{
            $office=in_array($actor,array_map('intval',$this->roles(null,true)),true);
            $row=$this->item($actor,$refund,$office,true);
            $result=null;
            $request=$row['request']??null;
            if(!$row){throw new HttpFailure(403,'この返金の担当者と現在の状況を確認してください。');}
            if($office && in_array($action,['verify','match'],true)){
                $this->verify($row,$actor,$action,$input);
                $event='CLUB_REFUND_'.strtoupper($action);
            }elseif(!$row['valid']){
                throw new HttpFailure(403,'事務局で代表者と振込明細を確認してください。');
            }elseif($office && $action==='request' && !$request){
                $this->query('INSERT INTO portal_club_refund_accounts
                    (refund_id,club_year_id,representative_id,grant_id,requested_by,requested_at)
                    VALUES(?,?,?,?,?,UTC_TIMESTAMP(6))',[$refund,$row['year_id'],$row['rep'],$row['grant']?:null,$actor]);
                $event='CLUB_REFUND_REQUEST';
            }elseif($office && $request && $request['confirmed_at'] && $row['refund_status']==='approved'
                && in_array($action,['paid','retry'],true)){
                // 事務局が確認した口座の版だけを対象にする。重複送信や再依頼前の画面からの操作を防ぐ。
                if(($input['version']??null)!==$request['confirmed_at'] || ($input['checked']??null)!=='1'){
                    throw new HttpFailure(422,'最新の口座を開き、振込結果を確認してください。');
                }
                $this->record($row,$actor,$action);
                if($action==='paid'){
                    $this->query("UPDATE portal_refunds SET status='paid',paid_at=UTC_TIMESTAMP(6),row_version=row_version+1
                        WHERE id=? AND status='approved' AND paid_at IS NULL",[$refund]);
                    $event='CLUB_REFUND_PAID';
                }else{
                    $this->query('UPDATE portal_club_refund_accounts SET requested_by=?,requested_at=UTC_TIMESTAMP(6),
                        confirmed_at=NULL,account_cipher=NULL WHERE refund_id=?',[$actor,$refund]);
                    $event='CLUB_REFUND_RETRY';
                }
            }elseif($request && $action==='view' && ($row['owner'] || ($office && $request['confirmed_at']))){
                $box=new SecretBox($this->key);
                // 旧口座は当該年度に登録済みのものだけ。代表者が確認するまで事務局には表示しない。
                $saved=$request['confirmed_at']!==null;
                $cipher=$saved
                    ? $this->query('SELECT account_cipher FROM portal_club_refund_accounts WHERE refund_id=?',[$refund])->fetchColumn()
                    : $this->query('SELECT bank_details_cipher FROM portal_club_years WHERE id=?',[$row['year_id']])->fetchColumn();
                $result=['row'=>$row,'account'=>$cipher?$box->open($cipher,$saved?$this->context($row):'jmrc:club-bank:v1'):''];
                $event='CLUB_REFUND_VIEW';
            }elseif($action==='confirm' && $row['owner'] && !$request['confirmed_at']){
                $account=$input['account']??null;
                if(($input['version']??null)!==$request['requested_at'] || !is_string($account) || trim($account)==='' || strlen($account)>4000
                    || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$account) || ($input['checked']??null)!=='1'){
                    throw new HttpFailure(422,'口座を入力し、内容を確認してチェックを入れてください。');
                }
                $cipher=(new SecretBox($this->key))->seal(trim($account),$this->context($row));
                $this->query('UPDATE portal_club_refund_accounts SET account_cipher=?,confirmed_at=UTC_TIMESTAMP(6)
                    WHERE refund_id=? AND confirmed_at IS NULL',[$cipher,$refund]);
                $event='CLUB_REFUND_CONFIRMED';
            }else{throw new HttpFailure(403,'この操作はできません。返金用口座の一覧で現在の状況を確認してください。');}
            $this->query("INSERT INTO portal_audit_events(actor_user_id,action,entity_type,entity_id,request_id,changes_redacted,occurred_at)
                VALUES(?,?,'club_refund',?,?,'{}',UTC_TIMESTAMP(6))",[$actor,$event,$refund,bin2hex(random_bytes(16))]);
            $this->db->commit();
            return $result;
        }catch(\Throwable $e){$this->db->rollBack();throw $e;}
    }

    /** 他の返金や年度への暗号文の付け替えを拒否する。 */
    private function context(array $row):string
    {
        return 'jmrc:club-refund:v1:'.$row['refund'].':'.$row['year_id'].':'.($row['grant']?:'rep-'.$row['rep']);
    }
}
