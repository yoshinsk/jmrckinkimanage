<?php
// Path: public/manage/club-members.php
// 機能: クラブ代表が所属承認後の会員を確認し、同じ項目でCSV・Excelを保存する。
declare(strict_types=1);
require_once __DIR__.'/_bootstrap.php';
require_once __DIR__.'/_office-layout.php';
require_once dirname($authBootstrap).'/Profile/ClubMemberRoster.php';

use Jmrc\Auth\HttpFailure;
use Jmrc\Profile\ClubMemberRoster;
use Jmrc\Profile\ClubMemberView;

header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
$auth=jmrc_auth();
$actor=$auth->requireIdentity()['id'];
$db=jmrc_db();
$clubs=ClubMemberRoster::clubs($db,(int)$actor);
if(!$clubs){throw new HttpFailure(403,'現在、閲覧できるクラブの会員名簿はありません。');}
$method=$_SERVER['REQUEST_METHOD'];
if(!in_array($method,['GET','POST'],true)){throw new HttpFailure(405,'この方法では操作できません。');}
// 出力時に選択対象を省略しても、別クラブへ自動で切り替えない。
$format='screen';
if($method==='POST'){
    $auth->verifyCsrf($_POST['_csrf']??null);
    $format=$_POST['download']??null;
    if(!in_array($format,['csv','xlsx'],true)){throw new HttpFailure(422,'保存形式を選び直してください。');}
    $id=$_POST['club_year']??'';
}else{
    if(isset($_GET['download'])){throw new HttpFailure(405,'名簿の保存ボタンを使ってください。');}
    $id=$_GET['club_year']??(string)array_key_first($clubs);
}
if(!is_string($id)||!ctype_digit($id)||!isset($clubs[$id])){throw new HttpFailure(403,'このクラブの名簿は開けません。');}
$result=(new ClubMemberRoster($db,jmrc_auth_config()))->read((int)$actor,(int)$id,$format);
if($format!=='screen'){
    header('Content-Type: '.($format==='csv'?'text/csv; charset=utf-8':'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'));
    header('Content-Disposition: attachment; filename="club-members-'.$id.'.'.$format.'"');
    echo $result['file'];exit;
}
$e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
jmrc_office_header('クラブの会員名簿','会費・クラブ');
?>
<section class="office-panel">
<h2><?=$e($result['club']['year'])?>年度　<?=$e($result['club']['name_full'])?>（<?=count($result['rows'])?>人）</h2>
<?php if(count($clubs)>1): ?>
<form method="get" class="office-form">
<div class="office-field"><label for="club-year">年度とクラブ</label>
<select id="club-year" name="club_year">
<?php foreach($clubs as $key=>$club): ?>
<option value="<?=$e($key)?>" <?=(string)$key===$id?'selected':''?>><?=$e($club['year'].'年度 '.$club['name_full'].' '.$club['display_code'])?></option>
<?php endforeach; ?>
</select></div><button class="office-button">名簿を表示する</button></form>
<?php endif; ?>
<p>所属を承認した方は、個人会費の入金を確認する前でも名簿に載ります。名簿だけでは、個人会員資格が有効かどうかは分かりません。</p>
<?php if($result['rows']): ?>
<p>住所や見舞金受取人の情報を含みます。保存したファイルはクラブ内の担当者だけで管理してください。郵便番号などの先頭の0を残すには、Excelを選んでください。</p>
<form method="post" class="office-form">
<input type="hidden" name="_csrf" value="<?=$e($auth->csrfToken())?>">
<input type="hidden" name="club_year" value="<?=$e($id)?>">
<button class="office-button" name="download" value="csv">CSVで保存する</button>
<button class="office-button" name="download" value="xlsx">Excelで保存する</button></form>
<?php else: ?><p>所属を承認した方はまだいません。</p><?php endif; ?>
</section>
<?php foreach($result['rows'] as $row): ?>
<section class="office-panel"><h2><?=$e($row['name'])?></h2>
<dl class="office-definition">
<?php foreach(ClubMemberView::FIELDS as $field=>$label):if($field==='name'){continue;} ?>
<dt><?=$e($label)?></dt><dd><?=$e(($row[$field]??'')!==''?$row[$field]:'未登録')?></dd>
<?php endforeach; ?>
</dl></section>
<?php endforeach; jmrc_office_footer(); ?>
