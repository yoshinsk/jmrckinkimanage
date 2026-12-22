<?php
// Path: public/manage/_bootstrap.php
// 機能: manageの公開入口からWeb非公開の共通認証を読み込む。
declare(strict_types=1);
$authBootstrap = getenv('JMRC_AUTH_BOOTSTRAP') ?: '/var/www/vhosts/gymkinki.com/private/jmrc-portal/current/src/bootstrap.php';
if (!$authBootstrap || !is_file($authBootstrap)) {
    http_response_code(503);
    exit('Authentication service unavailable');
}
require_once $authBootstrap;
// 本人照合・CSRF・業務検証は各処理で継続。CSVアップロード原本と認証用照合値は変換しない。
$_POST=\Jmrc\Input\TextInput::http($_POST);
$_GET=\Jmrc\Input\TextInput::http($_GET);
jmrc_auth();
require_once dirname($authBootstrap).'/Mail/ClubActivityMail.php';

// 招待と役職通知は同じメール設定で送る。ポータル側の設定は送信後に必ず戻す。
function jmrc_staff_mailer(): \Jmrc\Mail\PortalMailer
{
    return new \Jmrc\Mail\PortalMailer(static function($to,$subject,$body,$options):bool{
        global $config;
        $saved=$config??null;
        try{
            $config=require dirname(__DIR__).'/entry/common/config.php';
            require_once dirname(__DIR__).'/entry/common/mailer.php';
            return send_mail($to,$subject,$body,$options);
        }finally{$config=$saved;}
    },(jmrc_auth_config()['staff_invitations_enabled']??false)===true);
}

// Webの本番設定が明示的に許可したときだけ通知を有効にする。テスト用の配送先はHTTPから指定できない。
function jmrc_club_mailer(): \Jmrc\Mail\PortalMailer
{
    $transport=static function($to,$subject,$body,$options):bool{
        global $config;
        $saved=$config??null;
        try{
            $config=require dirname(__DIR__).'/entry/common/config.php';
            require_once dirname(__DIR__).'/entry/common/mailer.php';
            $options['reply_to_email']='support@jmrc-kinki.com';
            return send_mail($to,$subject,$body,$options);
        }finally{$config=$saved;}
    };
    return new \Jmrc\Mail\PortalMailer($transport,true);
}
if((jmrc_auth_config()['club_activity_mail_enabled']??false)===true){
    \Jmrc\Mail\ClubActivityMail::enable(jmrc_club_mailer());
}
