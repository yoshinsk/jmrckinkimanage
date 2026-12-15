<?php
// Path: src/Mail/PortalMailer.php
// 機能: 新規ポータル通知の差出人とURLを固定する。既存メール設定・差出人・キューは変更せず、自動送信は初期停止する。
declare(strict_types=1);
namespace Jmrc\Mail;

final class PortalMailer
{
    public const FROM = 'portal@jmrc-kinki.com';
    public const ORIGIN = 'https://jmrc-kinki.com';

    public function __construct(private readonly \Closure $transport, private readonly bool $enabled = false) {}

    /** 外部入力のURLをメール本文のリンクとして採用せず、既知のポータル経路だけを生成する。 */
    public static function link(string $page): string
    {
        $pages = ['staff_invite'=>'/manage/staff-invite.php', 'dashboard'=>'/manage/', 'club'=>'/manage/club-register.php', 'billing'=>'/manage/billing.php'];
        if (!isset($pages[$page])) { throw new \InvalidArgumentException('Unknown portal mail page'); }
        return self::ORIGIN.$pages[$page];
    }

    /** 既存のsend_mail関数を呼ぶ側から注入する。戻り値不明・失敗時は自動で再送しない。 */
    public function send(string $to, string $subject, string $body): void
    {
        if (!$this->enabled) { throw new \RuntimeException('Portal mail delivery is held'); }
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $to.$subject) || trim($subject)==='' || trim($body)==='') {
            throw new \InvalidArgumentException('Invalid portal message');
        }
        $options = ['from_email'=>self::FROM, 'from_name'=>'JMRC近畿ポータル',
            'reply_to_email'=>self::FROM, 'reply_to_name'=>'JMRC近畿ポータル'];
        if (($this->transport)($to, $subject, $body, $options) !== true) {
            throw new \RuntimeException('Delivery unconfirmed; check receipt before retrying');
        }
    }
}
