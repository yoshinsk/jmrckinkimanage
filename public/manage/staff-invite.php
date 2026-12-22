<?php
// Path: public/manage/staff-invite.php
// 機能: 招待された本人がパスワードを設定する。GETだけでは招待を使わず、登録後も役職は承認待ちとする。
declare(strict_types=1);
use Jmrc\Auth\HttpFailure;
use Jmrc\Auth\StaffRoleService;
require_once __DIR__.'/_bootstrap.php';
require_once __DIR__.'/_card-public.php';
header('Referrer-Policy: no-referrer');
$config=jmrc_auth_config();
if (($config['staff_role_requests_enabled']??false)!==true || ($config['staff_invitations_enabled']??false)!==true) {
    throw new HttpFailure(404,'招待の受付を停止しています');
}
$auth=jmrc_auth();
if ($auth->identity()) { throw new HttpFailure(409,'現在のアカウントからサインアウトして、招待メールを開き直してください'); }
if ($_SERVER['REQUEST_METHOD']==='POST') {
    $auth->verifyCsrf($_POST['_csrf']??null);
    foreach (['token','password','password_confirm'] as $key) {
        if (!is_string($_POST[$key]??null)) { throw new HttpFailure(422,'入力内容を確認してください'); }
    }
    $service=new StaffRoleService(jmrc_db(),true,jmrc_staff_mailer());
    $service->acceptInvitation($_POST['token'],$_POST['password'],$_POST['password_confirm']);
    $_SESSION['staff_invite_done']=$service->noticeFailed()?'mail_failed':'pending';
    header('Location: /manage/staff-invite.php',true,303);
    exit;
}
if ($_SERVER['REQUEST_METHOD']!=='GET') { throw new HttpFailure(405,'GETまたはPOSTを使用してください'); }
$done=$_SESSION['staff_invite_done']??false;
unset($_SESSION['staff_invite_done']);
?>
<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>担当者の登録 | JMRC近畿ポータル</title><link rel="stylesheet" href="/manage/assets/dashboard.css"><link rel="stylesheet" href="/manage/assets/office.css">
</head><body><main class="portal-container office-page"><p>JMRC近畿ポータル</p><h1>担当者の登録</h1>
<?php if ($done): ?>
<p class="office-success">アカウントを作成しました。役職の登録は承認待ちです。別の担当者が承認すると、担当の業務を利用できます。再申請は不要です。</p>
<?php if($done==='mail_failed'):?><p>承認依頼メールを送れなかった宛先があります。事務局に承認状況をお問い合わせください。</p><?php endif;?>
<a class="office-button" href="/manage/">サインインする</a>
<?php else: ?>
<p id="invite-note">招待メールのリンクから開いてください。登録にはJavaScriptが必要です。</p>
<form method="post" action="/manage/staff-invite.php" class="office-form">
<input type="hidden" name="_csrf" value="<?=htmlspecialchars($auth->csrfToken(),ENT_QUOTES,'UTF-8')?>">
<input type="hidden" name="token">
<?php foreach (['password'=>'新しいパスワード','password_confirm'=>'もう一度同じパスワードを入力'] as $name=>$label): ?>
<div class="office-field office-wide"><label for="<?=$name?>"><?=$label?></label>
<input type="password" autocomplete="new-password" name="<?=$name?>" id="<?=$name?>" minlength="12" maxlength="72" required></div>
<?php endforeach; ?>
<div class="office-submit"><button class="office-button" disabled>パスワードを設定して役職を申請する</button></div>
</form><script src="/manage/assets/staff-invite.js" defer></script><link rel="stylesheet" href="/manage/assets/operation-help.css"><script src="/manage/assets/operation-help.js" defer></script>
<?php endif; ?></main></body></html>
