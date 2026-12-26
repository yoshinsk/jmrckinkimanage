<?php
// Path: public/manage/club-fee-parts.php
// 機能: 事務局が合算請求の内訳を実際の入金ごとに確認する。正式保存は設定で制限する。
declare(strict_types=1);
use Jmrc\Auth\HttpFailure;
use Jmrc\Club\ClubFeeParts;

require_once __DIR__.'/_bootstrap.php';
require_once __DIR__.'/_office-layout.php';
require_once dirname($authBootstrap).'/Club/ClubFeeParts.php';
header('Cache-Control: private, no-store');
$auth=jmrc_auth();
$actor=(int)$auth->requireIdentity()['id'];
$service=new ClubFeeParts(jmrc_db(),jmrc_auth_config());
$post=$_SERVER['REQUEST_METHOD']==='POST';
if($post){$auth->verifyCsrf($_POST['_csrf']??null);}
$intake=filter_var(($post?$_POST:$_GET)['intake']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$action=$post?($_POST['action']??null):'';
if(!$intake||($post&&!in_array($action,['check','save'],true))){throw new HttpFailure(422,'クラブ会費の画面から開き直してください。');}
$error='';
try{
    $view=$service->inspect($actor,$intake,$post?$_POST:null,$action==='save');
    if($action==='save'){header('Location: /manage/club-fee-parts.php?intake='.$intake,true,303);exit;}
}catch(HttpFailure $ex){
    // 金額の入力ミスだけ同じ画面で直せるようにする。入金が変わった場合は古い値を使わない。
    if(!$post||$ex->status!==422){throw $ex;}
    $view=$service->inspect($actor,$intake);
    $error=$ex->getMessage();
    http_response_code(422);
}
$e=static fn($v)=>htmlspecialchars(is_scalar($v)?(string)$v:'',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$checked=$post&&$error==='';
$confirm=$checked&&$view['enabled'];
$bill=$view['bill'];
jmrc_office_header('年会費と入会金の内訳','クラブ登録');
?>
<section class="office-panel">
<h2><?=$e($bill['year'])?>年度　申請番号 <?=$intake?></h2>
<p>請求した年会費は <?=number_format((int)$bill['annual_yen'])?>円、入会金は <?=number_format((int)$bill['joining_yen'])?>円です。</p>
<?php if(!$view['enabled']):?><p><strong>この画面では計算結果だけを確認できます。内訳は保存されません。</strong>請求額、入金記録、年度承認には影響しません。</p><?php endif;?>
<?php if($error!==''):?><p role="alert"><?=$e($error)?></p><?php endif;?>
<?php if($checked||!$view['pending']):?>
<p role="status"><strong><?=$checked?'入力した内訳で計算した結果':'保存済みの内訳'?></strong>　残りの年会費は <?=number_format($view['annual'])?>円、入会金は <?=number_format($view['joining'])?>円です。</p>
<?php endif;?>
<?php if($view['pending']&&!$confirm):?><p>入金ごとに、年会費と入会金に分けて入力してください。片方に全額を充てるときは、もう片方に 0 を入力します。</p><?php endif;?>
<form class="office-form" method="post" action="/manage/club-fee-parts.php">
<input type="hidden" name="_csrf" value="<?=$e($auth->csrfToken())?>">
<input type="hidden" name="intake" value="<?=$intake?>">
<input type="hidden" name="version" value="<?=$e($view['version'])?>">
<?php foreach($view['rows'] as $id=>$row):?>
<fieldset><legend><?=$e($row['date'])?>　入金ID <?=$id?>　<?=number_format($row['amount'])?>円</legend>
<?php if($row['saved']):?><p>保存済み</p><?php endif;?>
<?php foreach(['annual'=>'年会費','joining'=>'入会金'] as $key=>$label):
    $value=$row[$key]??($_POST['parts'][$id][$key]??'');
    $name="parts[$id][$key]";
    if($row['saved']||$confirm):?>
<p><?=$label?>　<?=number_format($value)?>円</p>
<?php if(!$row['saved']):?><input type="hidden" name="<?=$name?>" value="<?=$value?>"><?php endif;?>
<?php else:?>
<label class="office-field"><?=$label?>（円）<input name="<?=$name?>" inputmode="numeric" required maxlength="10" value="<?=$e($value)?>"></label>
<?php endif;endforeach;?>
</fieldset>
<?php endforeach;?>
<?php if($confirm):?>
<label><input type="checkbox" name="checked" value="1" required>入金ごとの内訳を確認しました。保存後は変更できません。</label>
<button class="office-button" name="action" value="save">内訳を保存する</button>
<a href="/manage/club-fee-parts.php?intake=<?=$intake?>">入力し直す</a>
<?php elseif($view['pending']):?>
<button class="office-button" name="action" value="check">合計と残額を確認する</button>
<?php endif;?>
</form>
<p><a href="/manage/club-finance.php?intake=<?=$intake?>">クラブ会費・承認に戻る</a></p>
</section>
<?php jmrc_office_footer(); ?>
