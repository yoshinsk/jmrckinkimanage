<?php
// Path: src/Auth/StaffRoleService.php
// 機能: 既存アカウントの役職登録・解除と相互承認をDBの最新grantで検証する。初期権限付与はこのAPIで代行しない。
declare(strict_types=1);
namespace Jmrc\Auth;
use PDO;
use Jmrc\Mail\PortalMailer;
require_once __DIR__.'/StaffInvitations.php';
require_once __DIR__.'/../Mail/PortalMailer.php';

final class StaffRoleService
{
    use StaffInvitations;

    /** 1回の申請・決定につき1件。コミットまではメールを送らない。 */
    private ?array $notice=null;
    private bool $deliveryFailed=false;

    public function __construct(private readonly PDO $db, private readonly bool $enabled = false,
                                private readonly ?PortalMailer $mailer=null) {}

    public function noticeFailed():bool { return $this->deliveryFailed; }

    /** 自分の役職と、現在の相互承認権限で確認できる申請だけを返す。受付停止中も読取は可能。 */
    public function overview(int $actor): array
    {
        $this->identity($actor);
        $roles=$this->activeRoles($actor);
        $allowed=[];
        foreach (array_keys(StaffRolePolicy::LABELS) as $role) {
            // 一覧の対象役職を求めるだけ。各行の自己承認は別途同じPolicyで拒否する。
            if (StaffRolePolicy::canApprove(1, 2, $roles, $role)) { $allowed[]=$role; }
        }
        $where='g.user_id=?';$params=[$actor];
        if ($allowed) { $where.=' OR (g.status=\'pending\' AND r.code IN ('.implode(',',array_fill(0,count($allowed),'?')).'))';$params=[...$params,...$allowed]; }
        $rows=$this->query("SELECT g.id,g.user_id,r.code,g.status,g.row_version,u.email,g.valid_from,g.valid_until,g.revoked_at,
            (u.email_verified=1 AND c.status='active') AS subject_active
            FROM portal_user_role_grants g JOIN portal_roles r ON r.id=g.role_id JOIN users u ON u.id=g.user_id
            LEFT JOIN portal_account_controls c ON c.user_id=u.id
            WHERE g.scope_type='global' AND g.scope_club_id IS NULL AND ($where)
            ORDER BY g.id DESC LIMIT 201",$params)->fetchAll(PDO::FETCH_ASSOC);
        $more=count($rows)>200;$rows=array_slice($rows,0,200);
        foreach ($rows as &$row) {
            $row['effective']=$row['status']==='active' && in_array($row['code'],$roles,true);
            $row['can_approve']=(bool)$row['subject_active'] && $row['status']==='pending' && $row['revoked_at']===null && $row['valid_until']===null
                && StaffRolePolicy::canApprove($actor,(int)$row['user_id'],$roles,$row['code']);
        }
        return ['enabled'=>$this->enabled,'roles'=>$roles,'grants'=>$rows,'truncated'=>$more];
    }

    /** 現在有効な全体職務だけを返す。本人の停止、未承認、期限切れ、クラブ限定職務を除外する。 */
    public function activeRoles(int $actor): array
    {
        $this->identity($actor);
        return $this->activeCodes($actor);
    }

    /**
     * 招待・代理申請と本人申請の両方を数える。管理画面のページ上限に左右されず、
     * 他人のメールアドレスや理由は読み込まない。本人には役職名と手続きの種類だけを返す。
     */
    public function dashboard(int $actor):array
    {
        $result=['count'=>0,'mine'=>[]];
        if(!$this->enabled){return $result;}
        $roles=$this->activeRoles($actor);
        $reviewer=(bool)array_intersect(['APPROVER','COMMITTEE','FINANCE'],$roles);
        $rows=$this->query("SELECT x.subject_id,x.requested_by,x.operation,r.code
            FROM portal_staff_role_changes x JOIN portal_roles r ON r.id=x.role_id
            WHERE x.status='pending' AND (x.subject_id=? OR ?=1)
            UNION ALL
            SELECT g.user_id,g.user_id,'register',r.code FROM portal_user_role_grants g
            JOIN portal_roles r ON r.id=g.role_id JOIN users u ON u.id=g.user_id
            JOIN portal_account_controls c ON c.user_id=g.user_id
            WHERE g.status='pending' AND g.scope_type='global' AND g.scope_club_id IS NULL
            AND g.approved_by IS NULL AND g.revoked_at IS NULL AND g.valid_until IS NULL
            AND u.email_verified=1 AND c.status='active' AND (g.user_id=? OR ?=1)",
            [$actor,(int)$reviewer,$actor,(int)$reviewer]);
        foreach($rows as $row){
            $code=StaffRolePolicy::canonical($row['code']);
            if(!isset(StaffRolePolicy::LABELS[$code])){continue;}
            if((int)$row['subject_id']===$actor){
                $result['mine'][]=['role'=>StaffRolePolicy::LABELS[$code],'operation'=>$row['operation']];
            }elseif((int)$row['requested_by']!==$actor&&StaffRolePolicy::canApprove($actor,(int)$row['subject_id'],$roles,$code)){
                $result['count']++;
            }
        }
        return $result;
    }

    /** 本人が希望する役職をpendingで作る。旧entry役割からの自動昇格は行わない。 */
    public function request(int $actor, string $role): array
    {
        return $this->tx(function () use ($actor,$role): array {
            $this->identity($actor,true);
            if (!isset(StaffRolePolicy::LABELS[$role])) { throw new HttpFailure(422,'申請する役職を確認してください'); }
            $this->noPending($actor,$role);
            if ($role==='COMMITTEE' && in_array('FINANCE',$this->activeCodes($actor,true),true)) {
                throw new HttpFailure(409,'運営委員の権限は登録済みです');
            }
            $id=$this->query('SELECT id FROM portal_roles WHERE code=?',[$role])->fetchColumn();
            if (!$id) { throw new HttpFailure(503,'役職マスターの準備が必要です'); }
            $old=$this->query("SELECT * FROM portal_user_role_grants WHERE user_id=? AND role_id=? AND scope_type='global' FOR UPDATE",[$actor,$id])->fetch(PDO::FETCH_ASSOC);
            if ($old) {
                if ($old['status']==='pending') { return ['id'=>(int)$old['id'],'status'=>'pending','replayed'=>true]; }
                throw new HttpFailure(409,'登録済みの権限を確認してください。取消済みの再申請は事務局へ連絡してください');
            }
            $this->query("INSERT INTO portal_user_role_grants(user_id,role_id,scope_type,status,valid_from,granted_by)
                VALUES(?,?,'global','pending',UTC_TIMESTAMP(6),?)",[$actor,$id,$actor]);
            $grant=(int)$this->db->lastInsertId();$this->audit($actor,'STAFF_ROLE_REQUESTED',$grant);
            $this->notice=['staff_role',$grant,false];
            return ['id'=>$grant,'status'=>'pending','replayed'=>false];
        });
    }

    /** 対象grantと実行者の現行grantをロック。対象本人・失効・別スコープ・承認後再実行を拒否する。 */
    public function approve(int $actor, int $grantId, int $version): array
    {
        return $this->tx(function () use ($actor,$grantId,$version): array {
            $this->identity($actor,true);
            $g=$this->query("SELECT g.*,r.code FROM portal_user_role_grants g JOIN portal_roles r ON r.id=g.role_id WHERE g.id=? FOR UPDATE",[$grantId])->fetch(PDO::FETCH_ASSOC);
            if (!$g) { throw new HttpFailure(404,'申請がありません'); }
            $this->identity((int)$g['user_id'],true);
            $roles=$this->activeCodes($actor,true);
            if (!StaffRolePolicy::canApprove($actor,(int)$g['user_id'],$roles,$g['code']) || $g['scope_type']!=='global' || $g['scope_club_id']!==null) {
                throw new HttpFailure(403,'この役職の承認権限がありません。自己承認もできません');
            }
            if ($g['status']!=='pending' || (int)$g['row_version']!==$version || $g['revoked_at']!==null
                || $g['approved_by']!==null || $g['valid_until']!==null) { throw new HttpFailure(409,'申請内容が更新されています'); }
            $this->query("UPDATE portal_user_role_grants SET status='active',approved_by=?,valid_from=UTC_TIMESTAMP(6),row_version=row_version+1 WHERE id=?",[$actor,$grantId]);
            $this->audit($actor,'STAFF_ROLE_APPROVED',$grantId);
            $this->notice=['staff_role',$grantId,true];
            return ['id'=>$grantId,'status'=>'active','row_version'=>$version+1];
        });
    }

    /** 担当者だけが、認証済みの有効なアカウントをメールアドレスの完全一致で探せる。 */
    public function search(int $actor, string $email): ?array
    {
        $this->manager($actor);
        $email=trim($email);
        if (!filter_var($email,FILTER_VALIDATE_EMAIL)) { throw new HttpFailure(422,'メールアドレスを確認してください'); }
        $user=$this->query("SELECT u.id,u.email FROM users u JOIN portal_account_controls c ON c.user_id=u.id
            WHERE u.email=? AND u.email_verified=1 AND u.role_id IN (1,2,3,4) AND c.status='active'",[$email])->fetch(PDO::FETCH_ASSOC);
        if (!$user) { return null; }
        $user['roles']=$this->staffGrants((int)$user['id']);
        return $user;
    }

    /** 申請中に実権限を変更しない。解除は画面で選んだ割当と版の両方を検証する。 */
    public function propose(int $actor, int $subject, string $operation, string $code, string $reason,
                            string $lastDay='', int $grantId=0, int $version=0): int
    {
        return $this->tx(function () use ($actor,$subject,$operation,$code,$reason,$lastDay,$grantId,$version): int {
            $this->manager($actor,true);
            if ($actor===$subject) { throw new HttpFailure(403,'自分の役職は変更できません'); }
            $this->identity($subject,true);
            $reason=trim($reason);
            $this->validateReason($reason);
            if (!in_array($operation,['register','revoke'],true) || !StaffRolePolicy::officeEquivalent($code)
                || ($operation==='register' && !isset(StaffRolePolicy::LABELS[$code]))
                || ($operation==='revoke' && $lastDay!=='')) {
                throw new HttpFailure(422,'操作・役職・任期を確認してください');
            }
            $until=$this->termEnd($lastDay);
            $role=$this->query('SELECT id FROM portal_roles WHERE code=?',[$code])->fetchColumn();
            if (!$role) { throw new HttpFailure(503,'役職マスターを確認してください'); }
            $this->noPending($subject,$code);
            $old=$this->target($subject,$code,$operation,$grantId,$version);
            return $this->saveChange($actor,$subject,$operation,(int)$role,$reason,$until,$old);
        });
    }

    private function validateReason(string $reason): void
    {
        if ($reason==='' || mb_strlen($reason)>300 || preg_match('/[[:cntrl:]]/u',$reason)) {
            throw new HttpFailure(422,'理由を改行なしで1～300文字で入力してください');
        }
    }

    private function saveChange(int $actor,int $subject,string $operation,int $role,string $reason,?string $until,?array $old): int
    {
        $this->query("INSERT INTO portal_staff_role_changes
            (subject_id,role_id,operation,requested_by,requested_at,reason,term_until,grant_id,grant_version,previous_grant)
            VALUES(?,?,?,?,UTC_TIMESTAMP(6),?,?,?,?,?)",
            [$subject,$role,$operation,$actor,$reason,$until,$old['id']??null,$old['row_version']??null,
            $old ? json_encode($old,JSON_THROW_ON_ERROR) : null]);
        $id=(int)$this->db->lastInsertId();
        $this->audit($actor,'STAFF_CHANGE_REQUESTED',$id,'staff_change');
        $this->notice=['staff_change',$id,false];
        return $id;
    }

    /** 担当者本人には、申請理由や他の人の情報を開示せず承認待ちの役職だけを示す。 */
    public function pendingFor(int $actor): array
    {
        $this->identity($actor);
        return $this->query("SELECT r.code,x.operation FROM portal_staff_role_changes x JOIN portal_roles r ON r.id=x.role_id
            WHERE x.subject_id=? AND x.status='pending'",[$actor])->fetchAll(PDO::FETCH_ASSOC);
    }

    /** 判断待ちと処理履歴。自己申請・対象本人には決定ボタンを出さない。 */
    public function changes(int $actor, bool $pending=true, int $before=0): array
    {
        $roles=$this->manager($actor);
        $filter=$pending ? "x.status='pending'" : "x.status<>'pending'";
        $rows=$this->query("SELECT x.id,x.subject_id,x.operation,x.requested_by,x.requested_at,x.reason,x.term_until,
            x.status,x.decided_at,r.code,s.email,q.email AS requester,d.email AS decider
            FROM portal_staff_role_changes x JOIN portal_roles r ON r.id=x.role_id
            JOIN users s ON s.id=x.subject_id JOIN users q ON q.id=x.requested_by LEFT JOIN users d ON d.id=x.decided_by
            WHERE $filter AND (?=0 OR x.id<?) ORDER BY x.id DESC LIMIT 21",[$before,$before])->fetchAll(PDO::FETCH_ASSOC);
        $affected=array_column(array_filter($rows,static fn($x)=>$pending && $x['operation']==='revoke'),'subject_id');
        $retained=[];
        if ($affected) {
            $placeholders=implode(',',array_fill(0,count($affected),'?'));
            $retained=$this->query("SELECT g.user_id,r.code FROM portal_user_role_grants g JOIN portal_roles r ON r.id=g.role_id
                WHERE g.user_id IN ($placeholders) AND ".self::EFFECTIVE,$affected)->fetchAll(PDO::FETCH_GROUP|PDO::FETCH_COLUMN);
        }
        foreach ($rows as &$row) {
            $row['can_decide']=$pending && $actor!==(int)$row['requested_by']
                && StaffRolePolicy::canApprove($actor,(int)$row['subject_id'],$roles,$row['code']);
            $row['can_withdraw']=$pending && $actor===(int)$row['requested_by'];
            $row['remaining']=array_values(array_filter($retained[$row['subject_id']]??[],
                static fn($code)=>StaffRolePolicy::officeEquivalent($code) && $code!==$row['code']));
        }
        return $rows;
    }

    /** 承認・見送り・取り下げは一度だけ。確定直前にも申請者、決定者、対象者の権限を調べる。 */
    public function decide(int $actor, int $id, string $decision): void
    {
        $this->tx(function () use ($actor,$id,$decision): void {
            $roles=$this->manager($actor,true);
            $x=$this->query("SELECT x.*,r.code FROM portal_staff_role_changes x JOIN portal_roles r ON r.id=x.role_id
                WHERE x.id=? FOR UPDATE",[$id])->fetch(PDO::FETCH_ASSOC);
            if (!$x || $x['status']!=='pending') { throw new HttpFailure(409,'この申請は処理済みか、存在しません'); }
            $subject=(int)$x['subject_id'];
            $requester=(int)$x['requested_by'];
            if ($decision==='withdrawn') {
                if ($actor!==$requester) { throw new HttpFailure(403,'申請した人だけが取り下げられます'); }
            } elseif (!in_array($decision,['approved','declined'],true) || $actor===$requester
                || !StaffRolePolicy::canApprove($actor,$subject,$roles,$x['code'])) {
                throw new HttpFailure(403,'この申請は別の承認担当者が判断してください');
            }
            if ($decision==='approved') {
                $this->manager($requester,true);
                $this->identity($subject,true);
                $old=$this->target($subject,$x['code'],$x['operation'],(int)$x['grant_id'],(int)$x['grant_version']);
                if ((int)($old['id']??0)!==(int)$x['grant_id'] || (int)($old['row_version']??0)!==(int)$x['grant_version']) {
                    throw new HttpFailure(409,'申請後に役職が変わりました。もう一度確認してください');
                }
                $this->apply($actor,$x,$old);
            }
            $this->query("UPDATE portal_staff_role_changes SET status=?,decided_by=?,decided_at=UTC_TIMESTAMP(6) WHERE id=?",
                [$decision,$actor,$id]);
            $this->audit($actor,'STAFF_CHANGE_'.strtoupper($decision),$id,'staff_change');
            if($decision==='approved'){$this->notice=['staff_change',$id,true];}
        });
    }

    /** 登録は新規または失効済みの一件だけを更新。以前の委任根拠や承認者は申請時の履歴に残す。 */
    private function apply(int $actor,array $x,?array $old): void
    {
        if ($x['operation']==='revoke') {
            $this->query("UPDATE portal_user_role_grants SET status='revoked',revoked_by=?,revoked_at=UTC_TIMESTAMP(6),
                row_version=row_version+1 WHERE id=?",[$actor,$old['id']]);
            $this->audit($actor,'STAFF_ROLE_REVOKED',(int)$old['id']);
            return;
        }
        if ($x['term_until']!==null && !$this->query('SELECT UTC_TIMESTAMP(6)<?',[$x['term_until']])->fetchColumn()) {
            throw new HttpFailure(409,'任期が終了しています。申請を見送ってください');
        }
        if ($old) {
            $this->query("UPDATE portal_user_role_grants SET status='active',granted_by=?,approved_by=?,bootstrap_approval_ref=NULL,
                valid_from=UTC_TIMESTAMP(6),valid_until=?,revoked_by=NULL,revoked_at=NULL,row_version=row_version+1 WHERE id=?",
                [$x['requested_by'],$actor,$x['term_until'],$old['id']]);
            $grant=(int)$old['id'];
        } else {
            $this->query("INSERT INTO portal_user_role_grants(user_id,role_id,scope_type,status,valid_from,valid_until,granted_by,approved_by)
                VALUES(?,?,'global','active',UTC_TIMESTAMP(6),?,?,?)",[$x['subject_id'],$x['role_id'],$x['term_until'],$x['requested_by'],$actor]);
            $grant=(int)$this->db->lastInsertId();
            $this->query('UPDATE portal_staff_role_changes SET grant_id=? WHERE id=?',[$grant,$x['id']]);
        }
        $this->audit($actor,'STAFF_ROLE_REGISTERED',$grant);
    }

    /** 兼任分は触らない。最後の承認者・運営委員の判定では停止中、期限外、未承認の人を数えない。 */
    private function target(int $subject,string $code,string $operation,int $grant,int $version): ?array
    {
        $old=null;
        foreach ($this->staffGrants($subject,true) as $row) {
            if ($row['code']===$code) { $old=$row; }
            if ($operation==='register' && StaffRolePolicy::canonical($row['code'])===$code && !$row['ended']) {
                throw new HttpFailure(409,'登録済み、就任予定、または申請中の役職です');
            }
        }
        if ($operation==='register') { return $old; }
        if (!$old || !$old['effective'] || (int)$old['id']!==$grant || (int)$old['row_version']!==$version) {
            throw new HttpFailure(409,'解除対象が変わりました。検索し直してください');
        }
        $canonical=StaffRolePolicy::canonical($code);
        if ($canonical!=='OFFICE') {
            $other=$this->query("SELECT g.id FROM portal_user_role_grants g JOIN portal_roles r ON r.id=g.role_id
                JOIN users u ON u.id=g.user_id JOIN portal_account_controls c ON c.user_id=u.id
                WHERE g.user_id<>? AND (r.code=? OR (?='COMMITTEE' AND r.code='FINANCE'))
                AND u.email_verified=1 AND u.role_id IN (1,2,3,4) AND c.status='active' AND ".self::EFFECTIVE." LIMIT 1 FOR UPDATE",
                [$subject,$canonical,$canonical])->fetchColumn();
            if (!$other) { throw new HttpFailure(409,'最後の'.StaffRolePolicy::LABELS[$canonical].'です。先に後任者の登録を完了してください'); }
        }
        return $old;
    }

    private const EFFECTIVE="g.scope_type='global' AND g.scope_club_id IS NULL AND g.status='active'
        AND (g.approved_by IS NOT NULL OR g.bootstrap_approval_ref IS NOT NULL) AND g.revoked_at IS NULL
        AND g.valid_from<=UTC_TIMESTAMP(6) AND (g.valid_until IS NULL OR UTC_TIMESTAMP(6)<g.valid_until)";

    private function staffGrants(int $subject,bool $lock=false): array
    {
        return $this->query("SELECT g.*,r.code,(".self::EFFECTIVE.") AS effective,
            (g.status='revoked' OR (g.status='active' AND g.valid_until<=UTC_TIMESTAMP(6))) AS ended
            FROM portal_user_role_grants g JOIN portal_roles r ON r.id=g.role_id
            WHERE g.user_id=? AND g.scope_type='global' AND g.scope_club_id IS NULL
            AND r.code IN ('OFFICE','COMMITTEE','APPROVER','FINANCE')".($lock?' FOR UPDATE':''),[$subject])->fetchAll(PDO::FETCH_ASSOC);
    }

    private function noPending(int $subject,string $code): void
    {
        if ($this->query("SELECT x.id FROM portal_staff_role_changes x JOIN portal_roles r ON r.id=x.role_id
            WHERE x.subject_id=? AND x.status='pending' AND IF(r.code='FINANCE','COMMITTEE',r.code)=? FOR UPDATE",
            [$subject,StaffRolePolicy::canonical($code)])->fetchColumn()) {
            throw new HttpFailure(409,'この役職の変更はすでに申請中です');
        }
    }

    private function manager(int $actor,bool $lock=false): array
    {
        if (!$this->enabled) { throw new HttpFailure(503,'役職の申請受付は準備中です'); }
        $this->identity($actor,$lock);
        $roles=$this->activeCodes($actor,$lock);
        if (!array_filter($roles,StaffRolePolicy::officeEquivalent(...))) { throw new HttpFailure(403,'担当者権限が必要です'); }
        return $roles;
    }

    private function activeCodes(int $actor,bool $lock=false): array
    {
        return $this->query("SELECT r.code FROM portal_user_role_grants g JOIN portal_roles r ON r.id=g.role_id
            WHERE g.user_id=? AND ".self::EFFECTIVE.($lock?' FOR UPDATE':''),[$actor])->fetchAll(PDO::FETCH_COLUMN);
    }

    /** 日本時間で指定日の終日を含め、翌日0時を排他的な期限として保存する。 */
    private function termEnd(string $day): ?string
    {
        if ($day==='') { return null; }
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$day,new \DateTimeZone('Asia/Tokyo'));
        if (!$date || $date->format('Y-m-d')!==$day || $day<'1000-01-01' || $day>='9999-12-31' || $date->modify('+1 day')<=new \DateTimeImmutable()) {
            throw new HttpFailure(422,'任期の最終日は今日以降の日付を指定してください');
        }
        return $date->modify('+1 day')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** DBの本人状態を毎回検査。認証済みセッション内のキャッシュだけでは判断しない。 */
    private function identity(int $id, bool $lock=false): void
    {
        if (!$this->query("SELECT u.id FROM users u JOIN portal_account_controls c ON c.user_id=u.id
            WHERE u.id=? AND u.email_verified=1 AND u.role_id IN (1,2,3,4) AND c.status='active'".($lock?' FOR UPDATE':''),[$id])->fetchColumn()) {
            throw new HttpFailure(403,'有効な既存アカウントが必要です');
        }
    }
    private function query(string $sql, array $values): \PDOStatement
    {
        $s=$this->db->prepare($sql);$s->execute($values);return $s;
    }
    /** 権限の変更と監査を同じトランザクションに入れ、個人情報や資格番号をログへ写さない。 */
    private function audit(int $actor,string $action,int $grant,string $entity='staff_role'): void
    {
        $this->query("INSERT INTO portal_audit_events(actor_user_id,action,entity_type,entity_id,request_id,changes_redacted,occurred_at)
            VALUES(?,?,?,?,?,'{}',UTC_TIMESTAMP(6))",[$actor,$action,$entity,$grant,bin2hex(random_bytes(16))]);
    }
    /** 受諾・申請・承認が確定した後に最新の宛先と権限を取得し、対象者ごとに1通だけ送る。 */
    private function deliverNotice(string $entity,int $id,bool $completed):void
    {
        $change=$entity==='staff_change';
        $sql=$change
            ?"SELECT x.subject_id,x.requested_by,x.operation,r.code FROM portal_staff_role_changes x
              JOIN portal_roles r ON r.id=x.role_id WHERE x.id=? AND x.status=?"
            :"SELECT g.user_id AS subject_id,g.user_id AS requested_by,'register' AS operation,r.code
              FROM portal_user_role_grants g JOIN portal_roles r ON r.id=g.role_id WHERE g.id=? AND g.status=?";
        $row=$this->query($sql,[$id,$completed?($change?'approved':'active'):'pending'])->fetch(PDO::FETCH_ASSOC);
        if(!$row){return;} // 別の担当者がすでに処理した申請には依頼しない。
        $subject=(int)$row['subject_id'];
        $role=StaffRolePolicy::canonical($row['code']);
        $recipients=[];
        if($completed){
            $email=$this->query("SELECT u.email FROM users u JOIN portal_account_controls c ON c.user_id=u.id
                WHERE u.id=? AND u.email_verified=1 AND c.status='active'",[$subject])->fetchColumn();
            if($email){$recipients[$subject]=$email;}
        }else{
            // 申請者と対象者を除く。兼任者への重複送信を防ぎ、自己承認禁止と相互承認の規則を共用する。
            $candidates=$this->query("SELECT u.id,u.email,r.code FROM portal_user_role_grants g
                JOIN portal_roles r ON r.id=g.role_id JOIN users u ON u.id=g.user_id
                JOIN portal_account_controls c ON c.user_id=u.id
                WHERE u.id<>? AND u.email_verified=1 AND u.role_id IN (1,2,3,4) AND c.status='active'
                AND ".self::EFFECTIVE,[$row['requested_by']]);
            foreach($candidates as $candidate){
                $actor=(int)$candidate['id'];
                if(StaffRolePolicy::canApprove($actor,$subject,[$candidate['code']],$role)){
                    $recipients[$actor]=$candidate['email'];
                }
            }
        }
        if(!$recipients){$this->deliveryFailed=true;}
        foreach($recipients as $email){
            try{
                $this->mailer->sendStaffRole($email,StaffRolePolicy::LABELS[$role],$row['operation']==='revoke',$completed);
            }catch(\Throwable){
                // 1宛先で失敗しても他の承認担当者には送る。個人情報をログに含めない。
                $this->deliveryFailed=true;
            }
        }
        if($this->deliveryFailed){error_log("Staff role mail incomplete: $entity #$id");}
    }

    private function tx(callable $operation): mixed
    {
        if (!$this->enabled) { throw new HttpFailure(503,'役職の申請受付は準備中です'); }
        if ($this->db->inTransaction()) { throw new \LogicException('Independent staff transaction required'); }
        $this->notice=null;
        $this->deliveryFailed=false;
        $this->db->beginTransaction();
        try {
            // 複数の同時解除が互いを後任者として数えないよう、全職務の更新を同じ順で直列化する。
            $this->query("SELECT id FROM portal_roles WHERE code='OFFICE' FOR UPDATE",[])->fetchColumn()
                ?: throw new HttpFailure(503,'役職マスターを確認してください');
            $result=$operation();$this->db->commit();
        }
        catch (\Throwable $error) { if ($this->db->inTransaction()) { $this->db->rollBack(); }throw $error; }
        // 配送エラーで確定済みの権限を巻き戻したり、画面の再送を促したりしない。
        if($this->notice!==null&&$this->mailer!==null){
            try{$this->deliverNotice(...$this->notice);}
            catch(\Throwable){$this->deliveryFailed=true;error_log('Staff role notification unavailable');}
        }
        return $result;
    }
}
