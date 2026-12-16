<?php
// Path: public/manage/club-refund.php
// 機能: 事務局の返金先確認依頼と、対象クラブ代表者の口座入力。口座は操作した本人のPOST応答だけに表示する。
declare(strict_types=1);
require_once __DIR__.'/_bootstrap.php';
require_once dirname($authBootstrap).'/Club/ClubRefundAccount.php';

$auth=jmrc_auth();
$actor=$auth->requireIdentity()['id'];
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
$service=new \Jmrc\Club\ClubRefundAccount(jmrc_db(),jmrc_auth_config()['data_key']??null);
$view=null;
if($_SERVER['REQUEST_METHOD']==='POST'){
    $auth->verifyCsrf($_POST['_csrf']??null);
    $id=filter_var($_POST['refund']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if(!$id || !is_string($_POST['action']??null)){throw new \Jmrc\Auth\HttpFailure(422,'返金と操作を選んでください。');}
    $view=$service->act($actor,$id,$_POST['action'],$_POST);
    if(!$view){
        $_SESSION['refund_notice']=$_POST['action']==='request'?'代表者のマイページに確認依頼を表示しました。':'返金用口座を保存しました。次は事務局が確認します。';
        header('Location: /manage/club-refund.php',true,303);
        exit;
    }
}elseif($_SERVER['REQUEST_METHOD']!=='GET'){throw new \Jmrc\Auth\HttpFailure(405,'POST required');}
$listing=$service->listing($actor);
if(!$listing['office'] && !$listing['items']){throw new \Jmrc\Auth\HttpFailure(403,'現在、確認できる返金用口座はありません。');}
$notice=$_SESSION['refund_notice']??null;
unset($_SESSION['refund_notice']);
$e=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');
$csrf=$auth->csrfToken();
?>
<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>クラブの返金用口座</title><link rel="stylesheet" href="/manage/assets/dashboard.css"><link rel="stylesheet" href="/manage/assets/office.css">
<script src="/manage/assets/input-normalization.js" defer></script></head>
<body class="office-page"><main class="portal-container">
<a href="/manage/">マイページへ戻る</a><h1>クラブの返金用口座</h1>
<p>JMRC近畿からクラブへ返金するときに使います。ここで口座を確認しても、お金は振り込まれません。</p>
<?php if($notice):?><p role="status" class="office-success"><?=$e($notice)?></p><?php endif;?>
<?php if(!$listing['items']):?><p>現在、返金先を確認できるクラブはありません。</p><?php endif;?>
<?php foreach($listing['items'] as $row):
    $request=$row['request'];
    $show=$view && $view['row']['refund']===$row['refund'];
?>
<section class="office-panel"><h2><?=$e($row['name'])?>（<?=$e($row['year'])?>年度）</h2>
<p>返金番号 <?=$e($row['refund'])?></p>
<?php if(!$row['valid']):?><p>代表者を特定できないか、依頼時と担当が変わっています。代表者の登録を確認してください。</p>
<?php else:?>
<form class="office-form" method="post" autocomplete="off">
<input type="hidden" name="_csrf" value="<?=$e($csrf)?>"><input type="hidden" name="refund" value="<?=$e($row['refund'])?>">
<?php if(!$request):?>
<p>代表者のマイページに確認依頼を表示します。メールは送信しません。</p>
<button class="office-button" name="action" value="request">代表者に口座の確認を依頼する</button>
<?php else:?>
<p>依頼日時 <?= $e((new DateTimeImmutable($request['requested_at'],new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y年n月j日 H:i')) ?>（日本時間）</p>
<?php if($request['confirmed_at']):?><p>代表者が口座を確認しました。</p>
<?php if($show):?><div class="office-field office-wide"><p style="overflow-wrap:anywhere"><?=nl2br($e($view['account']))?></p><a href="/manage/club-refund.php">口座を閉じる</a></div>
<?php else:?><button class="office-button" name="action" value="view">確認済みの口座を見る</button><?php endif;?>
<?php elseif(!$row['owner']):?><p>代表者の確認を待っています。</p>
<?php elseif(!$show):?><button class="office-button" name="action" value="view">返金先を入力・確認する</button>
<?php else:?>
<div class="office-field office-wide"><label for="account">クラブ名義の返金先</label>
<p id="help">金融機関名、支店名、口座の種類、口座番号、名義を入力してください。登録済みの内容が表示された場合は、今も使えるか確認してください。</p>
<textarea id="account" name="account" rows="6" required maxlength="1000" aria-describedby="help"><?=$e($view['account'])?></textarea>
<label><input type="checkbox" name="checked" value="1" required>口座の内容を確認しました</label>
<p>保存後は事務局が確認します。訂正が必要なときは事務局にご連絡ください。</p></div>
<button class="office-button" name="action" value="confirm">この口座で確定する</button>
<?php endif;endif;?>
</form><?php endif;?></section>
<?php endforeach;?></main></body></html>
