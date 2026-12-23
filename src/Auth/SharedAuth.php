<?php
// Path: src/Auth/SharedAuth.php
// 機能: usersとPHPセッションをentry/manageで共有し、DBの状態・権限を毎要求で確認する。
declare(strict_types=1);

namespace Jmrc\Auth;

use PDO;

final class SharedAuth
{
    private const PERMISSIONS = [
        'club.members.read', 'club.affiliations.approve', 'billing.confirm',
        'billing.correct', 'portal.content.write', 'accounts.manage', 'temporary.approve',
        'club.registration.write', 'club.registration.approve',
        'identifiers.migrate',
        'insurance.export',
        'billing.accounts.manage', 'profiles.correct',
    ];
    private const ROLE_PATHS = [1 => '/entry/admin/events.php', 2 => '/entry/club/events.php', 3 => '/entry/entrant/events.php'];
    private const RETURNS = ['dashboard' => '/manage/'];

    /** 招待担当者がエントリー側の管理者・クラブ・エントラントに昇格しないよう、専用種別を照合する。 */
    private function knownRole(int $id): bool
    {
        return isset(self::ROLE_PATHS[$id]) || ($id===4 && (bool)$this->db->query(
            "SELECT id FROM roles WHERE id=4 AND name='PORTAL_STAFF'")->fetchColumn());
    }

    public function __construct(private readonly PDO $db, private readonly array $session)
    {
        // 異なるbootstrapが開始済みなら混在させず停止する。保存先作成/権限変更は運用側で行う。
        if (session_status() !== PHP_SESSION_NONE || headers_sent()) {
            throw new \LogicException('Shared session must start before output and legacy bootstrap');
        }
        $path = $session['save_path'] ?? '';
        if (!is_string($path) || !is_dir($path) || !is_writable($path) || !is_readable($path)) {
            throw new \RuntimeException('Shared session directory unavailable');
        }
        $lifetime = $session['lifetime'] ?? 2592000;
        if (!is_int($lifetime) || $lifetime < 1 || !is_bool($session['secure'] ?? null)) {
            throw new \InvalidArgumentException('Explicit session lifetime/secure setting required');
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.save_handler', 'files');
        ini_set('session.serialize_handler', 'php');
        ini_set('session.gc_maxlifetime', (string)$lifetime);
        session_name($session['name'] ?? 'PHPSESSID');
        session_save_path($path);
        session_set_cookie_params([
            'lifetime' => $lifetime, 'path' => '/', 'secure' => $session['secure'],
            'httponly' => true, 'samesite' => 'Lax',
        ]);
        if (!session_start()) {
            throw new \RuntimeException('Shared session unavailable');
        }
        header('Cache-Control: no-store');
        // 旧uidだけのセッションもここで検証し、portal側だけ失効する抜けを作らない。
        $this->identity();
    }

    /** パスワードと有効アカウントを確認し、旧互換キーを保持してセッションを新しくする。 */
    public function login(string $email, string $password): bool
    {
        $statement = $this->db->prepare('SELECT u.id,u.role_id,u.email_verified,u.password_hash,c.status,c.auth_version
            FROM users u LEFT JOIN portal_account_controls c ON c.user_id=u.id WHERE u.email=?');
        $statement->execute([$email]);
        $user = $statement->fetch(PDO::FETCH_ASSOC);
        // 未登録メールでもハッシュ照合を実行する。これは公開のダミーハッシュで実資格情報ではない。
        $hash = $user['password_hash'] ?? '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi';
        $valid = password_verify($password, $hash);
        if (!$valid || !$user || $user['status'] !== 'active' || (int)$user['email_verified'] !== 1
            || !$this->knownRole((int)$user['role_id'])) {
            $this->audit('AUTH_LOGIN_DENIED', $user ? (int)$user['id'] : null);
            $this->clear();
            return false;
        }
        $this->audit('AUTH_LOGIN', (int)$user['id']);
        $this->clear();
        $_SESSION['uid'] = (int)$user['id'];
        $_SESSION['rid'] = (int)$user['role_id'];
        $_SESSION['verified'] = true;
        $_SESSION['portal'] = [
            'auth_version' => (int)$user['auth_version'],
            // 既存reset_handlerが直接ハッシュを更新しても次要求で旧セッションを失効させる。
            'credential_stamp' => hash('sha256', $user['password_hash']),
        ];
        $this->csrfToken();
        return true;
    }

    /** セッションのrole/verifiedを信用せず、現在のDB行・認証版・メール状態を確認する。 */
    public function identity(): ?array
    {
        if (!isset($_SESSION['uid'])) {
            return null;
        }
        if (!is_int($_SESSION['uid']) || $_SESSION['uid'] < 1) {
            $this->clear();
            return null;
        }
        $statement = $this->db->prepare('SELECT u.id,u.email,u.role_id,u.email_verified,u.password_hash,u.pending_email,u.created_at,u.updated_at,c.status,c.auth_version
            FROM users u LEFT JOIN portal_account_controls c ON c.user_id=u.id WHERE u.id=?');
        $statement->execute([$_SESSION['uid']]);
        $user = $statement->fetch(PDO::FETCH_ASSOC);
        // 初回切替の限定期間だけ、旧認証が発行したログイン済みセッションを引き継ぐ。
        // 新形式の破損・失効セッションは引継ぎ対象にせず、通常の認証版/パスワード検査で拒否する。
        $until=$this->session['legacy_session_until']??null;
        if($user && !array_key_exists('portal',$_SESSION) && ($_SESSION['verified']??null)===true
            && ($_SESSION['rid']??null)===(int)$user['role_id'] && $user['status']==='active' && (int)$user['email_verified']===1
            && is_string($until) && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$/D',$until)
            && strcmp(gmdate('Y-m-d\\TH:i:s\\Z'),$until)<0 && $this->knownRole((int)$user['role_id'])){
            $this->audit('AUTH_SESSION_UPGRADED',(int)$user['id']);
            $_SESSION['portal']=['auth_version'=>(int)$user['auth_version'],'credential_stamp'=>hash('sha256',$user['password_hash'])];
        }
        $version = $_SESSION['portal']['auth_version'] ?? null;
        $stamp = $_SESSION['portal']['credential_stamp'] ?? null;
        if (!$user || $user['status'] !== 'active' || (int)$user['email_verified'] !== 1
            || !is_int($version) || $version !== (int)$user['auth_version']
            || !is_string($stamp) || !hash_equals(hash('sha256', $user['password_hash']), $stamp)
            || !$this->knownRole((int)$user['role_id'])) {
            $this->clear();
            return null;
        }
        $_SESSION['rid'] = (int)$user['role_id'];
        $_SESSION['verified'] = true;
        return ['id' => (int)$user['id'], 'email' => $user['email'], 'role_id' => (int)$user['role_id'],
            'email_verified' => 1, 'pending_email' => $user['pending_email'],
            'created_at' => $user['created_at'], 'updated_at' => $user['updated_at']];
    }

    /** 通知に使う閲覧ページだけを許可する。ログインの前後で同じ条件を確認する。 */
    public static function isMailPage(string $path): bool
    {
        return (bool)preg_match('~\A/manage/(?:'
            .'club-finance\.php\?intake=[1-9][0-9]{0,9}(?:&charge=(?:annual|joining|refund-[1-9][0-9]{0,9}))?'
            .'|club-register\.php(?:\?id=[1-9][0-9]{0,9})?'
            .'|clubs\.php\?id=[1-9][0-9]{0,9}'
            .'|billing\.php(?:\?invoice=[1-9][0-9]{0,9})?'
            .'|staff-roles\.php)\z~D', $path);
    }

    /** 未認証なら通知の閲覧は共通サインインへ誘導し、ほかの操作は拒否する。 */
    public function requireIdentity(): array
    {
        $user = $this->identity();
        if ($user !== null) { return $user; }

        // 閲覧のGETだけを復帰対象にする。操作の再送、招待トークンの転送、JSONへのHTML応答を避ける。
        $path = $_SERVER['REQUEST_URI'] ?? '';
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && self::isMailPage($path)) {
            header('Referrer-Policy: no-referrer');
            header('Location: /entry/login.php?' . http_build_query(['app'=>'manage', 'return_key'=>$path]), true, 303);
            exit;
        }
        throw new HttpFailure(401, 'Authentication required');
    }

    /** portalの明示権限だけを照会する。旧JMRC_ADMINや自己申告のclub_idから昇格しない。 */
    public function can(string $permission, ?int $clubId = null): bool
    {
        $user = $this->identity();
        if (!$user || !in_array($permission, self::PERMISSIONS, true) || ($clubId !== null && $clubId < 1)) {
            return false;
        }
        $statement = $this->db->prepare("SELECT 1 FROM portal_user_role_grants g
            JOIN portal_roles r ON r.id=g.role_id
            JOIN portal_role_permissions p ON p.role_id=g.role_id
            WHERE g.user_id=? AND p.permission_code=? AND g.status='active'
              AND (g.approved_by IS NOT NULL OR g.bootstrap_approval_ref IS NOT NULL) AND g.revoked_at IS NULL
              AND g.valid_from<=UTC_TIMESTAMP(6)
              AND (g.valid_until IS NULL OR UTC_TIMESTAMP(6)<g.valid_until)
              AND ((g.scope_type='global' AND g.scope_club_id IS NULL AND r.code<>'CLUB_REP' AND p.permission_code<>'temporary.approve')
                OR (g.scope_type='club' AND g.scope_club_id=?)) LIMIT 1");
        $statement->execute([$user['id'], $permission, $clubId]);
        return $statement->fetchColumn() !== false;
    }

    /** 全ダウンロード/書込経路もこのチェックを使用し、対象行の所属は業務サービスで再確認する。 */
    public function requirePermission(string $permission, ?int $clubId = null): void
    {
        $this->requireIdentity();
        if (!$this->can($permission, $clubId)) {
            throw new HttpFailure(403, 'Forbidden');
        }
    }

    /** 匿名フォームを含めセッション固有トークンを生成し、ログイン時に必ず更新する。 */
    public function csrfToken(): string
    {
        if (!isset($_SESSION['_csrf']) || !is_string($_SESSION['_csrf']) || strlen($_SESSION['_csrf']) !== 64) {
            $_SESSION['_csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['_csrf'];
    }

    /** 欠落・配列・空文字・異なるセッションのPOSTを拒否する。 */
    public function verifyCsrf(mixed $token): void
    {
        $expected = $_SESSION['_csrf'] ?? null;
        if (!is_string($token) || !is_string($expected) || $token === '' || $expected === '' || !hash_equals($expected, $token)) {
            throw new HttpFailure(400, 'Invalid CSRF token');
        }
    }

    /** 副作用はPOST+CSRFに限定。監査書込に失敗してもログアウトの失効処理は行う。 */
    public function logout(string $method, mixed $token): void
    {
        if ($method !== 'POST') {
            throw new HttpFailure(405, 'POST required');
        }
        $this->verifyCsrf($token);
        try {
            $user = $this->identity();
            if ($user) {
                $this->audit('AUTH_LOGOUT', $user['id']);
            }
        } finally {
            $_SESSION = [];
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 3600, 'path' => '/', 'secure' => $params['secure'],
                'httponly' => true, 'samesite' => 'Lax',
            ]);
            session_destroy();
        }
    }

    /** マイページから競技会へ進むときだけ、既存エントリーの役割別一覧を使う。 */
    public static function entryEventsPath(int $roleId): string
    {
        return self::ROLE_PATHS[$roleId] ?? throw new HttpFailure(403, 'Unknown entry role');
    }

    /** 共通の既定先はマイページ。申込途中の復帰先には既存の許可条件を適用する。 */
    public function afterLogin(mixed $app, mixed $key, mixed $next): string
    {
        $user = $this->requireIdentity();
        if ($app !== null || $key !== null) {
            // フォームから戻る値も再検査する。遷移先で申請者・担当者の権限を改めて照合する。
            if ($app === 'manage' && is_string($key) && self::isMailPage($key)) {
                return $key;
            }
            if ($app !== 'manage' || !is_string($key) || !isset(self::RETURNS[$key])) {
                throw new HttpFailure(400, 'Invalid return destination');
            }
            return self::RETURNS[$key];
        }
        // 従来のnext優先はENTRANTのみを維持。パスを固定のentryディレクトリへ閉じる。
        if ($next !== null && $next !== '') {
            if (!is_string($next) || (!preg_match('~^/?(?:entrant|club|admin)/[a-zA-Z0-9_-]+\.php$~D', $next)
                && !preg_match('~^entrant/entries\.php\?action=create&event_id=[1-9][0-9]*$~D', $next))) {
                throw new HttpFailure(400, 'Invalid return destination');
            }
            if ($user['role_id'] === 3 && str_starts_with(ltrim($next, '/'), 'entrant/')) {
                return '/entry/' . ltrim($next, '/');
            }
        }
        return self::RETURNS['dashboard'];
    }

    /** 旧セッションIDを破棄し、認証/選択scope/CSRFをまとめて消す。 */
    private function clear(): void
    {
        $_SESSION = [];
        if (!session_regenerate_id(true)) {
            throw new \RuntimeException('Session renewal failed');
        }
    }

    /** 監査にはパスワード・メール・セッションID・個人番号を記録しない。 */
    private function audit(string $action, ?int $userId): void
    {
        $statement = $this->db->prepare("INSERT INTO portal_audit_events
            (actor_user_id,action,entity_type,entity_id,request_id,changes_redacted,occurred_at)
            VALUES (?,?,'account',?,?, '{}',UTC_TIMESTAMP(6))");
        $statement->execute([$userId, $action, $userId ?? 0, bin2hex(random_bytes(16))]);
    }
}
