<?php
// Path: src/Club/ClubRefundAccount.php
// 機能: N54・N55。返金対象と代表権を再照合し、事務局の依頼、本人の口座確認、事務局の閲覧を分離する。
declare(strict_types=1);
namespace Jmrc\Club;

use Jmrc\Auth\HttpFailure;
use Jmrc\Card\SecretBox;
use PDO;

final class ClubRefundAccount
{
    public function __construct(private readonly PDO $db, private readonly ?string $key) {}

    private function query(string $sql,array $args=[]): \PDOStatement
    {
        $s=$this->db->prepare($sql);
        $s->execute($args);
        return $s;
    }

    /** 兼任者も明示された有効な役職で判定。事務局相当の権限や申請者というだけでは許可しない。 */
    private function roles(?int $club=null,bool $lock=false): array
    {
        $scope=$club===null ? "r.code='OFFICE' AND g.scope_type='global'"
            : "r.code='CLUB_REP' AND g.scope_type='club' AND g.scope_club_id=?";
        return $this->query("SELECT g.id,g.user_id FROM portal_user_role_grants g
            JOIN portal_roles r ON r.id=g.role_id
            JOIN portal_role_permissions p ON p.role_id=r.id AND p.permission_code='club.registration.write'
            JOIN users u ON u.id=g.user_id AND u.email_verified=1
            JOIN portal_account_controls c ON c.user_id=u.id AND c.status='active'
            WHERE $scope AND g.status='active' AND g.revoked_at IS NULL
            AND (g.approved_by IS NOT NULL OR g.bootstrap_approval_ref IS NOT NULL)
            AND g.valid_from<=UTC_TIMESTAMP(6) AND (g.valid_until IS NULL OR UTC_TIMESTAMP(6)<g.valid_until)"
            .($lock?' FOR UPDATE':''),$club===null?[]:[$club])->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** 返金の元入金が一つのクラブ年度にだけ充当されている場合に限定。取消済みの充当は使わない。 */
    private function target(int $refund,bool $lock): ?array
    {
        $rows=$this->query("SELECT cy.id,cy.club_id,cy.name_full,cy.year,i.payer_club_year_id,l.purpose_code,i.status
            FROM portal_refunds f JOIN portal_payments p ON p.id=f.payment_id AND p.status='confirmed'
            JOIN portal_allocations a ON a.payment_id=p.id AND a.reverses_id IS NULL
            LEFT JOIN portal_allocations rev ON rev.reverses_id=a.id
            JOIN portal_invoice_lines l ON l.id=a.invoice_line_id
            JOIN portal_invoices i ON i.id=l.invoice_id
            LEFT JOIN portal_club_years cy ON cy.id=l.club_year_id
            WHERE f.id=? AND f.status IN ('requested','approved') AND f.paid_at IS NULL AND rev.id IS NULL"
            .($lock?' FOR UPDATE':''),[$refund])->fetchAll(PDO::FETCH_ASSOC);
        if(!$rows){return null;}
        foreach($rows as $row){
            if(!$row['id'] || $row['id']!==$rows[0]['id'] || $row['id']!==$row['payer_club_year_id']
                || $row['purpose_code']!=='club_fee' || $row['status']==='cancelled'){return null;}
        }
        return $rows[0];
    }

    /** 一覧に暗号文・平文を含めない。担当交代時は前の代表者の依頼を引き継がない。 */
    private function item(int $actor,int $refund,bool $office,bool $lock): ?array
    {
        $cy=$this->target($refund,$lock);
        if(!$cy){return null;}
        $reps=$this->roles((int)$cy['club_id'],$lock);
        $grant=count($reps)===1?(int)array_key_first($reps):0;
        $rep=(int)($reps[$grant]??0);
        $request=$this->query('SELECT club_year_id,representative_id,grant_id,requested_at,confirmed_at
            FROM portal_club_refund_accounts WHERE refund_id=?'.($lock?' FOR UPDATE':''),[$refund])->fetch(PDO::FETCH_ASSOC);
        $valid=$grant && (!$request || ((int)$request['club_year_id']===(int)$cy['id']
            && (int)$request['representative_id']===$rep && (int)$request['grant_id']===$grant));
        $owner=$valid && $request && $rep===$actor;
        if(!$office && !$owner){return null;}
        return ['refund'=>$refund,'year_id'=>(int)$cy['id'],'name'=>$cy['name_full'],'year'=>$cy['year'],
            'grant'=>$grant,'rep'=>$rep,'valid'=>$valid,'request'=>$request,'office'=>$office,'owner'=>$owner];
    }

    /** 完了・却下後は入力欄も閲覧操作も出さない。返金そのものは一切変更しない。 */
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
        return ['office'=>$office,'items'=>$rows];
    }

    /** 照会・更新は全てCSRF検証済みのPOST。返金完了・代表交代・同時送信と直列化する。 */
    public function act(int $actor,int $refund,string $action,array $input): ?array
    {
        $this->db->beginTransaction();
        try{
            $office=in_array($actor,array_map('intval',$this->roles(null,true)),true);
            $row=$this->item($actor,$refund,$office,true);
            if(!$row || !$row['valid']){throw new HttpFailure(403,'この返金の担当者と現在の手続き状況を確認してください。');}
            $request=$row['request'];
            $result=null;
            if($action==='request' && $office && !$request){
                $this->query('INSERT INTO portal_club_refund_accounts
                    (refund_id,club_year_id,representative_id,grant_id,requested_by,requested_at)
                    VALUES(?,?,?,?,?,UTC_TIMESTAMP(6))',[$refund,$row['year_id'],$row['rep'],$row['grant'],$actor]);
                $event='CLUB_REFUND_REQUEST';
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
                if(!is_string($account) || trim($account)==='' || strlen($account)>4000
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
        return 'jmrc:club-refund:v1:'.$row['refund'].':'.$row['year_id'].':'.$row['grant'];
    }
}
