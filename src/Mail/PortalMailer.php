<?php
// Path: src/Mail/PortalMailer.php
// 機能: 新規ポータル通知の差出人とURLを固定する。既存メール設定・差出人・キューは変更せず、自動送信は初期停止する。
declare(strict_types=1);
namespace Jmrc\Mail;

final class PortalMailer
{
    public const FROM = 'portal@jmrc-kinki.com';
    private const STAFF_FROM = 'system@jmrc-kinki.com';
    public const ORIGIN = 'https://jmrc-kinki.com';

    public function __construct(private readonly \Closure $transport, private readonly bool $enabled = false) {}

    /** 外部入力のURLをメール本文のリンクとして採用せず、既知のポータル経路だけを生成する。 */
    public static function link(string $page): string
    {
        $pages = ['staff_roles'=>'/manage/staff-roles.php', 'staff_invite'=>'/manage/staff-invite.php', 'dashboard'=>'/manage/', 'club'=>'/manage/club-register.php', 'billing'=>'/manage/billing.php'];
        if (!isset($pages[$page])) { throw new \InvalidArgumentException('Unknown portal mail page'); }
        return self::ORIGIN.$pages[$page];
    }

    /** 既存のsend_mail関数を呼ぶ側から注入する。戻り値不明・失敗時は自動で再送しない。 */
    public function send(string $to, string $subject, string $body): void
    {
        $this->deliver(self::FROM,$to,$subject,$body);
    }

    /** 招待の差出人と返信先を専用アドレスにする。画面からの指定は受け付けない。 */
    public function sendStaffInvitation(string $to, string $body): void
    {
        $this->deliver(self::STAFF_FROM,$to,'JMRC近畿ポータルの担当者登録',$body);
    }

    /** 招待リンク・申請理由・宛先一覧は含めず、認証が必要な管理画面へ案内する。 */
    public function sendStaffRole(string $to,string $role,bool $remove,bool $completed):void
    {
        $item=$role.'の'.($remove?'解除':'登録');
        if($completed){
            $subject='【承認完了】'.$item;
            $message='あなたの'.$item."が承認されました。\n";
            $message.=$remove?'この役職の権限は解除されました。アカウントは引き続き使えます。'
                :'マイページを開き直すと、担当の業務を利用できます。';
            $link=self::link('dashboard');
        }else{
            $subject='【承認依頼】'.$item;
            $message=$item."の申請が届きました。\nサインインして「ユーザー・権限管理」で対象者と申請内容を確認してください。\n"
                .'すでに別の担当者が処理した場合、承認は不要です。';
            $link=self::link('staff_roles');
        }
        $this->deliver(self::STAFF_FROM,$to,$subject.'｜JMRC近畿ポータル',$message."\n\n".$link);
    }

    /** 全通知で宛先の検査と送信失敗時の処理を共通にする。 */
    private function deliver(string $from, string $to, string $subject, string $body): void
    {
        if (!$this->enabled) { throw new \RuntimeException('Portal mail delivery is held'); }
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $to.$subject) || trim($subject)==='' || trim($body)==='') {
            throw new \InvalidArgumentException('Invalid portal message');
        }
        $options = ['from_email'=>$from, 'from_name'=>'JMRC近畿ポータル',
            'reply_to_email'=>$from, 'reply_to_name'=>'JMRC近畿ポータル'];
        if (($this->transport)($to, $subject, $body, $options) !== true) {
            throw new \RuntimeException('Delivery unconfirmed; check receipt before retrying');
        }
    }
}
