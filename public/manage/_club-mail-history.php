<?php
// Path: public/manage/_club-mail-history.php
// 機能: 事務局向けに元の送信結果と再送履歴を並べ、対象ごとに確認画面を開く。
declare(strict_types=1);
if(!isset($authBootstrap)){http_response_code(404);exit;}

/** 閲覧権限は呼び出し側で検査し、再送ボタンは照合担当だけに表示する。 */
function jmrc_club_mail_history(PDO $db,int $actor,string $type,int $id,int $intake,bool $readOnly=false):void
{
    $history=\Jmrc\Mail\ClubActivityMail::history($db,$type,$id,true);
    if(!$history){return;}
    $can=!$readOnly&&(new \Jmrc\Club\ClubDuties($db))->allowed($actor,'review');
    $e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
    $result=$_SESSION['club_resend_result']??null;
    ?>
    <section class="office-panel" id="mail-history" aria-labelledby="mail-title">
    <h2 id="mail-title">メールの送信履歴</h2>
    <?php if(($result['target']??null)===[$actor,$type,$intake]):
        unset($_SESSION['club_resend_result']);?>
    <?php if($result['ok']):?><p class="office-success" role="status">申請者宛ての再送をメールサーバーが受け付けました。事務局への控えは送っていません。</p>
    <?php else:?><p class="portal-notice" role="alert">再送を確認できませんでした。続けて送らず、配送記録を確認してください。</p><?php endif;?>
    <?php endif;?>
    <p>送信受付はメールサーバーが受け付けた状態です。相手の受信や開封は確認できません。</p>
    <?php if($can):?><p>届いていないと連絡があったときは、該当するメールの「再送内容を確認」を押してください。次の画面で宛先と内容を確認できます。</p><?php endif;?>
    <ul class="office-list">
    <?php foreach($history as $mail):?>
    <li><div><strong><?=$e($mail['summary'])?></strong>
    <?php foreach($mail['attempts']??[] as $line):?><p><?=$e($line)?></p><?php endforeach;?>
    <?php if($can&&$mail['available']):?>
    <form method="post" action="/manage/club-mail-resend.php">
        <input type="hidden" name="_csrf" value="<?=$e(jmrc_auth()->csrfToken())?>">
        <input type="hidden" name="type" value="<?=$e($type)?>">
        <input type="hidden" name="intake" value="<?=$intake?>">
        <input type="hidden" name="latest" value="<?=$mail['latest']?>">
        <button class="office-button secondary" name="action" value="preview" aria-label="<?=$e($mail['summary'])?>の再送内容を確認">再送内容を確認</button>
    </form>
    <?php endif;?></div></li>
    <?php endforeach;?></ul></section>
    <?php
}
