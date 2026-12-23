<?php
// Path: integration/jmrckinki/login.php → entry/login.php
// 機能: ポータルとエントリーの共通サインイン。競技会の申込途中は許可された画面へ戻す。
declare(strict_types=1);
require_once __DIR__ . '/common/csrf.php';

$app = $_POST['app'] ?? $_GET['app'] ?? null;
$key = $_POST['return_key'] ?? $_GET['return_key'] ?? null;
$next = $_POST['next'] ?? $_GET['next'] ?? null;
// 未ログインでも任意URLや配列をフォームへ反映しない。
foreach ([$app, $key, $next] as $argument) {
    if ($argument !== null && !is_string($argument)) {
        throw new \Jmrc\Auth\HttpFailure(400, 'Invalid return destination');
    }
}
// 通知から開いたページはタブごとのフォーム内で保持し、通常のサインインには引き継がない。
$mailPage = $app === 'manage' && is_string($key) && \Jmrc\Auth\SharedAuth::isMailPage($key);
if ($mailPage) { header('Referrer-Policy: no-referrer'); }
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $email = $_POST['email'] ?? '';
    $password = $_POST['password'] ?? '';
    if (!is_string($email) || !is_string($password) || !auth_login(trim($email), $password)) {
        http_response_code(401);
        $error = 'サインインに失敗しました';
    }
}
if (auth_user()) {
    header('Location: ' . jmrc_auth()->afterLogin($app, $key, $next), true, 303);
    exit;
}
require_once __DIR__ . '/common/header.php';
?>
<link rel="stylesheet" href="/manage/assets/operation-help.css">
<script src="/manage/assets/operation-help.js?v=entry-20261215" defer></script>
<h1 class="h4 mb-3">JMRC近畿ポータルにサインイン</h1>
<?php if ($mailPage): ?>
<div class="alert alert-info" role="status">
  <strong>現在、サインインしていません。</strong><br>
  <?=match(true){
      $key==='/manage/staff-roles.php'=>'担当者のアカウント',
      str_starts_with($key,'/manage/clubs.php?'),
      str_starts_with($key,'/manage/club-finance.php?')&&!str_contains($key,'&charge=')=>'申請したアカウントまたは承認者のアカウント',
      default=>'申請したアカウント',
  }?>でサインインしてください。サインインすると、メールに記載されたページが開きます。
</div>
<?php endif; ?>
<?php if ($error): ?><div class="alert alert-danger" role="alert"><?=h($error)?></div><?php endif; ?>
<!-- 既存headerのBootstrapに合わせ、ラベル・入力欄を項目ごとに縦配置する。 -->
<form method="post">
  <?=csrf_field()?>
  <?php foreach (['app'=>$app,'return_key'=>$key,'next'=>$next] as $name=>$value): ?>
    <?php if ($value !== null): ?><input type="hidden" name="<?=h($name)?>" value="<?=h($value)?>"><?php endif; ?>
  <?php endforeach; ?>
  <div class="mb-3">
    <label class="form-label" for="login-email">メールアドレス</label>
    <input id="login-email" class="form-control" type="email" name="email" autocomplete="username" required>
  </div>
  <div class="mb-3">
    <label class="form-label" for="login-password">パスワード</label>
    <input id="login-password" class="form-control" type="password" name="password" autocomplete="current-password" required>
  </div>
  <button class="btn btn-primary" type="submit">サインイン</button>
</form>
<div class="mt-3">
  <a href="/entry/forgot.php">パスワードがわからない場合やパスワードの変更はこちら</a>
</div>
<section class="mt-4 pt-3 border-top" aria-labelledby="registration-heading">
  <h2 class="h5" id="registration-heading">アカウントをお持ちでない方</h2>
  <div class="d-grid d-sm-flex gap-2">
    <a class="btn btn-outline-primary py-2 px-4" href="/entry/regist.php">エントラント登録</a>
    <a class="btn btn-outline-primary py-2 px-4" href="/entry/clubregist.php">クラブ登録</a>
  </div>
  <p class="mt-2 mb-0">クラブの年度登録・更新は、サインイン後に「会費・クラブ」から「クラブ登録の申請」を選んでください。</p>
</section>
<div class="mt-3">
  <a href="/entry/index.php">サインインせずに競技会一覧を見る</a>
</div>
<?php require_once __DIR__ . '/common/footer.php'; ?>
