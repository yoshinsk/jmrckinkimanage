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
$service=new \Jmrc\Club\ClubRefundAccount(jmrc_db(),jmrc_auth_config()['data_key']??null,(jmrc_auth_config()['club_refund_amounts_enabled']??false)===true);
$view=null;
if($_SERVER['REQUEST_METHOD']==='POST'){
    $auth->verifyCsrf($_POST['_csrf']??null);
    if(in_array($_POST['action']??null,['propose','approve','return','correct'],true)){
        $service->amount($actor,$_POST['action'],$_POST);
        $_SESSION['refund_approved']=in_array($_POST['action'],['approve','return'],true);
        $_SESSION['refund_notice']=$_POST['action']==='approve'?'返金額を承認しました。振込はまだです。':'金額を登録しました。返金先を照合し、別の承認者に確認を依頼してください。';
        if($_POST['action']==='return'){$_SESSION['refund_notice']='事務局に戻しました。再申請されたら金額と根拠を確認してください。';}
        if($_POST['action']==='correct'){$_SESSION['refund_notice']='訂正して再申請しました。別の承認者に確認を依頼し、返金先の口座を再確認してください。';}
        header('Location: /manage/club-refund.php',true,303);
        exit;
    }
    $id=filter_var($_POST['refund']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if($id && ($_POST['action']??null)==='restore'){
        $service->restore($actor,$id,$_POST);
        $_SESSION['refund_notice']='クラブ資格の停止を解除しました。承認済みの所属も有効に戻りました。';
        header('Location: /manage/club-refund.php',true,303);
        exit;
    }
    if($id && ($_POST['action']??null)==='suspend'){
        $service->suspend($actor,$id,$_POST);
        $_SESSION['refund_notice']='事務局の確認により対象年度のクラブ資格を停止しました。年度承認と請求履歴は残ります。';
        header('Location: /manage/club-refund.php',true,303);
        exit;
    }
    if($id && ($_POST['action']??null)==='assess'){
        $service->assess($actor,$id,$_POST);
        $_SESSION['refund_notice']=(int)$_POST['shortage']>0?'不足分を請求しました。クラブの会費画面で「返金後の年会費不足分」を開き、振込を確認してください。':'年会費に不足がないことを記録しました。';
        header('Location: /manage/club-refund.php',true,303);
        exit;
    }
    if(!$id || !is_string($_POST['action']??null)){throw new \Jmrc\Auth\HttpFailure(422,'返金と操作を選んでください。');}
    $view=$service->act($actor,$id,$_POST['action'],$_POST);
    if(!$view){
        $_SESSION['refund_notice']=match($_POST['action']){
            'match'=>'返金先を指定しました。次にクラブ名と代表者を確認してください。',
            'verify'=>'この返金の代表者を登録しました。次に口座の確認を依頼してください。',
            'request','retry'=>'代表者のマイページに確認依頼を表示しました。代表者の確認をお待ちください。',
            'paid'=>'返金済みと記録し、口座の表示を終了しました。',
            'confirm'=>'返金用口座を保存しました。次は事務局が確認します。',
        };
        header('Location: /manage/club-refund.php',true,303);
        exit;
    }
}elseif($_SERVER['REQUEST_METHOD']!=='GET'){throw new \Jmrc\Auth\HttpFailure(405,'POST required');}
$listing=$service->listing($actor);
if(!$listing['office'] && !$listing['items'] && !$listing['pending'] && !($_SESSION['refund_approved']??false)){throw new \Jmrc\Auth\HttpFailure(403,'現在、確認できる返金用口座はありません。');}
$notice=$_SESSION['refund_notice']??null;
unset($_SESSION['refund_notice'],$_SESSION['refund_approved']);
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
<?php if($listing['office']):?>
<p>代表者の本人確認は今回の返金だけに有効です。会員名簿の閲覧権限は増えません。</p>
<?php if($listing['amounts']):?>
<section class="office-panel"><h2>返金額を登録する</h2>
<form method="post" class="office-form">
<input type="hidden" name="_csrf" value="<?=$e($csrf)?>">
<label class="office-field">返金する入金の番号<input required inputmode="numeric" name="payment"></label>
<label class="office-field">返金額（円）<input required inputmode="numeric" name="amount"></label>
<label><input required type="checkbox" name="checked" value="1">入金番号と金額を確認しました</label>
<button class="office-button" name="action" value="propose">返金額を登録する</button>
</form></section>
<?php else:?><p>返金額は事務局が入力し、別の承認者が承認します。ポータルでの金額の登録と承認は準備中です。</p><?php endif;?>
<?php endif;?>
<?php foreach($listing['returned'] as $back):?>
<section class="office-panel"><h2>返金額を訂正してください　<?=$e($back['name_full'])?></h2>
<p>返金番号 <?=$e($back['id'])?>　入金番号 <?=$e($back['payment_id'])?>　訂正前 <?=number_format((int)$back['amount_yen'])?>円</p>
<p>差し戻しの理由　<?=$e($back['reason'])?></p>
<form method="post" class="office-form">
<input type="hidden" name="_csrf" value="<?=$e($csrf)?>">
<input type="hidden" name="refund" value="<?=$e($back['id'])?>">
<input type="hidden" name="payment" value="<?=$e($back['payment_id'])?>">
<input type="hidden" name="version" value="<?=$e($back['row_version'])?>">
<label class="office-field">正しい返金額（円）<input name="amount" required inputmode="numeric"></label>
<label class="office-field">金額の根拠（口座番号は書かないでください）<textarea name="basis" maxlength="500" required></textarea></label>
<label><input type="checkbox" required name="checked" value="1">元の入金と正しい金額を確認しました</label>
<button class="office-button" name="action" value="correct">訂正して再申請する</button>
</form></section>
<?php endforeach;?>
<?php foreach($listing['restorable'] as $paid):?>
<section class="office-panel" id="restore-<?=$e($paid['club_year_id'])?>">
<h2>クラブ資格を戻しますか？</h2>
<p><?=$e($paid['year'].'年度 '.$paid['name_full'].' ／ 請求番号 '.$paid['invoice_no'])?></p>
<p>不足分の入金を確認しました。停止を解除すると、承認済みの所属も有効に戻ります。後で確認する場合は、このまま画面を閉じてください。</p>
<form method="post" class="office-form">
<input type="hidden" name="_csrf" value="<?=$e($csrf)?>"><input type="hidden" name="refund" value="<?=$e($paid['refund_id'])?>">
<input type="hidden" name="version" value="<?=$e($paid['row_version'])?>">
<label><input type="checkbox" required name="checked" value="1">年度、クラブ名、入金を確認しました</label>
<button class="office-button" name="action" value="restore">この年度のクラブ資格を戻す</button></form></section>
<?php endforeach;?>
<?php foreach($listing['overdue'] as $late):?>
<section class="office-panel"><h2>期限後の入金確認　<?=$e($late['name_full'])?>（<?=$e($late['year'])?>年度）</h2>
<p>請求番号 <?=$e($late['invoice_no'])?>　支払期限 <?=$e((new DateTimeImmutable($late['due_at'],new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y/m/d'))?>　未入金 <?=number_format((int)$late['remaining'])?>円</p>
<p>期限だけでは停止しません。入金があれば会費画面で記録してください。停止すると、承認済みの所属も停止します。個人会員の資格は変わりません。入金後も自動で復帰しません。</p>
<form method="post" class="office-form">
<input type="hidden" name="_csrf" value="<?=$e($csrf)?>"><input type="hidden" name="refund" value="<?=$e($late['refund_id'])?>">
<input type="hidden" name="remaining" value="<?=$e($late['remaining'])?>">
<label><input type="checkbox" required name="checked" value="1">銀行明細を確認し、上記のクラブの資格を停止すると決めました</label>
<button class="office-button" name="action" value="suspend">この年度の資格を停止する</button></form></section>
<?php endforeach;?>
<?php foreach($listing['reviews'] as $review):?>
<section class="office-panel"><h2>返金後の年会費を確認　<?=$e($review['name_full'])?>（<?=$e($review['year'])?>年度）</h2>
<p>返金番号 <?=$e($review['id'])?>　入金番号 <?=$e($review['payment_id'])?>　返金済み <?=number_format((int)$review['amount_yen'])?>円</p>
<p>年会費に不足があれば、その金額だけを請求します。不足がなければ0を入力してください。年度承認と所属は取り消しません。</p>
<form method="post" class="office-form">
<input type="hidden" name="_csrf" value="<?=$e($csrf)?>">
<input type="hidden" name="refund" value="<?=$e($review['id'])?>">
<label class="office-field">支払期限（不足があるときだけ必須）<input type="date" name="due_on"></label>
<p>この請求の期限を選んでください。クラブの会費画面と請求書発行メールに表示します。期限を過ぎても自動では停止しません。</p>
<label class="office-field">年会費の不足額（円）<input name="shortage" required inputmode="numeric"></label>
<label><input type="checkbox" required name="checked" value="1">元の請求と入金、返金を照合し、不足額を確認しました</label>
<button class="office-button" name="action" value="assess">確認を記録し、不足があれば請求する</button>
</form></section>
<?php endforeach;?>
<?php foreach($listing['pending'] as $approval):?>
<section class="office-panel"><h2>返金額の承認　<?=$e($approval['name_full'])?>（<?=$e($approval['year'])?>年度）</h2>
<p>返金番号 <?=$e($approval['refund'])?>　入金番号 <?=$e($approval['payment_id'])?>　入金額 <?=number_format((int)$approval['received'])?>円</p>
<form method="post" class="office-form">
<input type="hidden" name="_csrf" value="<?=$e($csrf)?>">
<?php foreach(['refund'=>'refund','payment'=>'payment_id','amount'=>'amount_yen','version'=>'row_version'] as $field=>$key):?>
<input type="hidden" name="<?=$field?>" value="<?=$e($approval[$key])?>">
<?php endforeach;?>
<label><input required type="checkbox" name="checked" value="1">返金先と返金額 <?=number_format((int)$approval['amount_yen'])?>円を確認しました</label>
<button class="office-button" name="action" value="approve">返金額を承認する</button>
</form>
<?php foreach($approval['history'] as $past):?>
<p>前回の返金番号 <?=$e($past['refund_id'])?>　訂正前 <?=number_format((int)$past['amount_yen'])?>円</p>
<p>差し戻した理由　<?=$e($past['reason'])?></p><p>訂正の根拠　<?=$e($past['basis'])?></p>
<?php endforeach;?>
<details><summary>金額が違うときは事務局に差し戻す</summary>
<form method="post" class="office-form">
<input type="hidden" name="_csrf" value="<?=$e($csrf)?>">
<?php foreach(['refund'=>'refund','payment'=>'payment_id','amount'=>'amount_yen','version'=>'row_version'] as $field=>$key):?>
<input type="hidden" name="<?=$field?>" value="<?=$e($approval[$key])?>">
<?php endforeach;?>
<label class="office-field">差し戻す理由（口座番号は書かないでください）<textarea name="reason" maxlength="500" required></textarea></label>
<label><input type="checkbox" required name="checked" value="1">返金額を承認せず、訂正を依頼します</label>
<button class="office-button secondary" name="action" value="return">理由を添えて事務局に戻す</button>
</form></details>
</section>
<?php endforeach;?>
<?php if(!$listing['items'] && !$listing['pending'] && !$listing['returned'] && !$listing['reviews']):?><p>現在、返金先を確認できるクラブはありません。</p><?php endif;?>
<?php foreach($listing['items'] as $row):
    $request=$row['request'];
    $show=$view && $view['row']['refund']===$row['refund'];
?>
<section class="office-panel">
<h2><?=$row['unmatched']?'返金先の照合が必要です':$e($row['name']).'（'.$e($row['year']).'年度）'?></h2>
<p>返金番号 <?=$e($row['refund'])?>　返金額 <?=number_format((int)$row['amount_yen'])?>円</p>
<?php if($listing['office']):?>
<p><?=$row['refund_status']==='approved'?'返金額は承認済みです。':'返金額は未承認です。まだ振り込まないでください。'?></p>
<p>返金対象の入金番号 <?=$e($row['payment_id'])?>　入金額 <?=number_format((int)$row['received'])?>円</p>
<?php endif;?>
<form class="office-form" method="post" autocomplete="off">
<input type="hidden" name="_csrf" value="<?=$e($csrf)?>"><input type="hidden" name="refund" value="<?=$e($row['refund'])?>">
<?php if($row['unmatched']):?>
<p>二重振込の場合は、銀行の明細とクラブの申請書、請求書、1回目の入金を照合します。振込人の名前だけでは決めず、記録が合わなければクラブに確認してください。</p>
<label class="office-field">申請番号<input name="application" inputmode="numeric" required></label>
<label class="office-field">請求番号<input name="invoice" maxlength="40" required></label>
<label class="office-field">1回目の入金番号<input name="original" inputmode="numeric" required></label>
<label class="office-field">照合した根拠（口座番号は書かないでください）<textarea name="basis" required maxlength="300" placeholder="例　12月16日と17日の明細を照合し、クラブにも二重振込を確認"></textarea></label>
<label><input type="checkbox" name="checked" value="1" required>振込明細と申請・請求・入金の記録が一致しました</label>
<button class="office-button" name="action" value="match">照合したクラブを返金先に指定する</button>
<?php elseif($row['can_verify']):?>
<p>申請書と本人のアカウントを照合します。代理で申請した人の連絡先は使わないでください。本人と確認できない場合は、ここで止めてください。</p>
<label class="office-field">申請書の代表者氏名<input name="rep_name" required maxlength="128"></label>
<label class="office-field">代表者本人の登録メールアドレス<input type="email" name="email" required maxlength="190"></label>
<label><input type="checkbox" name="checked" value="1" required>申請書に記載された代表者本人と確認しました</label>
<button class="office-button" name="action" value="verify">この返金の代表者として登録する</button>
<?php elseif(!$row['valid']):?><p>代表者が変わったか、確認できません。口座を依頼する前に代表者の登録をご確認ください。</p>
<?php elseif(!$request):?>
<p>代表者のマイページに確認依頼を表示します。メールは送信しません。</p>
<button class="office-button" name="action" value="request">代表者に口座の確認を依頼する</button>
<?php else:?>
<p>依頼日時 <?= $e((new DateTimeImmutable($request['requested_at'],new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y年n月j日 H:i')) ?>（日本時間）</p>
<?php if($request['confirmed_at']):?><p>代表者が口座を確認しました。</p>
<?php if($show):?><div class="office-field office-wide"><p style="overflow-wrap:anywhere"><?=nl2br($e($view['account']))?></p><a href="/manage/club-refund.php">口座を閉じる</a></div>
<?php if($listing['office'] && $row['refund_status']==='approved'):?>
<input type="hidden" name="version" value="<?=$e($request['confirmed_at'])?>">
<p>銀行での振込結果を確認してから選んでください。振込が完了すると、事務局と代表者の両方に口座が表示されなくなります。</p>
<label><input type="checkbox" name="checked" value="1" required>銀行で今回の振込結果を確認しました</label>
<button class="office-button" name="action" value="retry">振込失敗。代表者に口座の再確認を依頼する</button>
<button class="office-button" name="action" value="paid">振込完了。返金済みと記録する</button>
<?php elseif($listing['office']):?><p>返金の承認を待っています。承認後に振込結果を記録できます。</p><?php endif;?>
<?php else:?><button class="office-button" name="action" value="view">確認済みの口座を見る</button><?php endif;?>
<?php elseif(!$row['owner']):?><p>代表者の確認を待っています。</p>
<?php elseif(!$show):?><button class="office-button" name="action" value="view">返金先を入力・確認する</button>
<?php else:?>
<div class="office-field office-wide"><label for="account">クラブ名義の返金先</label>
<p id="help">金融機関名、支店名、口座の種類、口座番号、名義を入力してください。登録済みの内容が表示された場合は、今も使えるか確認してください。</p>
<input type="hidden" name="version" value="<?=$e($request['requested_at'])?>">
<textarea id="account" name="account" rows="6" required maxlength="1000" aria-describedby="help"><?=$e($view['account'])?></textarea>
<label><input type="checkbox" name="checked" value="1" required>口座の内容を確認しました</label>
<p>保存後は事務局が確認します。訂正が必要なときは事務局にご連絡ください。</p></div>
<button class="office-button" name="action" value="confirm">この口座で確定する</button>
<?php endif;endif;?>
</form></section>
<?php endforeach;?></main></body></html>
