<?php
// Path: src/Club/ClubDuties.php
// 機能: クラブ受付の記録担当と年度承認担当を、承認済みの既存役職から判定する。権限の付与・変更は行わない。
declare(strict_types=1);
namespace Jmrc\Club;
use PDO;
use Jmrc\Auth\HttpFailure;
final class ClubDuties
{
    public function __construct(private readonly PDO $db){}

    /** FINANCEは既存の運営委員コードとして維持。承認者の兼任は、記録担当の有効なgrantもある場合だけ認める。 */
    public function allowed(int $actor,string $duty,string $permission=''):bool
    {
        [$where,$values]=$this->conditions($duty,$permission);
        $s=$this->db->prepare($this->select('g.id')." WHERE u.id=? AND $where LIMIT 1");
        $s->execute([$actor,...$values]);return (bool)$s->fetchColumn();
    }

    /** 準備確認用の内部ID一覧。実操作と同じ条件で数え、HTTP応答には人数だけを渡す。 */
    public function actors(string $duty,?\DateTimeImmutable $at=null,string $permission=''):array
    {
        [$where,$values]=$this->conditions($duty,$permission,$at);
        $s=$this->db->prepare($this->select('DISTINCT u.id')." WHERE $where ORDER BY u.id");
        $s->execute($values);return array_map('intval',$s->fetchAll(PDO::FETCH_COLUMN));
    }

    /** 有効権限の結合を実操作と準備確認で共用する。役職名だけでは操作可能と判断しない。 */
    private function select(string $columns):string
    {
        return "SELECT $columns FROM users u JOIN portal_account_controls c ON c.user_id=u.id JOIN portal_user_role_grants g ON g.user_id=u.id JOIN portal_roles r ON r.id=g.role_id JOIN portal_role_permissions p ON p.role_id=r.id";
    }

    /** 実操作の時計は常にDBの現在時刻。任意時刻は準備確認用の引数に限り、権限付与には使わない。 */
    private function conditions(string $duty,string $permission,?\DateTimeImmutable $at=null):array
    {
        [$roles,$required]=match($duty){
            'record'=>["'OFFICE','FINANCE','COMMITTEE'",$permission?:'billing.confirm'],
            'review'=>["'OFFICE','FINANCE','COMMITTEE'",'club.registration.write'],
            'approve'=>["'APPROVER'",'club.registration.approve'],
            'read'=>["'OFFICE','FINANCE','COMMITTEE','APPROVER'",'club.registration.write'],
            default=>throw new \LogicException('Unknown club duty'),
        };
        if($duty==='record'&&!in_array($required,['billing.confirm','billing.correct'],true)){throw new \LogicException('Unknown recording permission');}
        // 旧財務の会計権限による参照を維持する。閲覧できることから照合・記録・年度承認の権限を推定しない。
        $match=$duty==='read'?"p.permission_code IN ('club.registration.write','club.registration.approve','billing.confirm','billing.correct')":'p.permission_code=?';
        $values=$duty==='read'?[]:[$required];$clock='UTC_TIMESTAMP(6)';
        if($at!==null){$clock='?';$time=$at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');$values[]=$time;$values[]=$time;}
        return ["u.email_verified=1 AND c.status='active' AND r.code IN ($roles) AND $match AND g.scope_type='global' AND g.status='active'
            AND (g.approved_by IS NOT NULL OR g.bootstrap_approval_ref IS NOT NULL) AND g.revoked_at IS NULL AND g.valid_from<=$clock AND (g.valid_until IS NULL OR $clock<g.valid_until)",$values];
    }

    /** 画面上の非表示だけに依存せず、サービスの更新入口でも同じ担当分担を検査する。 */
    public function requireDuty(int $actor,string $duty,string $permission=''):void
    {
        if(!$this->allowed($actor,$duty,$permission)){throw new HttpFailure(403,match($duty){
            'approve'=>'クラブの年度承認には承認者の権限が必要です',
            'record'=>'クラブの請求・入金記録には事務局または運営委員の権限が必要です',
            'review'=>'クラブの照合・差し戻しには事務局または運営委員の権限が必要です',
            default=>'クラブの確認には担当者の権限が必要です',
        });}
    }
}
