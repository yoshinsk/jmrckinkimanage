<?php
// Path: public/manage/club-register.php
// 機能: 事前確認なしのクラブ申請、更新候補、暗号化した正式入力、申請後の事務局照合と料金確認をスマートフォンで提供する。
declare(strict_types=1);
require_once __DIR__.'/_bootstrap.php';
require_once dirname($authBootstrap).'/Mail/ClubReturnNotice.php';
use Jmrc\Auth\HttpFailure;
use Jmrc\Club\ClubIntakeService;
use Jmrc\Club\ClubIntakePolicy;
use Jmrc\Club\ClubRegistrationData;
use Jmrc\Club\ClubFeePolicy;
use Jmrc\Club\ClubRoster;

// テスト24。2027年度の更新では、申請者向けの検索結果と事務局が使う前年度名簿を分ける。
$useRoster=static fn(array $r):bool=>(int)$r['year']===2027 && $r['registration_kind']==='renewal';
$auth=jmrc_auth();$user=$auth->requireIdentity();$db=jmrc_db();$config=jmrc_auth_config();$service=new ClubIntakeService($db,$config);
require_once dirname($authBootstrap).'/Club/ClubOfficeRecords.php';
$records=new \Jmrc\Club\ClubOfficeRecords($db,$config);
$office=$service->isOffice($user['id']);$staff=(new \Jmrc\Club\ClubDuties($db))->allowed($user['id'],'read');$json=($_GET['format']??'')==='json';$quote=null;$record=null;$values=[];$reuse=null;
$closure=new \Jmrc\Club\ClubReviewClosure($db,$config);
if($_SERVER['REQUEST_METHOD']==='GET'&&!isset($_GET['id'])&&($_GET['reuse']??'')==='entry'){$reuse=(new \Jmrc\Profile\EntryProfile($db))->club($user['id']);if($reuse){$values=$reuse['values'];}}
if(($_GET['all']??'')==='1'&&!$staff){throw new HttpFailure(403,'事務局の一覧権限が必要です');}
$number=static function(array $in,string $key,bool $zero=false):int{$n=filter_var($in[$key]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>$zero?0:1]]);if($n===false){throw new HttpFailure(422,'対象・年度を確認してください');}return $n;};
$text=static function(array $in,string $key,string $default=''):string{$v=$in[$key]??$default;if(!is_string($v)){throw new HttpFailure(422,'入力形式を確認してください');}return $v;};
if($_SERVER['REQUEST_METHOD']==='POST'){
    $auth->verifyCsrf($_POST['_csrf']??null);$action=$text($_POST,'action');$out=null;
    // 確認した本人・2件の番号・版に限定する。古い確認画面や同じボタンの再送は受け付けない。
    if($action==='cancel_duplicate'){
        if(!$records->allowed($user['id'])){throw new HttpFailure(403,'事務局の権限が必要です。');}
        $ticket=$_SESSION['club_cancel']??null;
        if(!$ticket||$ticket['actor']!==$user['id']||$ticket['expires']<=time()
            ||!hash_equals($ticket['token'],$text($_POST,'cancel_token'))
            ||$ticket['pair']['id']!==$number($_POST,'id')||$ticket['pair']['version']!==$number($_POST,'row_version')
            ||$ticket['pair']['keep_id']!==$number($_POST,'keep_id')){
            throw new HttpFailure(409,'取り消す申請と残す申請を一覧から確認し直してください。');
        }
        if(($_POST['confirmed']??null)!=='1'){throw new HttpFailure(422,'両方の申請番号を確認してチェックを入れてください。');}
        unset($_SESSION['club_cancel']);
        $result=$service->cancelDuplicate($user['id'],$ticket['pair']);
        header('Location: /manage/club-register.php?id='.$result['id'].'&all=1',true,303);
        exit;
    }
    if(in_array($action,['jaf_dates','office_note'],true)){
        $id=$number($_POST,'id');
        $records->save($user['id'],$id,$action,$_POST);
        $_SESSION['office_saved']=[$user['id'],$id,$action];
        header('Location: /manage/club-register.php?id='.$id.'#office-records',true,303);
        exit;
    }
    if($action==='quote'){$values=$_POST;$quote=ClubRegistrationData::quote($db,$number($_POST,'year'),$text($_POST,'jaf_kind'),$text($_POST,'membership_kind'),$text($_POST,'registration_kind'));}
    elseif($action==='submit'){
        // 初回提出でのみ本人の確認を求める。関連団体・企業にはクラブの登録完了を求めない。
        if($text($_POST,'jaf_kind')!=='business' && ($_POST['jaf_confirmed']??null)!=='1'){
            throw new HttpFailure(422,'JAFでクラブの登録または更新を済ませ、確認欄にチェックを入れてください。');
        }
        $out=$service->submit($user['id'],$number($_POST,'year'),$_POST,$text($_POST,'request_key'));
    }
    elseif($action==='update'){
        // 通常の訂正と、差し戻しに対する再申請を区別する。保存時にも同じ版であることを検査する。
        $id=$number($_POST,'id');$version=$number($_POST,'row_version');
        $previous=$service->read($user['id'],$id);
        $resubmitted=$previous['review_state']==='returned'&&(int)$previous['row_version']===$version;
        $out=$service->update($user['id'],$id,$version,$_POST);
    }
    elseif($action==='return'){
        $out=$service->returnForCorrection($user['id'],$number($_POST,'id'),$number($_POST,'row_version'),$text($_POST,'reason'));
        // コミット済みの新しい差し戻しだけを対象とし、再読込・二重送信では配送しない。
        if(($config['club_return_mail_enabled']??false)===true){
            $out['mail_status']=(new \Jmrc\Mail\ClubReturnNotice($db))->notify($user['id'],$out,jmrc_club_mailer());
        }
    }
    elseif(in_array($action,['close_review','reopen_review'],true)){
        if(($_POST['confirmed']??'')!=='1'){throw new HttpFailure(422,'年度全体の訂正再申請を終了する確認が必要です');}
        $out=$action==='close_review'?$closure->close($user['id'],$number($_POST,'year'),$text($_POST,'reason')):$closure->reopen($user['id'],$number($_POST,'year'),$text($_POST,'reason'));
        if($json){header('Content-Type: application/json; charset=utf-8');echo json_encode($out,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);exit;}
        header('Location: /manage/club-register.php?all=1',true,303);exit;
    }
    elseif($action==='link'){
        $target=$text($_POST,'target_ref');$club=0;$legacy=0;$roster='';
        if($target!==''){if(!preg_match('/^(portal|legacy|roster2026):([1-9][0-9]{0,18})$/D',$target,$m)){throw new HttpFailure(422,'照合するクラブを選択してください');}if($m[1]==='portal'){$club=(int)$m[2];}elseif($m[1]==='legacy'){$legacy=(int)$m[2];}else{$roster=$m[2];}}
        $id=$number($_POST,'id');
        // 古い画面や直接送信で他地区の台帳IDに接続しない。版・権限・番号の再検査は従来どおりlinkで行う。
        if($office && $useRoster($service->read($user['id'],$id)) && !ClubRoster::find($roster)){
            throw new HttpFailure(409,'2026年度の近畿の名簿からクラブを選んでください。見つからない場合は前年度の登録資料を確認してください。');
        }
        $out=$service->link($user['id'],$id,$number($_POST,'row_version'),$club,$text($_POST,'fixed_code'),($_POST['checked']??'')==='1',$legacy,$roster);
    }elseif($action==='issue'){
        $r=$service->read($user['id'],$number($_POST,'id'));if(!$r['club_year_id']){throw new HttpFailure(409,'申請後のクラブ照合が必要です');}
        $out=(new \Jmrc\Billing\BillingService($db))->issueClub($user['id'],(int)$r['club_year_id']);
        if(!$json){header('Location: /manage/club-finance.php?intake='.$r['id'],true,303);exit;}
    }else{throw new HttpFailure(422,'操作を選択してください');}
    // 保存成功後だけ通知する。同一申請キーの再送と古い版の再提出では新たに送らない。
    if($out!==null&&($action==='submit'||($action==='update'&&$resubmitted))&&!($out['replayed']??false)){
        \Jmrc\Mail\ClubActivityMail::send($db,(int)$user['id'],$action==='submit'?'received':'corrected','intake',(int)$out['id'],(int)$out['row_version']);
    }
    if($out!==null){if($json){header('Content-Type: application/json; charset=utf-8');echo json_encode($out,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);exit;}
        // 成功した本人操作だけをセッションへ保存する。GETの文字列では完了表示を作らない。
        if(in_array($action,['submit','update','link','return'],true)){$_SESSION['club_intake_notice']=['id'=>(int)$out['id'],'action'=>$action,'version'=>(int)$out['row_version'],'actor'=>$user['id']];}
        header('Location: /manage/club-register.php?id='.$out['id'],true,303);exit;}
}elseif($_SERVER['REQUEST_METHOD']!=='GET'){throw new HttpFailure(405,'POST required');}
$query=$text($_GET,'q');$candidates=$service->candidates($user['id'],$query);
if(isset($_GET['id'])){$record=$service->read($user['id'],$number($_GET,'id'));if(!$values){$values=$record['data'];$values['year']=$record['year'];}}
$notice=null;
if(!$json&&$record&&isset($_SESSION['club_intake_notice'])&&(int)$_SESSION['club_intake_notice']['id']===(int)$record['id']){$saved=$_SESSION['club_intake_notice'];unset($_SESSION['club_intake_notice']);
    if(($saved['actor']??null)===$user['id']&&($saved['version']??null)===(int)$record['row_version']){$notice=$saved;}}
$years=$db->query('SELECT * FROM portal_years ORDER BY year DESC')->fetchAll();$year=(int)($values['year']??($years[0]['year']??2027));$selected=null;foreach($years as $y){if((int)$y['year']===$year){$selected=$y;}}
// 受付状況と開始予定は同じ時刻で判定し、締切後に過去の開始予定を表示しない。
$now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
$open=$selected&&ClubIntakePolicy::open($selected,$now,$config);
$renewalOpen=$selected&&ClubIntakePolicy::open($selected,$now,$config,'renewal');
$renewalStart=$selected?ClubIntakePolicy::startsAt($selected,'renewal',$config):null;
$reviewOpen=$selected&&$closure->canEdit($selected);$reviewState=$selected?$closure->state($year):['closed'=>false,'closed_at'=>null,'pending_count'=>0];
$listOffice=$staff&&($_GET['all']??'')==='1';
$listYear=isset($_GET['list_year'])?$number($_GET,'list_year',true):0;
$listState=$text($_GET,'list_state','all');$listBefore=isset($_GET['before'])?$number($_GET,'before',true):0;
$listing=$service->listing($user['id'],$listOffice,$listYear,$listState,$listBefore);
$listParams=['list_year'=>$listYear,'list_state'=>$listState]+($listOffice?['all'=>'1']:[]);
if($json){header('Content-Type: application/json; charset=utf-8');echo json_encode(['open'=>(bool)$open,'open_by_kind'=>['new'=>(bool)$open,'rejoin'=>(bool)$open,'renewal'=>(bool)$renewalOpen],'renewal_opens_at'=>$renewalStart?->setTimezone(new DateTimeZone('Asia/Tokyo'))->format(DATE_ATOM),'review_open'=>(bool)$reviewOpen,'review_closed'=>$reviewState['closed'],'office'=>$office,'record'=>$record,'applications'=>$listing,'candidates'=>$candidates,'quote'=>$quote],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);exit;}
$e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');$csrf=$e($auth->csrfToken());
$select=static function(string $key,array $options,string $current)use($e,$year):void{echo '<select id="club-'.$e($key).'" name="'.$e($key).'" required><option value="">選択してください</option>';foreach($options as $v=>$label){echo '<option value="'.$e($v).'"'.((string)$v===$current?' selected':'').($year===2027&&$key==='jaf_kind'&&$v==='special_org'?' disabled':'').'>'.$e($label).'</option>';}echo '</select>';};
$hidden=static function(string $action)use($csrf,$e,$record):void{echo '<input type="hidden" name="_csrf" value="'.$csrf.'"><input type="hidden" name="action" value="'.$e($action).'">';if($record){echo '<input type="hidden" name="id" value="'.$e($record['id']).'"><input type="hidden" name="row_version" value="'.$e($record['row_version']).'">';}};
$cancelled=($record['review_state']??null)==='cancelled';
$pair=$record&&$reviewOpen&&!$cancelled&&$records->allowed($user['id'])
    ?$service->duplicatePreview($user['id'],(int)$record['id']):null;
$confirm=($_GET['confirm_duplicate']??'')==='1';
if($confirm){
    if(!$pair||$_SERVER['REQUEST_METHOD']!=='GET'||$pair['version']!==(int)$record['row_version']){
        throw new HttpFailure(409,'この申請は取り消せません。最新の申請状況を確認してください。');
    }
    $keep=$service->read($user['id'],$pair['keep_id']);
    $_SESSION['club_cancel']=['actor'=>$user['id'],'expires'=>time()+600,'pair'=>$pair,'token'=>bin2hex(random_bytes(24))];
}
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>クラブ登録の申請</title><script src="/manage/assets/input-normalization.js" defer></script><script src="/manage/assets/club-intake.js?v=20261216b" defer></script><link rel="stylesheet" href="/manage/assets/dashboard.css"><link rel="stylesheet" href="/manage/assets/office.css"><link rel="stylesheet" href="/manage/assets/operation-help.css"><script src="/manage/assets/operation-help.js?v=20261216b" defer></script></head>
<body class="office-page"><a class="skip-link" href="#main">本文へ移動</a><header class="portal-header"><div class="portal-container portal-header-inner"><a class="portal-brand" href="/manage/">JMRC近畿ポータル</a><span class="account-email"><?=$e($user['email'])?></span></div></header>
<main id="main" class="portal-container" tabindex="-1"><h1>クラブ登録の申請</h1>
<?php if($confirm):?>
<section class="office-panel"><h2>重複申請の取消を確認</h2>
<p><?=$year?>年度の申請です。クラブ名と申請番号を確認してください。</p>
<h3>残す申請番号 <?=$pair['keep_id']?></h3>
<p><?=$e($keep['data']['club_name'])?>（JAF番号 <?=$e($keep['data']['jaf_number'])?>）</p>
<p>照合済みです。発行済みの請求と入金記録はそのまま残ります。</p>
<h3>取り消す申請番号 <?=$pair['id']?></h3>
<p><?=$e($values['club_name'])?>（JAF番号 <?=$e($values['jaf_number'])?>）</p>
<p>この申請の請求はありません。取り消すと履歴は残りますが、訂正や再申請はできません。取消メールは送信しません。</p>
<form method="post" action="/manage/club-register.php" class="office-form">
<?php $hidden('cancel_duplicate');?>
<input type="hidden" name="keep_id" value="<?=$pair['keep_id']?>">
<input type="hidden" name="cancel_token" value="<?=$e($_SESSION['club_cancel']['token'])?>">
<div class="office-field office-wide"><label><input type="checkbox" name="confirmed" value="1" required>
申請番号 <?=$pair['keep_id']?> を残し、申請番号 <?=$pair['id']?> だけを取り消します</label></div>
<div class="office-submit"><button type="submit" class="office-button">申請番号 <?=$pair['id']?> を取り消す</button></div>
</form><p><a href="?id=<?=$pair['id']?>&amp;all=1">取り消さずに戻る</a></p></section>
</main></body></html><?php exit;endif;?>
<?php if($cancelled):?>
<section class="office-panel"><h2>申請番号 <?=$e($record['id'])?> は重複のため取消済みです</h2>
<p><?=$year?>年度のこの申請について、お支払いは不要です。申請内容は履歴として残っています。</p>
<p>取消日時 <?=(new DateTimeImmutable($record['cancelled_at'],new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y年n月j日 H:i:s')?>（日本時間）</p>
<?php if(isset($record['cancelled_by'])):?><p><?=$e($record['cancellation_reason'])?> ／ 取消担当者のID <?=$record['cancelled_by']?></p><?php endif;?>
<h3>取り消した申請の内容</h3>
<dl><?php foreach(ClubRegistrationData::LABELS as $key=>$label):if(isset($values[$key])):?><dt><?=$e($label)?></dt><dd><?=$e($values[$key])?></dd><?php endif;endforeach;?></dl>
</section>
<?php if($office){
    require_once __DIR__.'/_club-mail-history.php';
    jmrc_club_mail_history($db,(int)$user['id'],'intake',(int)$record['id'],(int)$record['id'],true);
}?>
<?php else:?>
<?php if($pair):?><section class="office-panel"><h2>同じクラブの申請があります</h2>
<p>申請番号 <?=$pair['keep_id']?> は照合済みです。申請番号 <?=$pair['id']?> が重複している場合は、次の画面で両方の申請を確認してください。</p>
<a href="?id=<?=$pair['id']?>&amp;all=1&amp;confirm_duplicate=1">重複申請の取消を確認</a></section><?php endif;?>
<?php if($notice&&in_array($notice['action'],['link','return'],true)):?>
<section class="office-panel office-success" role="status">
<?php if($notice['action']==='link'):?>
<h2>年度登録に接続しました。</h2>
<p>申請番号 <?=$e($record['id'])?>　<?=$e($record['data']['club_name'])?>（<?=$e($year)?>年度）</p>
<p>照合は完了しました。次は<a href="/manage/club-finance.php?intake=<?=$e($record['id'])?>">会費の請求状況を確認してください</a>。年度承認は別の手続きです。</p>
<?php else:?>
<h2>申請番号 <?=$e($record['id'])?> を差し戻しました。</h2>
<p>理由は申請者の画面に表示されます。下の「申請状況」でメールの送信結果を確認してください。</p>
<?php endif;?></section>
<?php elseif($notice):?><section class="office-panel office-success" role="status" aria-labelledby="submitted-title"><h2 id="submitted-title"><?=$notice['action']==='submit'?'申請を提出しました。事務局の確認待ちです。':'訂正した申請を保存しました。事務局の確認待ちです。'?></h2><p>申請番号 <strong><?=$e($record['id'])?></strong> をメモしてください。次は事務局が内容を確認します。同じ申請を新しく作り直す必要はありません。請求・入金確認・年度承認はまだ完了していません。</p></section><?php endif;?>
<section class="office-panel" aria-labelledby="intake-period-title">
<h2 id="intake-period-title">登録方法ごとの受付状況</h2>
<p>新規入会・再加入：<?=$open?'提出できます':'現在は提出できません'?>。</p>
<?php if($renewalOpen):?>
<p>更新：提出できます。</p>
<?php elseif($open&&$renewalStart&&$now<$renewalStart):?>
<p>更新：<?=$e($renewalStart->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y年n月j日 H:i'))?>（日本時間）から受け付けます。更新する方は受付開始までお待ちください。「新規入会」で提出しないでください。</p>
<?php else:?>
<p>更新：現在は提出できません。</p>
<?php endif;?>
<?php if(!$open):?><p>会費と入力項目は確認できます。</p><?php endif;?>
<p>申請前に事務局の確認を受ける必要はありません。クラブ代表者の権限がなくても申請できます。提出後に事務局が前年度の登録内容と照合します。</p>
<p>オンラインエントリーの個人用アカウントでも、新規入会や更新を申請できます。クラブ用のアカウントを別に作る必要はありません。</p>
</section>
<?php if(!$record):?><p class="portal-notice">すでに申請した方は、<a href="#club-list-title">申請一覧</a>から該当する申請を開いてください。住所などを直す場合も、同じ年度にもう一度申請する必要はありません。照合済みの場合は事務局にご連絡ください。</p><?php endif;?>
<p class="portal-notice"><?=$e(ClubFeePolicy::ANNUAL_NOTICE_2027)?></p>
<p>新規入会・再加入の入会金は10,000円です。関連団体・企業は入会金が免除されます。</p>
<p>更新の入会金は、3月31日までに年会費全額の入金確認が済むと0円です。確認後に入金記録を訂正しても入会金はかかりません。期限内に確認が済まなかった場合は、関連団体・企業を除き、4月1日から入会金10,000円を追加で請求します。</p>
<p class="portal-notice">提出済み申請の訂正再申請：<?=$reviewState['closed']?'この年度は終了しました。再開方法は運営確認中です。':($reviewOpen?'事務局が年度全体を終了するまで可能です。新規提出の締切後も、差し戻された申請を訂正できます。':'準備中です。')?></p>
<nav class="office-actions" aria-label="クラブ手続き"><a class="office-button secondary" href="/manage/club-register.php?reuse=entry">既存エントリーのクラブ情報を使う</a><a class="office-button secondary" href="/manage/club-finance.php">クラブ会費・承認状況</a></nav>
<?php if($reuse):?><p class="portal-notice" role="status">このアカウントの既存クラブ情報を入力欄へ反映しました。JAF番号・区分・登録方法を確認し、空欄の追加項目を入力してください。既存の代表者連絡先：<?=$e($reuse['rep_contact_reference'])?>。申請や権限の付与はまだ行っていません。</p><?php elseif(($_GET['reuse']??'')==='entry'):?><p class="portal-notice" role="status">このアカウントに紐づく有効な旧クラブ情報はありません。新規入力できます。</p><?php endif;?>
<?php if($quote):?><section class="office-panel"><h2>選択した区分の会費</h2><p>年会費 <?=number_format($quote['annual_yen'])?>円 ＋ 入会金 <?=number_format($quote['joining_yen'])?>円 ＝ 合計 <?=number_format($quote['total_yen'])?>円</p><p>料金確認だけでは申請・請求・入金記録は作成されません。</p></section><?php endif;?>
<?php if($record&&$records->allowed($user['id'])):
$saved=$_SESSION['office_saved']??null;unset($_SESSION['office_saved']);?>
<section class="office-panel" id="office-records"><h2>事務局の登録記録　<?=$e($record['data']['club_name'])?></h2>
<?php if($saved&&$saved[0]===$user['id']&&$saved[1]===(int)$record['id']):?><p role="status"><?=$saved[2]==='jaf_dates'?'JAFの日付を保存しました。':'備考を保存しました。'?></p><?php endif;?>
<form method="post" class="office-form"><?php $hidden('jaf_dates');?>
<input type="hidden" name="revision" value="<?=$e($record['jaf_revision'])?>">
<label class="office-field">JAF登録・更新日（当年度）<input type="date" name="current_on" required value="<?=$e($record['jaf_current_on'])?>"></label>
<p>この年度のJAF登録または更新が完了した日を入力してください。保存しても照合や年度承認は行いません。</p>
<button class="office-button" type="submit">JAFの日付を保存する</button></form>
<?php if($record['review_state']==='linked'):
[$noteVersion,$officeNote]=$records->note($user['id'],(int)$record['id']);?>
<form method="post" class="office-form"><?php $hidden('office_note');?>
<input type="hidden" name="revision" value="<?=$e($noteVersion)?>">
<label class="office-field office-wide">事務局専用の備考<textarea name="note" maxlength="2000" rows="4"><?=$e($officeNote)?></textarea></label>
<p>同じクラブの翌年度にも引き継ぎます。連絡先などが変わったら書き直してください。事務局権限のある人だけが読み書きできます。</p>
<button class="office-button" type="submit">備考を保存する</button></form>
<?php else:?><p>照合が済むと、クラブごとの備考を入力できます。</p><?php endif;?></section>
<?php endif;?>
<?php if($office&&$record){
    require_once __DIR__.'/_club-mail-history.php';
    jmrc_club_mail_history($db,(int)$user['id'],'intake',(int)$record['id'],(int)$record['id']);
}?>
<?php if($record):?><section class="office-panel"><h2>申請状況</h2><p>申請番号 <?=$e($record['id'])?> ／ <?=$e(['submitted'=>'提出済み','renewal_review'=>'更新：事務局の照合待ち','returned'=>'差し戻し：訂正して再申請してください','linked'=>'年度登録へ接続済み'][$record['review_state']])?></p><p>年会費 <?=number_format((int)$record['annual_yen'])?>円・入会金 <?=number_format((int)$record['joining_yen'])?>円・合計 <?=number_format($record['total_yen'])?>円</p>
<?php if($record['review_state']==='returned'):?><p class="portal-notice">訂正のお願い：<?=$e($record['data']['return_reason']??'')?></p>
<?php if($office):?><p class="portal-notice" role="status">差し戻しメール　<?=$e((new \Jmrc\Mail\ClubReturnNotice($db))->status($record))?></p><?php endif;?><?php endif;?>
<?php $awaitingJaf=($record['data']['jaf_number']??null)==='';if($awaitingJaf):?>
<p class="portal-notice">JAF登録番号の確認待ちです。事務局がJAFに問い合わせ、番号を確認してから年度登録に進みます。</p>
<?php endif;?>
<?php if($record['club_year_id']):?><p>入金記録・承認者の年度承認がそろうまで年度資格は有効になりません。</p><a class="office-button" href="/manage/club-finance.php?intake=<?=$e($record['id'])?>">振込先・入金・承認状況を確認する</a><?php endif;?></section><?php endif;?>
<section class="office-panel"><h2>既存クラブの更新候補</h2><form method="get" class="office-form"><?php if($record):?><input type="hidden" name="id" value="<?=$e($record['id'])?>"><?php endif;?><div class="office-field"><label for="candidate-query">クラブ名・正式略称・コード</label><input id="candidate-query" name="q" value="<?=$e($query)?>" maxlength="128"></div><div class="office-submit"><button class="office-button secondary">更新候補を探す</button></div></form><p>2026年度名簿90件を更新確認の資料として使用します。候補は最大50件です。見つからない場合は名称・略称・6桁コードで検索してください。旧オンラインエントリーの近畿クラブ名・略称は検索に流用しません。名簿外は事務局が個別確認します。候補未選択でも名称を入力して申請でき、提出後に事務局が照合します。名簿への掲載だけでは2027年度の資格は有効になりません。</p></section>
<section class="office-panel"><h2><?=$record?'提出した登録内容':'登録内容を入力する'?></h2>
<form method="post" class="office-form" id="club-intake-form"><?php echo '<input type="hidden" name="_csrf" value="'.$csrf.'">';?>
<?php if($record):?><input type="hidden" name="id" value="<?=$e($record['id'])?>"><input type="hidden" name="row_version" value="<?=$e($record['row_version'])?>"><?php else:?><input type="hidden" name="request_key" value="<?=bin2hex(random_bytes(24))?>"><?php endif;?>
<div class="office-field office-wide"><label for="club-candidate_ref">更新候補（未選択でも申請可能）</label><select id="club-candidate_ref" name="candidate_ref" aria-describedby="candidate-help"><option value="">候補を選ばず入力する</option><?php $found=false;foreach($candidates as $c):$selected=($values['candidate_ref']??'')===$c['ref'];$found=$found||$selected;?><option value="<?=$e($c['ref'])?>" data-name="<?=$e($c['name'])?>" data-short="<?=$e($c['short_name'])?>" data-jaf-number="<?=$e($c['candidate_jaf_number'])?>" data-jaf-kind="<?=$e($c['candidate_jaf_kind'])?>" data-candidate-help="<?=$e($c['candidate_hint'])?>" <?=$selected?'selected':''?>><?=$e($c['name'].' ／ '.$c['short_name'].' ／ '.$c['code'])?></option><?php endforeach;if(!$found&&!empty($values['candidate_ref'])):?><option value="<?=$e($values['candidate_ref'])?>" selected>提出時の更新候補 <?=$e($values['candidate_ref'])?></option><?php endif;?></select><p id="candidate-help" class="office-help" role="status">候補の番号・格式は入力補助です。区分6や格式を判別できない候補は、登録資料を確認して選択してください。JavaScriptを使わない場合は番号と格式を手入力できます。</p></div>
<div class="office-field"><label for="club-year">登録年度</label><select id="club-year" name="year" required><?php foreach($years as $y):?><option value="<?=$e($y['year'])?>" <?=(int)$y['year']===$year?'selected':''?>><?=$e($y['year'])?>年度</option><?php endforeach;?></select></div>
<div class="office-wide">
<p>初めて登録する場合や再加入の場合は、更新候補を「候補を選ばず入力する」のままにして、登録方法で「新規入会」を選んでください。</p>
<p>前年度に登録したクラブは「更新」を選んでください。候補を選ぶだけではクラブの操作権限は付きません。</p>
</div>
<div class="office-field"><label for="club-registration_kind">登録方法</label><?php $select('registration_kind',ClubRegistrationData::REGISTRATION_CHOICES,($values['registration_kind']??'')==='rejoin'?'new':(string)($values['registration_kind']??''));?></div>
<div class="office-field"><label for="club-jaf_number">JAF登録番号（5桁）</label><input id="club-jaf_number" name="jaf_number" inputmode="numeric" maxlength="5" pattern="[0-9]{5}" aria-describedby="jaf-number-help" value="<?=$e($values['jaf_number']??'')?>"><p id="jaf-number-help" class="office-help">先頭の0も含めて5桁で入力してください。区分を表す数字は付けません。同じ番号の別クラブがある場合は事務局が確認します。賛助会員の「関連団体・企業」でJAF登録番号がない場合だけ、空欄で提出できます。</p></div>
<?php
// 表示用にまとめる。LABELSと暗号保存する項目順は変更せず、過去申請の再送判定を保持する。
$groups=['クラブの情報'=>[],'代表者の情報'=>[],'連絡先の情報'=>[]];
foreach(ClubRegistrationData::LABELS as $key=>$label){$group=str_starts_with($key,'rep_')?'代表者の情報':(str_starts_with($key,'contact_')?'連絡先の情報':'クラブの情報');$groups[$group][$key]=$label;}
foreach($groups as $group=>$labels):?><fieldset><legend><?=$e($group)?></legend><div class="office-fields">
<?php if($group==='連絡先の情報'):?><div class="office-field office-wide"><label for="club-same_contact">代表者が連絡先を兼ねる</label><select id="club-same_contact" name="same_contact"><option value="0">別の担当者</option><option value="1" <?=($values['same_contact']??'')==='1'?'selected':''?>>代表者と同じ（連絡先の再入力を省略）</option></select><p class="office-help">代表者と同じ場合、下の連絡先欄は省略できます。別の担当者の場合は連絡先を入力してください。電話と携帯電話はどちらか一つで構いません。</p></div><?php endif;?>
<?php foreach($labels as $key=>$label):$phonePair=in_array($key,['rep_phone','rep_mobile','contact_phone','contact_mobile'],true);?><div class="office-field"><label for="club-<?=$e($key)?>"><?=$e($label)?><?=$key==='company'?'（任意）':($phonePair?'（どちらか一つ必須）':'')?></label>
<?php if(in_array($key,['jaf_kind','membership_kind','region'],true)):$options=match($key){'jaf_kind'=>ClubFeePolicy::CATEGORIES,'membership_kind'=>ClubRegistrationData::MEMBERSHIPS,default=>\Jmrc\Club\ClubContact::REGIONS};$select($key,$options,(string)($values[$key]??''));else:$type=str_ends_with($key,'email')?'email':(str_contains($key,'phone')||str_contains($key,'mobile')?'tel':'text');?><input id="club-<?=$e($key)?>" name="<?=$e($key)?>" type="<?=$type?>" maxlength="255" value="<?=$e($values[$key]??'')?>" <?=$key==='company'||$phonePair||str_starts_with($key,'contact_')?'':'required'?> <?=$phonePair?'aria-describedby="representative-phone-help"':''?> <?=str_starts_with($key,'contact_')?'data-contact="1"':''?>><?php endif;?><?php if($key==='rep_mobile'):?><p id="representative-phone-help" class="office-help">電話と携帯電話は、代表者・連絡先それぞれについてどちらか一つを入力してください。代表者と同じ連絡先なら再入力は不要です。</p><?php endif;?></div>
<?php if($key==='region'):?><div class="office-field"><label for="club-region_other"><?= $e(\Jmrc\Club\ClubContact::OTHER_LABEL)?></label><input id="club-region_other" name="region_other" value="<?=$e($values['region_other']??'')?>" maxlength="255"><p class="office-help">近畿6支部以外の所属先です。「他地区」を選んだ場合に入力してください。所在地だけで正会員・賛助を自動決定しません。</p></div><?php endif;?>
<?php endforeach;?></div></fieldset><?php endforeach;?>
<p class="office-help office-wide">この申請では返金用の口座を入力する必要はありません。会費の振込先は、請求後に「振込先・入金・承認状況」で確認できます。</p>
<?php if(!$record):?>
<div class="office-field office-wide" id="jaf-check">
<label><input type="checkbox" name="jaf_confirmed" value="1" aria-describedby="jaf-help">JAFでクラブの登録または更新を済ませました</label>
<p id="jaf-help" class="office-help">クラブはチェックを入れると申請を提出できます。提出後、事務局がJAFの登録状況を確認すると受付が完了します。賛助の関連団体・企業はチェック不要です。年度登録の完了には、入金確認と承認も必要です。</p>
<noscript>関連団体・企業はチェック不要です。</noscript>
</div>
<?php endif;?>
<div class="office-submit"><button class="office-button secondary" name="action" value="quote" formnovalidate>会費だけ確認する</button><button class="office-button" name="action" value="<?=$record?'update':'submit'?>" <?=!($record?$reviewOpen:$open)||($record&&$record['review_state']==='linked')?'disabled':''?>><?=$record?($record['review_state']==='returned'?'訂正して再申請する':'申請内容を訂正する'):'申請を提出する'?></button></div></form></section>
<?php if($office&&$record&&in_array($record['review_state'],['submitted','renewal_review'],true)):?><section class="office-panel"><h2>申請の差し戻し</h2><p>番号や区分が誤っている場合は、理由を記載して差し戻します。申請者が訂正して再申請するまで、年度登録へ接続できません。<?=($config['club_return_mail_enabled']??false)===true?'申請者の登録メールに確認の案内を送り、support@jmrc-kinki.com に控えを送ります。理由はメールに載せません。':'メールは自動送信されません。申請者に個別に連絡してください。'?></p><form method="post" class="office-form" aria-label="申請の差し戻し"><?php $hidden('return');?><div class="office-field office-wide"><label for="return-reason">訂正してほしい項目と理由</label><textarea id="return-reason" name="reason" required maxlength="2000"></textarea></div><div class="office-submit"><button class="office-button secondary" <?=$reviewOpen?'':'disabled'?>>理由を添えて差し戻す</button></div></form></section><?php endif;?>
<?php if($office&&$record&&in_array($record['review_state'],['submitted','renewal_review'],true)):
$official=$useRoster($record);
$normalize=static fn($v)=>mb_strtolower(trim(\Jmrc\Input\TextInput::normalize((string)$v)),'UTF-8');
$matchFields=['jaf_number'=>'candidate_jaf_number','club_name'=>'name','club_short'=>'short_name'];
$reviewCandidates=[];
if($official){
    // 名簿の6桁で選び、接続時に旧台帳の重複・削除・既存の内部IDを再確認する。
    foreach(ClubRoster::rows() as $row){
        $ref='roster2026:'.$row['code'];
        $reviewCandidates[$ref]=['ref'=>$ref]+$row+ClubFeePolicy::candidateFields($row['code']);
    }
}else{
    $reviewCandidates=array_column($candidates,null,'ref');
    foreach(array_keys($matchFields) as $field){
        $term=$normalize($record['data'][$field]??'');
        if($term!==''&&mb_strlen($term)<=128){$reviewCandidates+=array_column($service->candidates($user['id'],$term),null,'ref');}
    }
}
$matches=[];
foreach($reviewCandidates as $ref=>$candidate){
    $reasons=[];
    if($ref===($record['data']['candidate_ref']??'')){$reasons[]='申請者が選択';}
    foreach($matchFields as $field=>$column){
        $term=$normalize($record['data'][$field]??'');
        if($term!==''&&$term===$normalize($candidate[$column]??'')){
            $reasons[]=['jaf_number'=>'JAF番号','club_name'=>'名称','club_short'=>'略称'][$field].'一致';
        }
    }
    if($reasons){$matches[$ref]=implode('・',$reasons);}
}
?><section class="office-panel"><h2>提出後の事務局照合</h2>
<?php if($official):?>
<p>更新の申請が、前年度と同じクラブから届いたかを確認します。2026年度の近畿の名簿（<?=count($reviewCandidates)?>件）から、クラブ名・略称・6桁のコードを確認して選んでください。申請内容と一致する項目があるクラブを先に表示します。</p>
<p>名簿にないときは、別のクラブを選ばず、前年度の登録資料を確認してください。照合が済んだら、会費の請求に進みます。年度承認は入金を確認した後に行います。</p>
<?php else:?><p>更新・再加入は旧台帳または2026年度名簿の候補を選択します。名簿にだけあるクラブは、事務局が番号・申請者を照合した後にポータルへ接続します。旧台帳は変更しません。番号が空欄のときは、JAFから回答が届いてから、下の欄にその番号を入力してください。仮の番号は使わないでください。これは入金後の年度承認とは別の、登録情報の接続です。</p><?php endif;?>
<form method="post" class="office-form"><?php $hidden('link');?><div class="office-field office-wide"><label for="target-ref">照合した既存クラブ<?=$official?"（2026年度の近畿の名簿）":"（新規は未選択）"?></label><p id="target-hint">申請と一致する項目があるクラブは<?=count($matches)?>件です。番号が同じでも別のクラブの場合があります。名称と登録履歴を確かめて選んでください。</p>
<select id="target-ref" name="target_ref" aria-describedby="target-hint" <?=$official?"required":""?>><option value=""><?=$official?"前年度のクラブを選んでください":"新規クラブ（既存クラブを選ばない）"?></option>
<?php foreach(array_keys($matches+$reviewCandidates) as $ref):$c=$reviewCandidates[$ref];?><option value="<?=$e($c['ref'])?>"><?=$e(isset($matches[$ref])?'【'.$matches[$ref].'】 ':'')?><?=$e($c['name'].' ／ '.$c['short_name'].' ／ '.$c['code'])?></option><?php endforeach;?></select></div><div class="office-field"><label for="fixed-code">JAFが決めた登録番号（5桁）</label><input id="fixed-code" name="fixed_code" inputmode="numeric" maxlength="5" pattern="[0-9]{5}" <?=$awaitingJaf?'required':''?>></div><div class="office-field office-wide"><label><input type="checkbox" name="checked" value="1" required>申請者・クラブ・区分・登録履歴・コードを照合しました<?php if(($record['data']['jaf_kind']??'')!=='business'):?>。JAFの登録・更新が完了していることも確認しました<?php endif;?></label></div><div class="office-submit"><button class="office-button" <?=$reviewOpen?'':'disabled'?>>照合結果を年度登録へ接続する</button></div></form></section><?php endif;?>
<?php endif;?>
<section class="office-panel"><h2 id="club-list-title"><?=$listOffice?'事務局の申請一覧':'自分の申請一覧'?></h2><?php if($staff):?><p><a href="?all=1#club-list-title">事務局：提出済み申請を確認する</a></p><?php endif;?>
<search><form method="get" action="/manage/club-register.php#club-list-title" class="office-form" aria-labelledby="club-list-title">
<?php if($listOffice):?><input type="hidden" name="all" value="1"><?php endif;?>
<div class="office-field"><label for="list-year">一覧の年度</label><select id="list-year" name="list_year"><option value="0">すべての年度</option><?php foreach($years as $y):?><option value="<?=$e($y['year'])?>" <?=(int)$y['year']===$listYear?'selected':''?>><?=$e($y['year'])?>年度</option><?php endforeach;?></select></div>
<div class="office-field"><label for="list-state">一覧の確認状況</label><select id="list-state" name="list_state"><?php foreach(ClubIntakeService::LIST_STATES as $key=>$label):?><option value="<?=$e($key)?>" <?=$key===$listState?'selected':''?>><?=$e($label)?></option><?php endforeach;?></select></div>
<div class="office-submit"><button type="submit" class="office-button secondary">一覧を絞り込む</button></div></form></search>
<p>新しい申請から最大100件を表示します。申請日は最初に提出した日です（日本時間）。訂正して再申請しても変わりません。照合済みでも、入金確認と年度承認が済むまでは年度資格は有効になりません。</p>
<?php if(!$listing):?><p role="status">この条件の申請はありません。年度・確認状況を変えて確認してください。</p><?php endif;?>
<ul class="office-list">
<?php foreach($listing as $item): ?>
<li><a href="?<?=$e(http_build_query(['id'=>$item['id']]+$listParams))?>"><?=$e($item['year'].' '.$item['data']['club_name'].' ／ '.ClubRegistrationData::REGISTRATIONS[$item['registration_kind']])?></a><p>申請番号 <?=$e($item['id'])?> ／ <?=$e(ClubIntakeService::LIST_STATES[$item['review_state']])?><br>
申請日 <?php if(isset($item['submitted_date'])): ?><time datetime="<?=$e($item['submitted_date'])?>"><?=$e(str_replace('-','/',$item['submitted_date']))?></time><?php else: ?>記録なし<?php endif; ?></p>
</li>
<?php endforeach; ?>
</ul>
<nav class="office-actions" aria-label="申請一覧のページ"><a href="?<?=$e(http_build_query($listParams))?>#club-list-title">この条件の先頭へ</a><?php if(count($listing)===100):$last=$listing[array_key_last($listing)];?><a href="?<?=$e(http_build_query($listParams+['before'=>$last['id']]))?>#club-list-title">次の100件を表示する</a><?php endif;?></nav></section>
<?php if($office):?><section class="office-panel"><h2 id="review-close-title">年度全体の訂正再申請を終了する</h2><p>新規提出の締切後、すべての提出内容を照合したときだけ実行できます。未確認・差し戻し中が1件でも残る年度は終了できません。入金確認・年度承認の終了とは別です。自動では終了・再開しません。事務局は理由を記録して訂正受付だけを再開できます。</p><p><?=$e($year)?>年度：未確認・差し戻し中 <?=number_format($reviewState['pending_count'])?>件 ／ <?=$reviewState['closed']?'終了済み':'未終了'?></p><form method="post" action="/manage/club-register.php" class="office-form" aria-labelledby="review-close-title"><input type="hidden" name="_csrf" value="<?=$csrf?>"><input type="hidden" name="action" value="close_review"><div class="office-field"><label for="close-year">終了する年度</label><select id="close-year" name="year" required><?php foreach($years as $y):?><option value="<?=$e($y['year'])?>" <?=(int)$y['year']===$year?'selected':''?>><?=$e($y['year'])?>年度</option><?php endforeach;?></select></div><div class="office-field office-wide"><label for="close-reason">照合完了を確認した記録・理由（必須）</label><textarea id="close-reason" name="reason" required maxlength="2000"></textarea></div><div class="office-field office-wide"><input id="close-confirmed" type="checkbox" name="confirmed" value="1" required><label for="close-confirmed">選んだ年度全体の訂正再申請を終了します（再開には事務局の理由記録が必要です）</label></div><div class="office-submit"><button type="submit" class="office-button" <?=ClubIntakePolicy::enabled($config)&&!$reviewState['closed']?'':'disabled'?>>選んだ年度の訂正再申請を終了する</button></div></form></section><?php endif;?>
<?php if($office&&$reviewState['closed']):?><section class="office-panel"><h2 id="review-reopen-title">訂正再申請を再開する</h2><p>終了した年度の訂正受付だけを再開します。新規申請の締切・入金確認・年度資格は変わりません。</p><form method="post" action="/manage/club-register.php" class="office-form" aria-labelledby="review-reopen-title"><input type="hidden" name="_csrf" value="<?=$csrf?>"><input type="hidden" name="action" value="reopen_review"><input type="hidden" name="year" value="<?=$e($year)?>"><div class="office-field office-wide"><label for="reopen-reason">再開する理由（必須）</label><textarea id="reopen-reason" name="reason" required maxlength="2000"></textarea></div><div class="office-field office-wide"><input id="reopen-confirmed" type="checkbox" name="confirmed" value="1" required><label for="reopen-confirmed"><?=$e($year)?>年度の訂正再申請だけを再開します</label></div><div class="office-submit"><button type="submit" class="office-button" <?=ClubIntakePolicy::enabled($config)?'':'disabled'?>>理由を記録して訂正受付を再開する</button></div></form></section><?php endif;?>
<p><a href="/manage/">マイページへ戻る</a></p><p><a href="http://jmrc-kinki.net/">JMRC近畿ホームページ</a></p></main></body></html>
