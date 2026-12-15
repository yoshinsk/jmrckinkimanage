<?php
// Path: src/Auth/StaffInvitations.php
// 機能: 担当者専用の招待を発行し、メール受領者のパスワード設定と登録申請を一括保存する。
declare(strict_types=1);
namespace Jmrc\Auth;
use Jmrc\Mail\PortalMailer;

trait StaffInvitations
{
    /** 配信前は使用不可。DBロック中にメール送信を待たず、不達時にはリンクを無効にする。 */
    public function invite(int $actor,string $email,string $code,string $reason,string $lastDay,PortalMailer $mailer): int
    {
        $email=trim($email);
        $reason=trim($reason);
        $token=bin2hex(random_bytes(32));
        $id=$this->tx(function () use ($actor,$email,$code,$reason,$lastDay,$token): int {
            $this->manager($actor,true);
            if (!isset(StaffRolePolicy::LABELS[$code]) || strlen($email)>190 || !filter_var($email,FILTER_VALIDATE_EMAIL)) {
                throw new HttpFailure(422,'招待先と役職を確認してください');
            }
            $this->validateReason($reason);
            $this->unusedEmail($email);
            $until=$this->termEnd($lastDay);
            $this->query("UPDATE portal_staff_invitations SET status='expired',resolved_at=UTC_TIMESTAMP(6)
                WHERE open_email=? AND expires_at<=UTC_TIMESTAMP(6)",[$email]);
            if ($this->query("SELECT id FROM portal_staff_invitations WHERE open_email=? FOR UPDATE",[$email])->fetchColumn()) {
                throw new HttpFailure(409,'招待済みです。再送する場合は先に招待を取り消してください');
            }
            $this->query("INSERT INTO portal_staff_invitations(email,role_code,invited_by,reason,term_until,token_hash,created_at,expires_at,status)
                VALUES(?,?,?,?,?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)+INTERVAL 24 HOUR,'sending')",
                [$email,$code,$actor,$reason,$until,hash('sha256',$token)]);
            $id=(int)$this->db->lastInsertId();
            $this->audit($actor,'STAFF_INVITED',$id,'staff_invite');
            return $id;
        });
        try {
            // URLのフラグメントを使用してアクセスログやRefererに招待値を残さない。
            $url=PortalMailer::link('staff_invite').'#'.$token;
            $mailer->send($email,'JMRC近畿ポータルの担当者登録',StaffRolePolicy::LABELS[$code]."の担当者として招待されました。\n"
                ."24時間以内に次のリンクを開き、ご自身でパスワードを設定してください。\n".$url
                ."\n\n登録後、別の担当者が承認すると役職を利用できます。心当たりがない場合は操作しないでください。");
            $sent=true;
        } catch (\Throwable) {
            $sent=false;
        }
        $this->tx(function () use ($actor,$id,$sent): void {
            $updated=$this->query("UPDATE portal_staff_invitations SET status=?,resolved_at=IF(?=1,NULL,UTC_TIMESTAMP(6))
                WHERE id=? AND status='sending'",[$sent?'sent':'failed',(int)$sent,$id]);
            if (!$updated->rowCount()) { throw new HttpFailure(409,'招待はすでに取り消されています'); }
            $this->audit($actor,$sent?'STAFF_INVITE_SENT':'STAFF_INVITE_FAILED',$id,'staff_invite');
        });
        if (!$sent) { throw new HttpFailure(503,'送信を確認できなかったため招待を無効にしました。送信設定を確認してください'); }
        return $id;
    }

    /** 既存・停止中・メール変更中のアカウントは引き継いだり上書きしたりしない。 */
    private function unusedEmail(string $email): void
    {
        if ($this->query('SELECT id FROM users WHERE email=? OR pending_email=? LIMIT 1',[$email,$email])->fetchColumn()) {
            throw new HttpFailure(409,'登録済みか変更手続き中のメールアドレスです。既存アカウントを確認してください');
        }
    }

    public function invitations(int $actor): array
    {
        $this->manager($actor);
        return $this->query("SELECT id,email,role_code,expires_at FROM portal_staff_invitations
            WHERE open_email IS NOT NULL AND expires_at>UTC_TIMESTAMP(6) ORDER BY id DESC",[])->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function cancelInvitation(int $actor,int $id): void
    {
        $this->tx(function () use ($actor,$id): void {
            $this->manager($actor,true);
            if (!$this->query("UPDATE portal_staff_invitations SET status='cancelled',resolved_at=UTC_TIMESTAMP(6)
                WHERE id=? AND open_email IS NOT NULL AND expires_at>UTC_TIMESTAMP(6)",[$id])->rowCount()) {
                throw new HttpFailure(409,'この招待はすでに無効です');
            }
            $this->audit($actor,'STAFF_INVITE_CANCELLED',$id,'staff_invite');
        });
    }

    /** 本人の確認後も役職は承認待ち。エントラントや既存管理者の権限・プロフィールは作らない。 */
    public function acceptInvitation(string $token,string $password,string $confirmation): int
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/',$token)) { throw new HttpFailure(422,'メールの招待リンクから開き直してください'); }
        if ($password!==$confirmation || strlen($password)<12 || strlen($password)>72 || str_contains($password,"\0")) {
            throw new HttpFailure(422,'パスワードは12～72バイトで、同じものを2回入力してください');
        }
        // 無効なトークンで高負荷なハッシュ処理を行わず、計算中の失効も下のロック取得後に検査する。
        $hash=hash('sha256',$token);
        $select="SELECT * FROM portal_staff_invitations WHERE token_hash=? AND status='sent'
            AND expires_at>UTC_TIMESTAMP(6) AND (term_until IS NULL OR term_until>UTC_TIMESTAMP(6))";
        $invalid='この招待は使えません。未登録の場合は事務局に再招待を依頼してください';
        if (!$this->enabled || !$this->query($select,[$hash])->fetchColumn()) { throw new HttpFailure(410,$invalid); }
        $credential=password_hash($password,PASSWORD_DEFAULT);
        return $this->tx(function () use ($select,$hash,$credential,$invalid): int {
            $invite=$this->query($select.' FOR UPDATE',[$hash])->fetch(\PDO::FETCH_ASSOC);
            if (!$invite) { throw new HttpFailure(410,$invalid); }
            $actor=(int)$invite['invited_by'];
            $this->manager($actor,true);
            $this->unusedEmail($invite['email']);
            $insert=$this->query("INSERT INTO users(role_id,email,email_verified,password_hash)
                SELECT id,?,1,? FROM roles WHERE id=4 AND name='PORTAL_STAFF'",[$invite['email'],$credential]);
            if ($insert->rowCount()!==1) { throw new HttpFailure(503,'招待用アカウントの準備が必要です'); }
            $subject=(int)$this->db->lastInsertId();
            $this->query("INSERT INTO portal_account_controls(user_id) SELECT ? WHERE NOT EXISTS
                (SELECT 1 FROM portal_account_controls WHERE user_id=?)",[$subject,$subject]);
            $this->identity($subject,true);
            $code=$invite['role_code'];
            $role=$this->query('SELECT id FROM portal_roles WHERE code=?',[$code])->fetchColumn();
            $this->saveChange($actor,$subject,'register',(int)$role,$invite['reason'],$invite['term_until'],null);
            $this->query("UPDATE portal_staff_invitations SET status='accepted',accepted_by=?,resolved_at=UTC_TIMESTAMP(6) WHERE id=?",
                [$subject,$invite['id']]);
            $this->audit($subject,'STAFF_INVITE_ACCEPTED',(int)$invite['id'],'staff_invite');
            return $subject;
        });
    }
}
