<?php
// Path: public/manage/staff-roles.php
// 機能: 既存担当者の検索、初回招待、役職の登録・解除申請と相互承認を一画面で行う。
declare(strict_types=1);
use Jmrc\Auth\HttpFailure;
use Jmrc\Auth\StaffRolePolicy as Policy;
use Jmrc\Auth\StaffRoleService;
use Jmrc\Mail\PortalMailer;
require_once __DIR__.'/_bootstrap.php';
require_once __DIR__.'/_card-public.php';
$auth=jmrc_auth();
$actor=$auth->requireIdentity()['id'];
$portalConfig=jmrc_auth_config();
$enabled=($portalConfig['staff_role_requests_enabled']??false)===true;
$invites=$enabled && ($portalConfig['staff_invitations_enabled']??false)===true;
if (!$enabled) { $auth->requirePermission('profiles.correct'); }
$service=new StaffRoleService(jmrc_db(),$enabled);
$found=null;
$email=null;
$text=static function(string $key): string {
    $value=$_POST[$key]??'';
    if (!is_string($value)) { throw new HttpFailure(422,'入力形式を確認してください'); }
    return trim($value);
};
$positive=static function(string $key): int {
    $value=filter_var($_POST[$key]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$value) { throw new HttpFailure(422,'対象を選び直してください'); }
    return $value;
};
// 検索値や理由をURLに出さない。保存後は再読込しても再送しない。
if ($_SERVER['REQUEST_METHOD']==='POST') {
    $auth->verifyCsrf($_POST['_csrf']??null);
    if (!$enabled) { throw new HttpFailure(503,'役職の申請受付は準備中です'); }
    $action=$text('action');
    switch ($action) {
        case 'search':
            $email=$text('email');
            $found=$service->search($actor,$email);
            break;
        case 'request':
            $service->request($actor,$text('role'));
            $message='役職を申請しました。別の担当者の承認をお待ちください。';
            break;
        case 'approve':
            $service->approve($actor,$positive('grant'),$positive('version'));
            $message='本人からの役職登録を承認しました。';
            break;
        case 'register':
        case 'revoke':
            $user=$service->search($actor,$text('email'));
            if (!$user || (int)$user['id']!==$positive('subject')) { throw new HttpFailure(409,'アカウントを検索し直してください'); }
            $service->propose($actor,(int)$user['id'],$action,$text('role'),$text('reason'),$text('last_day'),
                $action==='revoke'?$positive('grant'):0,$action==='revoke'?$positive('version'):0);
            $message='変更を申請しました。別の担当者が承認するまで、現在の権限は変わりません。';
            break;
        case 'approved':
        case 'declined':
        case 'withdrawn':
            $service->decide($actor,$positive('change'),$action);
            $message=match($action) {
                'approved'=>'承認しました。変更は反映済みです。',
                'withdrawn'=>'申請を取り下げました。権限は変わりません。',
                default=>'申請を見送りました。権限は変わりません。',
            };
            break;
        case 'invite':
            if (!$invites || $text('confirm_email')!==$text('email')) { throw new HttpFailure(422,'招待先と送信設定を確認してください'); }
            // 隔離時はテスト用配送先を注入。本番では既存のメール送信関数に固定の差出人を渡す。
            $transport=static function($to,$subject,$body,$options): bool {
                // 既存の送信関数が参照するグローバル設定にはメール用設定を読み込む。
                global $config;
                require_once dirname(__DIR__).'/entry/common/mailer.php';
                return send_mail($to,$subject,$body,$options);
            };
            $service->invite($actor,$text('email'),$text('role'),$text('reason'),$text('last_day'),new PortalMailer($transport,true));
            $message='招待メールを送信しました。本人のパスワード設定が終わると、登録の承認待ちに移ります。';
            break;
        case 'cancel_invite':
            if (!$invites) { throw new HttpFailure(503,'招待は停止中です'); }
            $service->cancelInvitation($actor,$positive('invitation'));
            $message='招待を取り消しました。メールのリンクは無効です。';
            break;
        default: throw new HttpFailure(422,'操作を確認してください');
    }
    if (isset($message)) {
        $_SESSION['staff_notice']=$message;
        header('Location: /manage/staff-roles.php',true,303);
        exit;
    }
} elseif ($_SERVER['REQUEST_METHOD']!=='GET') { throw new HttpFailure(405,'GETまたはPOSTを使用してください'); }
$data=$service->overview($actor);
$ownPending=$enabled?$service->pendingFor($actor):[];
$manager=$enabled && array_filter($data['roles'],Policy::officeEquivalent(...));
$history=($_GET['view']??'')==='history';
$before=max(0,(int)filter_var($_GET['before']??0,FILTER_VALIDATE_INT));
$changes=$manager?$service->changes($actor,!$history,$before):[];
$more=count($changes)>20;
$changes=array_slice($changes,0,20);
if (($_GET['format']??null)==='json') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data+['changes'=>$changes,'has_more'=>$more],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    exit;
}
$e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
$label=static fn(string $code)=>Policy::LABELS[Policy::canonical($code)]??$code;
$when=static fn($utc)=>$utc?(new DateTimeImmutable($utc,new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y年n月j日 H:i'):'期限なし';
$fields=static function(array $values) use ($auth,$e): void {
    foreach (['_csrf'=>$auth->csrfToken()]+$values as $key=>$value) {
        echo '<input type="hidden" name="'.$e($key).'" value="'.$e($value).'">';
    }
};
$select=static function(array $roles) use ($e): void { ?>
<label class="office-field">役職<select name="role" required><option value="">選択してください</option>
<?php foreach ($roles as $key=>$name): ?><option value="<?=$e($key)?>"><?=$e($name)?></option><?php endforeach; ?></select></label>
<?php };
$details=static function(bool $term): void { ?>
<?php if ($term): ?><label class="office-field">任期の最終日（日本時間・任意）<input type="date" name="last_day" min="<?=gmdate('Y-m-d',time()+32400)?>"><span class="office-help">空欄なら期限なし。指定した日の翌日午前0時に権限が失効します。</span></label><?php endif; ?>
<label class="office-field office-wide">申請理由（必須）<input name="reason" maxlength="300" placeholder="例　担当者の交代" required></label>
<?php };
require_once __DIR__.'/_office-layout.php';
jmrc_office_header('ユーザー・権限管理',$manager?'事務局':'マイページ');
?>
<?php if (!$enabled): ?><p class="office-readonly" role="status">役職の申請受付は準備中です。現在は確認のみです。</p><?php endif; ?>
<?php if (isset($_SESSION['staff_notice'])): ?><p class="office-success" role="status"><?=$e($_SESSION['staff_notice'])?></p><?php unset($_SESSION['staff_notice']); endif; ?>
<p class="office-intro">事務局と運営委員の登録・解除は承認者が、承認者の登録・解除は運営委員が承認します。申請した人と対象者は承認できません。</p>
<?php if ($manager): ?>
<section class="office-panel"><h2>担当者を探す</h2>
<p>交代のときは後任者を先に登録し、承認後に前任者の役職を解除してください。兼任している他の役職は残ります。</p>
<form method="post" class="office-form"><?php $fields(['action'=>'search']); ?>
<label class="office-field office-wide">サインイン用メールアドレス<input name="email" type="email" autocomplete="off" value="<?=$e($email)?>" maxlength="190" required></label>
<div class="office-submit"><button class="office-button">検索する</button></div></form>
<?php if ($email!==null && !$found): ?>
<h3>利用可能なアカウントが見つかりません</h3>
<p>メールアドレスを確認してください。登録済みで本人確認が終わっていない場合は、先に本人確認を済ませてください。</p>
<?php if ($invites): ?>
<h3>新規担当者を招待する</h3><p>招待先は <strong><?=$e($email)?></strong> です。リンクは24時間、1回だけ使えます。</p>
<form method="post" class="office-form"><?php $fields(['action'=>'invite','email'=>$email]); ?>
<label class="office-field office-wide">送信先をもう一度入力してください<input type="email" name="confirm_email" required autocomplete="off"></label>
<?php $select(Policy::LABELS); $details(true); ?><div class="office-submit"><button class="office-button">招待メールを送る</button></div></form>
<?php else: ?><p>新規担当者への招待メールは停止中です。</p><?php endif; ?>
<?php elseif ($found): ?>
<h3><?=$e($found['email'])?></h3>
<?php $self=(int)$found['id']===$actor; $available=Policy::LABELS; $target=['subject'=>$found['id'],'email'=>$found['email']];
foreach ($found['roles'] as $grant):
    if ($grant['ended']) { continue; }
    unset($available[Policy::canonical($grant['code'])]); ?>
<article class="office-history"><h3><?=$e($label($grant['code']))?>　<?=$grant['effective']?'有効':'申請中または就任前'?></h3>
<p>失効日時　<?=$e($when($grant['valid_until']))?></p>
<?php if (!$self && $grant['effective']): ?>
<details><summary>この役職の解除を申請する</summary>
<p>承認と同時にこの役職の権限がなくなります。共通アカウントと過去の記録は残ります。</p>
<form method="post" class="office-form"><?php $fields($target+['action'=>'revoke','role'=>$grant['code'],'grant'=>$grant['id'],'version'=>$grant['row_version']]); $details(false); ?>
<div class="office-submit"><button class="office-button secondary"><?=$e($label($grant['code']))?>の解除を申請する</button></div></form></details>
<?php endif; ?></article>
<?php endforeach; ?>
<?php if ($self): ?><p>ご自身の登録は下の「自分の役職を申請する」から行えます。ご自身の解除は他の担当者に依頼してください。</p>
<?php elseif ($available): ?><h3>役職を追加する</h3>
<form method="post" class="office-form"><?php $fields($target+['action'=>'register']); $select($available); $details(true); ?>
<div class="office-submit"><button class="office-button">登録を申請する</button></div></form>
<?php endif; endif; ?></section>
<?php if ($invites && ($waiting=$service->invitations($actor))): ?>
<section class="office-panel"><h2>招待中の担当者</h2>
<?php foreach ($waiting as $row): ?><article class="office-history"><h3><?=$e($row['email'])?>　<?=$e($label($row['role_code']))?></h3>
<p>リンクの期限　<?=$e($when($row['expires_at']))?></p>
<form method="post"><?php $fields(['action'=>'cancel_invite','invitation'=>$row['id']]); ?><button class="office-button secondary">招待を取り消す</button></form></article><?php endforeach; ?>
</section><?php endif; ?>
<section class="office-panel"><h2><?=$history?'変更履歴':'担当者からの申請'?></h2>
<a href="staff-roles.php<?=$history?'':'?view=history'?>"><?=$history?'承認待ちに戻る':'変更履歴を見る'?></a>
<?php if (!$changes): ?><p>該当する申請はありません。</p><?php endif; ?>
<?php foreach ($changes as $x): $remove=$x['operation']==='revoke'; ?>
<article class="office-history">
<h3><?=$e($x['email'])?>　<?=$e($label($x['code']))?>の<?=$remove?'解除':'登録'?></h3>
<p><?=$e($when($x['requested_at']))?>　申請者　<?=$e($x['requester'])?></p><p>理由　<?=$e($x['reason'])?></p>
<?php if (!$remove): ?><p>失効日時　<?=$e($when($x['term_until']))?></p><?php endif; ?>
<?php if ($history): ?><p><?=$e(['approved'=>'承認','withdrawn'=>'取り下げ','declined'=>'見送り'][$x['status']])?>　<?=$e($x['decider'])?>　<?=$e($when($x['decided_at']))?></p>
<?php else: ?>
<?php if ($remove): ?><p>解除後に残る役職　<?=$e(implode('、',array_map($label,$x['remaining']))?:'なし')?></p><?php endif; ?>
<?php if ($x['can_decide']): ?>
<form method="post" class="office-form"><?php $fields(['change'=>$x['id']]); ?>
<div class="office-submit"><button name="action" value="approved" class="office-button"><?=$remove?'解除':'登録'?>を承認する</button>
<button name="action" value="declined" class="office-button secondary">見送る</button></div></form>
<?php else: ?><p><?=$x['code']==='APPROVER'?'運営委員':'承認者'?>の判断を待っています。</p>
<?php if ($x['can_withdraw']): ?><form method="post"><?php $fields(['change'=>$x['id'],'action'=>'withdrawn']); ?><button class="office-button secondary">申請を取り下げる</button></form><?php endif; ?>
<?php endif; endif; ?></article><?php endforeach; ?>
<?php if ($more): ?><a href="?view=<?=$history?'history':'pending'?>&amp;before=<?=(int)end($changes)['id']?>">次の20件を見る</a><?php endif; ?>
</section>
<?php endif; ?>
<?php foreach ($ownPending as $item): ?><p class="portal-notice" role="status"><?=$e($label($item['code']))?>の<?=$item['operation']==='register'?'登録':'解除'?>は承認待ちです。改めて申請する必要はありません。</p><?php endforeach; ?>
<?php if ($enabled): ?><section class="office-panel"><h2>自分の役職を申請する</h2><form method="post" class="office-form">
<input type="hidden" name="_csrf" value="<?=$e($auth->csrfToken())?>"><input type="hidden" name="action" value="request">
<div class="office-field"><label for="role">希望する役職</label><select id="role" name="role" required><?php foreach (\Jmrc\Auth\StaffRolePolicy::LABELS as $code=>$label): ?><option value="<?=$e($code)?>"><?=$e($label)?></option><?php endforeach; ?></select></div>
<div class="office-submit"><button class="office-button" type="submit">役職を申請する</button></div></form></section><?php endif; ?>
<section class="office-panel"><h2>自分の役職と本人からの申請</h2>
<?php if (!$data['grants']): ?><p>表示できる役職・申請はありません。</p><?php endif; ?>
<?php foreach ($data['grants'] as $row): ?><article class="office-history"><h3><?=$e(\Jmrc\Auth\StaffRolePolicy::LABELS[\Jmrc\Auth\StaffRolePolicy::canonical($row['code'])]??$row['code'])?></h3>
<p><?=$e($row['email'])?>　<?=$e(['pending'=>'承認待ち','active'=>$row['effective']?'有効':'登録済み（現在は無効）','revoked'=>'解除済み'][$row['status']]??$row['status'])?></p>
<?php if ($enabled && $row['can_approve']): ?><form method="post" class="office-form"><input type="hidden" name="_csrf" value="<?=$e($auth->csrfToken())?>"><input type="hidden" name="action" value="approve"><input type="hidden" name="grant" value="<?=$e($row['id'])?>"><input type="hidden" name="version" value="<?=$e($row['row_version'])?>"><div class="office-submit"><button class="office-button" type="submit">この役職登録を承認する</button></div></form><?php endif; ?>
</article><?php endforeach; ?>
<?php if ($data['truncated']): ?><p>直近200件を表示しています。それ以前の確認は事務局へご連絡ください。</p><?php endif; ?>
</section><?php jmrc_office_footer(); ?>
