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
        $s=$this->db->prepare("SELECT g.id FROM users u JOIN portal_account_controls c ON c.user_id=u.id JOIN portal_user_role_grants g ON g.user_id=u.id JOIN portal_roles r ON r.id=g.role_id JOIN portal_role_permissions p ON p.role_id=r.id
            WHERE u.id=? AND u.email_verified=1 AND c.status='active' AND r.code IN ($roles) AND $match AND g.scope_type='global' AND g.status='active'
            AND (g.approved_by IS NOT NULL OR g.bootstrap_approval_ref IS NOT NULL) AND g.revoked_at IS NULL AND g.valid_from<=UTC_TIMESTAMP(6) AND (g.valid_until IS NULL OR UTC_TIMESTAMP(6)<g.valid_until) LIMIT 1");
        $s->execute($duty==='read'?[$actor]:[$actor,$required]);return (bool)$s->fetchColumn();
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
