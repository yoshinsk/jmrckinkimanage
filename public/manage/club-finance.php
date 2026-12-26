<?php
// Path: public/manage/club-finance.php
// 機能: クラブ申請から振込先・入金・訂正・年度承認を一画面で確認。受付保留と本人・職務権限をサーバーで検査する。
declare(strict_types=1);
require_once __DIR__.'/_bootstrap.php';
use Jmrc\Auth\HttpFailure;
use Jmrc\Club\ClubOperations;
$auth=jmrc_auth();$user=$auth->requireIdentity();$db=jmrc_db();$config=jmrc_auth_config();$service=new ClubOperations($db,$config);
$caps=$service->capabilities($user['id']);$json=($_GET['format']??'')==='json';$record=null;$error=null;$intake=0;
$number=static function(array $in,string $key,int $default=0):int{if(!isset($in[$key])){return $default;}$n=filter_var($in[$key],FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>1000000000]]);if($n===false){throw new HttpFailure(422,'対象・年度を確認してください');}return $n;};
$text=static function(array $in,string $key,string $default=''):string{$v=$in[$key]??$default;if(!is_string($v)){throw new HttpFailure(422,'入力の形式を確認してください');}return $v;};
$charge=$text($_SERVER['REQUEST_METHOD']==='POST'?$_POST:$_GET,'charge','annual');
$messages=['correct_dates'=>'日付を訂正しました。入金と訂正の明細で、変更前後の日付を確認できます。','split'=>'表示中の請求へ充当しました。入金IDは元の1件を維持しています。画面上部の残額と年度承認の状態を確認してください。','issue_joining'=>'追加の入会金請求を発行しました。元の請求・入金は保持しています。','issue'=>'クラブ会費の請求を確認しました。','confirm'=>'入金確認を記録しました。','reverse'=>'元の充当を取り消して資格を再判定しました。','reallocate'=>'同じ請求へ再充当しました。','approve'=>'年度登録を承認しました。'];
if($_SERVER['REQUEST_METHOD']==='POST'){
    $auth->verifyCsrf($_POST['_csrf']??null);$intake=$number($_POST,'intake');$action=$text($_POST,'action');
    try{
        $record=$service->execute($user['id'],$intake,$action,$_POST);
        if($json){header('Content-Type: application/json; charset=utf-8');echo json_encode($record,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);exit;}
        header('Location: /manage/club-finance.php?intake='.$intake.'&charge='.rawurlencode($record['charge']).'&done='.$action,true,303);exit;
    }catch(HttpFailure $ex){
        if(!in_array($ex->status,[409,422,503],true)){throw $ex;}http_response_code($ex->status);
        if($json){header('Content-Type: application/json; charset=utf-8');echo json_encode(['error'=>$ex->getMessage()],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);exit;}
        $error=$ex->getMessage();$record=$service->read($user['id'],$intake,$charge);
    }
}elseif($_SERVER['REQUEST_METHOD']!=='GET'){throw new HttpFailure(405,'POST required');}
else{$intake=$number($_GET,'intake');if($intake){$record=$service->read($user['id'],$intake,$charge);}}
$year=($_GET['year']??'')===''?0:$number($_GET,'year');$filter=$text($_GET,'state','all');$list=$service->listing($user['id'],$year,$filter);$enabled=\Jmrc\Club\ClubIntakePolicy::enabled($config);
$done=$text($_GET,'done');
if($json){header('Content-Type: application/json; charset=utf-8');echo json_encode(['record'=>$record,'registrations'=>$list,'capabilities'=>$caps,'enabled'=>$enabled],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);exit;}
$e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
$value=static fn(string $key,string $fallback='')=>is_string($_POST[$key]??null)?$_POST[$key]:$fallback;
$jst=static fn($at)=>$at?(new DateTimeImmutable($at,new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y/m/d H:i'):'未記録';
$hidden=static function(string $action)use($auth,$e,$intake,$value,$charge):void{echo '<input type="hidden" name="_csrf" value="'.$e($auth->csrfToken()).'"><input type="hidden" name="intake" value="'.$e($intake).'"><input type="hidden" name="action" value="'.$e($action).'"><input type="hidden" name="charge" value="'.$e($charge).'">';if(in_array($action,['confirm','reverse','reallocate','split'],true)){$key=($_POST['action']??'')===$action?$value('operation',bin2hex(random_bytes(24))):bin2hex(random_bytes(24));echo '<input type="hidden" name="operation" value="'.$e($key).'">';}};
$labels=['uninvoiced'=>'請求前','unpaid'=>'入金待ち・不足・再確認','approval'=>'入金済み・年度承認待ち','ready'=>'年度登録済み','inactive'=>'差し戻し・不承認'];
require_once __DIR__.'/_office-layout.php';header('Content-Type: text/html; charset=utf-8');jmrc_office_header('クラブ会費・承認','クラブ登録');
?>
<p class="office-intro">事務局が申請内容を照合した後の、請求・振込・入金確認・年度承認を確認できます。</p>
<?php if(!$enabled):?><p class="portal-notice" role="status">クラブ会費・年度承認は準備中です。受付と書込みは停止しています。画面と手順だけ確認できます。</p><?php endif;?>
<?php if($error):?><section class="office-panel" role="alert" tabindex="-1"><h2>入力・設定を確認してください</h2><p><?=$e($error)?></p><p>下の入力内容と現在の状況を確認してください。請求IDを手入力して別のクラブへ操作する方式ではありません。</p></section><?php endif;?>
<?php if(isset($messages[$done])):?><p class="office-success" role="status"><?=$e($messages[$done])?></p><?php endif;?>
<nav class="office-actions" aria-label="クラブ登録の確認先"><a class="office-button secondary" href="/manage/club-register.php<?=$caps['staff']?'?all=1':''?>">申請内容・照合・差し戻し</a><?php if($caps['accounts']):?><a class="office-button secondary" href="/manage/bank-settings.php">入金先口座の設定</a><?php endif;?></nav>
<section class="office-panel" aria-labelledby="duties"><h2 id="duties">担当と次の操作</h2><p>事務局員・運営委員は照合・差し戻し・請求発行・入金記録を行います。承認者（運営委員長・副委員長・事務局長）は満額入金を確認して年度登録を承認します。</p><p>ご自分に許可された操作だけが表示されます。必要な会費の入金がすべて確認できると、承認者に年度登録の承認を依頼するメールを送ります。送信結果は担当者用の「メールの送信履歴」で確認できます。申請者本人は自分の年度登録を承認できません。</p><?php if(!$caps['issue']&&$record&&$record['invoice']===null):?><p>請求はまだ発行されていません。事務局の発行をお待ちください。</p><?php endif;?></section>
<section class="office-panel" aria-labelledby="steps"><h2 id="steps">手続きの順番</h2><ol><li>本人がクラブ登録を申請します。</li><li>事務局がJAF番号・区分・既存クラブを照合します。</li><li>正式な振込先の設定後、事務局または運営委員が年会費と入会金の請求を発行します。</li><li>案内された口座へ振り込み、事務局または運営委員が銀行明細を確認して入金を記録します。</li><li>承認者が申請内容と満額入金を確認し、年度登録を承認します。</li></ol><p>年度開始前の「年度登録済み」と、年度内の「資格有効」は別に表示します。未入金・不足・未承認では有効になりません。</p></section>
<?php if($record):$r=$record['intake'];$invoice=$record['invoice'];$state=$record['eligibility'];$on=$enabled&&in_array($r['source_mode'],['shadow','portal'],true);?>
<?php if($caps['staff']){
    require_once __DIR__.'/_club-mail-history.php';
    jmrc_club_mail_history($db,(int)$user['id'],'year',(int)$r['club_year_id'],(int)$r['id']);
}?>
<section class="office-panel" aria-labelledby="target"><h2 id="target"><?=$e($r['year'].'年度 '.$r['name_short'])?></h2><p><?=$e($r['name_full'])?> ／ クラブコード <?=$e($r['display_code'])?> ／ 申請番号 <?=$e($r['id'])?></p><p><strong><?=$e($labels[$record['stage']])?></strong></p><dl class="office-definition office-amounts"><dt>年会費</dt><dd><?=number_format((int)$r['annual_yen'])?> 円</dd><dt>入会金</dt><dd><?=number_format((int)$r['joining_yen'])?> 円</dd><dt>元の年会費請求額</dt><dd><?=number_format((int)$r['annual_yen']+(int)$r['joining_yen'])?> 円</dd><dt>表示中の請求の充当額</dt><dd data-amount="paid"><?=number_format((int)($invoice['paid_yen']??0))?> 円</dd><dt>表示中の請求の残額</dt><dd data-amount="balance"><?=number_format((int)($invoice['balance_yen']??((int)$r['annual_yen']+(int)$r['joining_yen'])))?> 円</dd><dt>年度承認</dt><dd data-state="approved"><?=($state['refund_hold']??false)?'不足分の入金確認待ち':($state['approved']?'承認済み':'未承認')?></dd><dt>年度開始前の登録</dt><dd data-state="ready"><?=$state['ready']?'年度登録済み':'条件未完了'?></dd><dt>現在の資格</dt><dd data-state="active"><?=$state['active']?'有効':'現在は無効'?></dd></dl>
<?php if($state['refund_hold']??false):?><p class="portal-notice">返金後の年会費に不足があります。入金確認まで保留です。すでに承認した年度登録や個人会員の資格は取り消しません。下の「返金後の年会費不足分」で残額を確認してください。</p><?php endif;?>
<p>表示中：<?=str_starts_with($record['charge'],'refund-')?'返金後の年会費不足分':($record['charge']==='joining'?'追加の入会金':'元の年会費請求')?>。入金・訂正は表示中の請求だけに反映します。</p>
<?php foreach($record['invoices'] as $kind=>$bill):?><p><a class="office-button secondary" href="/manage/club-finance.php?intake=<?=$e($intake)?>&amp;charge=<?=$e($kind)?>"><?=str_starts_with($kind,'refund-')?'返金後の年会費不足分':($kind==='joining'?'追加の入会金':'元の年会費請求')?>：<?=$e($bill['invoice_no'])?>（残額 <?=number_format((int)$bill['balance_yen'])?>円）</a></p><?php endforeach;?>
<?php if($state['renewal_deadline']!==null):?><p>更新の入会金免除には、2027年3月31日23時59分までの全額入金確認が必要です。申請や振込だけでは完了しません。</p><?php endif;?>
<?php if($state['renewal_paid_by_deadline']===true):?><p class="portal-notice">期限内に満額の入金確認が済んでいるため、後日の訂正でも入会金免除は維持します。年会費に不足がある間は資格を有効にしません。</p><?php endif;?>
<?php if($state['joining_required_yen']>0):?><p class="portal-notice">期限超過の入会金 <?=number_format($state['joining_required_yen'])?>円が必要です。追加分も全額入金確認が終わるまで、年度登録は有効になりません。</p>
<?php if($state['joining_invoice_id']===null&&$caps['confirm']&&$invoice):?><form method="post" action="/manage/club-finance.php" aria-labelledby="joining-charge-heading"><h3 id="joining-charge-heading">追加の入会金請求を発行</h3><?php $hidden('issue_joining');?><p>元の請求・入金を残し、入会金だけを一度発行します。画面を開いただけでは発行しません。</p><button type="submit" class="office-button" <?=$on?'':'disabled'?>>入会金 <?=number_format($state['joining_required_yen'])?>円の追加請求を発行する</button></form><?php endif;?>
<?php endif;?>
<?php if(!$invoice&&$caps['issue']):?><p>正式な振込先が未設定・確認待ちの場合は発行できません。仮の口座や料金で請求しません。</p><form method="post" action="/manage/club-finance.php" aria-label="クラブ会費の請求"><?php $hidden('issue');?><button class="office-button" type="submit" <?=$on?'':'disabled'?>>請求と振込案内を発行する</button></form><?php elseif($invoice):?><p>請求番号 <?=$e($invoice['invoice_no'])?>。再発行操作で請求を重複作成しません。</p><?php endif;?></section>
<?php if($state['shortfall_suspended']&&!$state['refund_hold']&&$caps['confirm']&&($config['club_refund_amounts_enabled']??false)):
require_once dirname($authBootstrap).'/Club/ClubOfficeRecords.php';
$canRestore=(new \Jmrc\Club\ClubOfficeRecords($db,$config))->allowed($user['id']);
$prompt=in_array($done,['confirm','reallocate','split'],true); ?>
<?php if($prompt):?><dialog open aria-labelledby="restore-title" style="position:static;max-width:100%;box-sizing:border-box"><?php endif;?>
<div class="office-panel"><h2 id="restore-title">不足分の入金を確認しました。クラブ資格を戻しますか？</h2>
<?php if($canRestore):?><p>資格はまだ停止中です。事務局が年度と入金を確認してから戻してください。</p>
<a class="office-button" href="/manage/club-refund.php#restore-<?=$e($r['club_year_id'])?>">資格を戻す前に確認する</a>
<?php else:?><p>クラブ資格は停止中です。事務局に解除の確認を依頼してください。</p><?php endif;?></div>
<?php if($prompt):?><form method="dialog"><button class="office-button secondary">後で確認する</button></form></dialog><?php endif;?>
<?php endif;?>
<?php if($state['shortfall_suspended']):?><p class="portal-notice">不足分の支払期限後に、事務局がこの年度のクラブ資格を停止しました。事務局にご連絡ください。</p><?php endif;?>
<?php if($invoice&&str_starts_with($charge,'refund-')&&$invoice['due_at']):?>
<p class="portal-notice">返金後の年会費不足分の支払期限は <strong><?=$e(substr($jst($invoice['due_at']),0,10))?></strong>（日本時間）です。</p>
<?php endif;?>
<?php if($invoice):?><section class="office-panel" aria-labelledby="guide"><h2 id="guide">請求発行時の振込先</h2><?php if($record['guide']['ready']):?><p class="office-readonly" data-guide="details"><?=nl2br($e($record['guide']['details']))?></p><p>振込人名義の末尾に、申請者のID <strong><?=$e($r['applicant_user_id'])?></strong> を付けてください。</p><p>振込先と決済URLは請求時の記録です。既に支払い済みの場合は、入金状況を確認してから対応してください。</p><?php else:?><p class="portal-notice"><?=$e($record['guide']['notice'])?></p><?php endif;?></section>
<?php if($on&&$invoice['payment_url_snapshot']!==null&&$invoice['balance_yen']>0):?><section class="office-panel"><h2>クラブ会費のカード払い</h2><p>請求発行時に登録されていたペイメントコアへ進みます。銀行振込と両方を行わないでください。リンクを開いただけでは入金済みにはなりません。</p><a class="office-button" rel="noreferrer" href="<?=$e($invoice['payment_url_snapshot'])?>">ペイメントコアで支払う</a></section><?php endif;?>
<?php if($caps['confirm']):?><section class="office-panel" aria-labelledby="confirm"><h2 id="confirm">銀行明細を確認して入金を記録</h2><p>銀行明細の実際の入金日・金額・取引番号を入力します。通帳で入金を確認した日も選んでください。システムに記録した日時は自動で残ります。重複する取引番号は登録できません。不足額は残額として残し、過入金は未充当として保持します。</p><form method="post" action="/manage/club-finance.php" class="office-form" aria-label="クラブ入金確認"><?php $hidden('confirm');?><div class="office-field"><label for="received-on">実際の入金日</label><input id="received-on" name="received_on" type="date" required value="<?=$e($value('received_on'))?>"></div><label class="office-field">通帳を確認した日<input type="date" name="passbook_on" value="<?=$e($value('passbook_on'))?>"></label><div class="office-field"><label for="confirm-amount">入金額（円）</label><input id="confirm-amount" name="amount" inputmode="numeric" pattern="[0-9]+" required maxlength="10" value="<?=$e($value('amount'))?>"></div><div class="office-field office-wide"><label for="reference">銀行の取引番号</label><input id="reference" name="reference" maxlength="100" required value="<?=$e($value('reference'))?>"><p class="office-help">銀行明細の取引を識別する番号です。振込人名義の末尾IDとは異なります。</p></div><div class="office-submit"><button class="office-button" type="submit" <?=$on&&$record['guide']['ready']&&(int)$invoice['balance_yen']>0?'':'disabled'?>>銀行明細と照合して記録する</button></div></form></section><?php endif;?>
<?php if($charge==='annual'&&$caps['confirm']&&(int)$r['joining_yen']>0&&(int)$r['annual_yen']>0&&$record['payments']
    &&(new \Jmrc\Club\ClubOfficeRecords($db,$config))->allowed((int)$user['id'])):?>
<section class="office-panel"><h2>年会費と入会金の内訳</h2>
<p><a href="/manage/club-fee-parts.php?intake=<?=$e($intake)?>">入金ごとに内訳を確認する</a></p>
<p>年会費と入会金にいくらずつ充てるかを入力し、それぞれの残額を確認できます。</p></section>
<?php endif;?>
<section class="office-panel" aria-labelledby="payments"><h2 id="payments">入金と訂正の明細</h2><?php if(!$record['payments']):?><p>入金記録はまだありません。</p><?php endif;?><ul class="office-records"><?php foreach($record['payments'] as $p):?><li><h3>入金ID <?=$e($p['id'])?></h3><dl class="office-definition"><dt>実際の入金日（日本時間）</dt><dd><?=$e(substr($jst($p['received_at']),0,10))?></dd><dt>通帳を確認した日</dt><dd><?=$e($p['passbook_on']??'未記録')?></dd><dt>システムに記録した日時（日本時間）</dt><dd><?=$e($jst($p['confirmed_at']))?></dd><dt>取引番号</dt><dd><?=$e($p['source_key'])?></dd><dt>金額</dt><dd><?=number_format((int)$p['amount_yen'])?> 円</dd><dt>未充当額</dt><dd><?=number_format((int)$p['unallocated_yen'])?> 円</dd></dl><?php if($p['source_type']==='manual'&&$caps['correct']&&(new \Jmrc\Club\ClubOfficeRecords($db,$config))->allowed($user['id'])):
$history=$db->prepare('SELECT date_history FROM portal_payments WHERE id=? AND received_at=? AND passbook_on<=>?');
$history->execute([$p['id'],$p['received_at'],$p['passbook_on']]);
$log=$history->fetchColumn();
if($log===false):?><p>日付が変わりました。画面を開き直してください。</p><?php else:
$changes=json_decode($log??'[]',true,512,JSON_THROW_ON_ERROR);?>
<details><summary>入金日・通帳確認日の訂正と履歴（<?=count($changes)?>件）</summary>
<?php foreach($changes as $change):?><p><?=$e($jst($change['at']))?>　担当者ID <?=$e($change['actor'])?><br>
入金日 <?=$e($change['from'][0])?> → <?=$e($change['to'][0])?><br>
通帳確認日 <?=$e($change['from'][1]??'未記録')?> → <?=$e($change['to'][1])?></p><?php endforeach;?>
<form method="post" class="office-form"><?php $hidden('correct_dates');?>
<input type="hidden" name="payment" value="<?=$e($p['id'])?>"><input type="hidden" name="revision" value="<?=count($changes)?>">
<label class="office-field">正しい入金日<input type="date" required name="received_on" value="<?=$e(str_replace('/','-',substr($jst($p['received_at']),0,10)))?>"></label>
<label class="office-field">通帳を確認した日<input type="date" required name="passbook_on" value="<?=$e($p['passbook_on'])?>"></label>
<button class="office-button" type="submit">日付を訂正して履歴に残す</button></form></details>
<?php endif;endif;?></li><?php endforeach;foreach($record['allocations'] as $a):?><li><h3>充当ID <?=$e($a['id'])?></h3><p><?=number_format((int)$a['amount_yen'])?> 円 ／ 入金ID <?=$e($a['payment_id'])?> ／ <?=$e($jst($a['created_at']))?></p><?php if($a['reverses_id']!==null):?><p>訂正対象 <?=$e($a['reverses_id'])?> ／ 理由 <?=$e($a['reason'])?></p><?php endif;?></li><?php endforeach;?></ul></section>
<?php if($caps['correct']):?><section class="office-panel" aria-labelledby="correction"><h2 id="correction">入金の充当を訂正</h2><p>元の明細と訂正理由を残して充当を取り消します。実際の返金や別の請求・口座への振替は行いません。訂正するとクラブと個人の資格も再判定します。</p><form method="post" action="/manage/club-finance.php" class="office-form" aria-label="クラブ充当の訂正"><?php $hidden('reverse');?><div class="office-field"><label for="allocation">取り消す元の充当</label><select id="allocation" name="allocation" required><option value="">明細を選択</option><?php foreach($record['allocations'] as $a):if((int)$a['amount_yen']<=0||in_array($a['id'],array_column($record['allocations'],'reverses_id'))){continue;}?><option value="<?=$e($a['id'])?>">充当<?=$e($a['id'])?>：<?=number_format((int)$a['amount_yen'])?>円</option><?php endforeach;?></select></div><div class="office-field office-wide"><label for="reason">訂正理由</label><textarea id="reason" name="reason" maxlength="500" required><?=$e($value('reason'))?></textarea></div><div class="office-submit"><button class="office-button secondary" type="submit" <?=$on?'':'disabled'?>>元の充当を取り消す</button></div></form>
<h3>同じ請求への再充当</h3><form method="post" action="/manage/club-finance.php" class="office-form" aria-label="クラブ会費の再充当"><?php $hidden('reallocate');?><div class="office-field"><label for="payment">元の入金</label><select id="payment" name="payment" required><option value="">未充当額がある入金を選択</option><?php foreach($record['payments'] as $p):if($p['unallocated_yen']<=0){continue;}?><option value="<?=$e($p['id'])?>">入金<?=$e($p['id'])?>：未充当<?=number_format($p['unallocated_yen'])?>円</option><?php endforeach;?></select></div><div class="office-field"><label for="reallocate-amount">再充当額（円）</label><input id="reallocate-amount" name="amount" inputmode="numeric" pattern="[0-9]+" maxlength="10" required></div><div class="office-submit"><button class="office-button secondary" type="submit" <?=$on?'':'disabled'?>>同じ請求へ再充当する</button></div></form></section><?php endif;?>
<?php if($caps['correct']&&count($record['invoices'])===2):?>
<section class="office-panel" aria-labelledby="split-heading"><h2 id="split-heading">まとめ振込を2つの請求へ分ける</h2>
<p>例：年会費20,000円と追加入会金10,000円を一度に振り込んだ場合、まず元の年会費で入金額30,000円を1件だけ記録します。次に「追加の入会金」を開き、残っている10,000円をこのフォームで充当します。</p>
<p>振り分け先は表示中の請求です。同じクラブ・年度・口座の2請求だけが対象です。同じ入金IDは1件の振込を表し、新しい銀行取引や返金は作りません。</p>
<?php if(!$record['split_payments']):?><p>この2請求に分けられる未充当入金はありません。二重に入金登録せず、入金先・未充当額を確認してください。</p><?php endif;?>
<form method="post" action="/manage/club-finance.php" class="office-form" aria-label="まとめ振込の手動充当"><?php $hidden('split');?>
<div class="office-field"><label for="split-payment">元の入金ID・取引番号</label><select id="split-payment" name="payment" required><option value="">未充当額がある入金を選択</option><?php foreach($record['split_payments'] as $p):?><option value="<?=$e($p['id'])?>">入金<?=$e($p['id'])?> ／ <?=$e($p['source_key'])?> ／ 未充当 <?=number_format((int)$p['unallocated_yen'])?>円</option><?php endforeach;?></select></div>
<div class="office-field"><label for="split-amount">表示中の請求へ充当する金額（円）</label><input id="split-amount" name="amount" inputmode="numeric" pattern="[0-9]+" maxlength="10" required></div>
<div class="office-field office-wide"><label><input type="checkbox" name="split_checked" value="1" required>同じクラブ・年度・口座の2請求で、表示中の請求への充当額を確認しました</label></div>
<div class="office-submit"><button class="office-button secondary" type="submit" <?=$on&&$record['split_payments']&&(int)$invoice['balance_yen']>0?'':'disabled'?>>新しい入金を作らず、表示中の請求へ充当する</button></div></form>
</section><?php endif;?>
<?php if($caps['approve']):?><section class="office-panel" aria-labelledby="approve"><h2 id="approve">年度登録の承認</h2><p>申請内容の照合と満額入金を確認してください。年度開始前は登録済みとし、個人会員の資格・正本は切り替えません。</p><form method="post" action="/manage/club-finance.php" aria-label="クラブ年度承認"><?php $hidden('approve');?><p><label><input type="checkbox" name="checked" value="1" required>申請内容と銀行明細による満額入金を確認しました</label></p><button class="office-button" type="submit" <?=$on&&$state['paid']&&in_array($r['status'],['pending','approved'],true)?'':'disabled'?>>年度登録を承認する</button></form></section><?php endif;?>
<?php endif;?>
<section class="office-panel" aria-labelledby="history"><h2 id="history">操作履歴</h2><ul class="office-list"><?php foreach($record['history'] as $h):?><li><?=$e($jst($h['occurred_at']))?> ／ <?=$e(['CLUB_PAYMENT_SPLIT'=>'まとめ振込の手動充当','CLUB_JOINING_INVOICED'=>'追加入会金の請求発行','CLUB_INVOICED'=>'請求発行','CLUB_PAYMENT_CONFIRMED'=>'入金確認','CLUB_PAYMENT_REVERSED'=>'充当訂正','CLUB_PAYMENT_REALLOCATED'=>'再充当','CLUB_APPROVED'=>'年度承認','CLUB_CONTACT_UPDATED'=>'連絡先訂正'][$h['action']]??$h['action'])?> ／ 担当者ID <?=$e($h['actor_user_id'])?></li><?php endforeach;?></ul><p>履歴は直近30件です。操作ログの保存期間は既定の3か月です。</p></section>
<?php endif;?>
<section class="office-panel" aria-labelledby="list"><h2 id="list"><?=$caps['staff']?'事務局・運営委員・承認者のクラブ一覧':'自分が申請したクラブ'?></h2><form method="get" action="/manage/club-finance.php" class="office-form" aria-label="クラブ一覧の絞込み"><div class="office-field"><label for="year">年度</label><select id="year" name="year"><option value="">すべての年度</option><?php foreach($db->query('SELECT year FROM portal_years ORDER BY year DESC')->fetchAll(PDO::FETCH_COLUMN) as $y):?><option value="<?=$e($y)?>" <?=(int)$y===$year?'selected':''?>><?=$e($y)?>年度</option><?php endforeach;?></select></div><div class="office-field"><label for="state">状況</label><select id="state" name="state"><?php foreach(ClubOperations::FILTERS as $key=>$label):?><option value="<?=$e($key)?>" <?=$key===$filter?'selected':''?>><?=$e($label)?></option><?php endforeach;?></select></div><div class="office-submit"><button class="office-button secondary" type="submit">一覧を絞り込む</button></div></form><p>指定年度の直近100件から表示します。事務局の照合が完了した申請が対象です。</p><?php if(!$list):?><p>該当するクラブはありません。提出前・照合待ちの内容は「申請内容・照合・差し戻し」から確認してください。</p><?php endif;?><ul class="office-list"><?php foreach($list as $item):?><li><a href="/manage/club-finance.php?intake=<?=$e($item['intake']['id'])?>"><?=$e($item['intake']['year'].' '.$item['intake']['name_short'].' ／ '.$labels[$item['stage']])?></a></li><?php endforeach;?></ul></section>
<?php jmrc_office_footer(); ?>
