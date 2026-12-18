<?php
// Path: public/manage/club-mail-resend.php
// 機能: 事務局の再送確認を一回限りの操作に結び付け、処理後は元の申請の履歴に戻す。
declare(strict_types=1);
require_once __DIR__.'/_bootstrap.php';
require_once dirname($authBootstrap).'/Mail/ClubMailResend.php';
require_once __DIR__.'/_office-layout.php';

use Jmrc\Auth\HttpFailure;
use Jmrc\Mail\ClubMailResend;

$auth=jmrc_auth();
$actor=(int)$auth->requireIdentity()['id'];
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
if($_SERVER['REQUEST_METHOD']!=='POST'){throw new HttpFailure(405,'送信履歴から開いてください。');}
$auth->verifyCsrf($_POST['_csrf']??null);
$service=new ClubMailResend(jmrc_db(),jmrc_auth_config());
$e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
$back='/manage/club-register.php';
$action=$_POST['action']??null;
try{
    if($action==='preview'){
        $type=$_POST['type']??null;
        $intake=filter_var($_POST['intake']??null,FILTER_VALIDATE_INT);
        $latest=filter_var($_POST['latest']??null,FILTER_VALIDATE_INT);
        if(!is_string($type)||$intake<1||$latest<1){throw new HttpFailure(422,'送信履歴からメールを選び直してください。');}
    }elseif($action==='confirm'){
        // 宛先や本文、対象をブラウザーから受け取らない。古い確認画面や二重クリックは送信前に止める。
        $ticket=$_SESSION['club_resend_ticket']??null;
        $token=$_POST['ticket']??null;
        if(!$ticket||$ticket['actor']!==$actor||$ticket['expires']<=time()||!is_string($token)||!hash_equals($ticket['token'],$token)){
            throw new HttpFailure(409,'この確認画面は使用済みか、有効期限が切れています。もう一度送る前に送信履歴を確認してください。');
        }
        unset($_SESSION['club_resend_ticket']);
        $type=$ticket['type'];$intake=$ticket['intake'];
    }else{throw new HttpFailure(422,'操作を選び直してください。');}

    $back=($type==='year'?'/manage/club-finance.php?intake=':'/manage/club-register.php?id=').$intake.'#mail-history';
    if($action==='confirm'){
        if(($_POST['checked']??null)!=='1'){throw new HttpFailure(422,'宛先と前回の送信結果を確認してください。');}
        $ok=$service->confirm($actor,$ticket,jmrc_club_mailer());
        $_SESSION['club_resend_result']=['target'=>[$actor,$type,$intake],'ok'=>$ok];
        header('Location: '.$back,true,303);exit;
    }

    $mail=$service->preview($actor,$type,$intake,$latest);
    $token=bin2hex(random_bytes(32));
    $_SESSION['club_resend_ticket']=compact('actor','type','intake','latest','token')+
        ['expires'=>time()+600,'digest'=>hash('sha256',serialize($mail))];
}catch(HttpFailure $ex){
    http_response_code($ex->status);
    $error=$ex->getMessage();
}
jmrc_office_header('メールの再送確認','クラブ登録');
?>
<section class="office-panel">
<?php if(isset($error)):?>
<p role="alert"><?=$e($error)?></p>
<?php else:?>
<h2>申請番号 <?=$intake?> のメールを再送しますか？</h2>
<p>まだ送信していません。申請者の現在の登録アドレスだけに送ります。事務局への控えは送りません。</p>
<p><?=$e($mail['summary'])?></p>
<?php if($mail['last']!==''):?><p>直近の再送　<?=$e($mail['last'])?></p><?php endif;?>
<dl style="overflow-wrap:anywhere"><dt>宛先</dt><dd><?=$e($mail['to'])?></dd>
<dt>件名</dt><dd><?=$e($mail['subject'])?></dd>
<dt>本文</dt><dd><?=nl2br($e($mail['body']))?></dd></dl>
<form method="post" action="/manage/club-mail-resend.php">
    <input type="hidden" name="_csrf" value="<?=$e($auth->csrfToken())?>">
    <input type="hidden" name="ticket" value="<?=$token?>">
    <label><input type="checkbox" name="checked" value="1" required> 宛先と内容、前回の送信結果を確認しました</label>
    <p>確認画面の有効時間は10分です。再送ボタンは一度だけ押してください。</p>
    <button class="office-button" name="action" value="confirm">申請者に再送する</button>
</form>
<?php endif;?>
<p><a class="office-button secondary" href="<?=$e($back)?>">送信せずに戻る</a></p>
</section>
<?php jmrc_office_footer(); ?>
