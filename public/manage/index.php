<?php
// Path: public/manage/index.php
// 機能: 共通認証のマイページ。利用可能な導線・準備中の機能を分け、小画面と明示権限に対応する。
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
$auth = jmrc_auth();
$identity = $auth->identity();
if (!$identity) {
    header('Location: /entry/login.php', true, 303);
    exit;
}
$config = jmrc_auth_config();
$db = jmrc_db();
$e = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

// サインイン中に承認された場合も、ページを開くたびに最新の状態を表示する。
$roleSummary=(new \Jmrc\Auth\StaffRoleService($db,($config['staff_role_requests_enabled']??false)===true))
    ->dashboard((int)$identity['id']);

// 導線の表示だけを判断する。年度の切替や受付日・資格・権限の業務判定は各遷移先が引き続き行う。
// shadowの年度しかない間は、会員登録・会計・会員証の導線を準備中として扱う。
$portalReady = (bool)$db->query("SELECT EXISTS(SELECT 1 FROM portal_years WHERE source_mode='portal')")->fetchColumn();
$scopeQuery = $db->prepare("SELECT DISTINCT scope_club_id FROM portal_user_role_grants WHERE user_id=? AND scope_type='club' AND scope_club_id IS NOT NULL");
$scopeQuery->execute([$identity['id']]);
$clubIds = $scopeQuery->fetchAll(PDO::FETCH_COLUMN);
// 旧entryのrole_idから管理権限を推定せず、既存のcanで承認・失効・期間を確認する。
$canForAnyClub = static function (string $permission) use ($auth, $clubIds): bool {
    if ($auth->can($permission)) { return true; }
    foreach ($clubIds as $clubId) {
        if ($auth->can($permission, (int)$clubId)) { return true; }
    }
    return false;
};
$groups = ['会員情報' => [
    ['title'=>'登録済み個人情報','url'=>'memberships.php?reuse=entry','description'=>'既存エントリーの本人情報と所属候補を確認します。申請受付は開始しません。','enabled'=>true],
    ['title'=>'個人会員の申請','url'=>'memberships.php','description'=>'個人会員の申請内容と状況を確認します。','enabled'=>$portalReady],
    ['title'=>'Generalデジタル会員証','url'=>'card.php','description'=>'会員証と現在の資格を確認します。','enabled'=>$portalReady],
    ['title'=>'ライセンス情報','url'=>'licenses.php','description'=>'JAFライセンスの登録・更新を行います。','enabled'=>($config['license_self_service_enabled']??false)===true],
    ['title'=>'スポーツ安全保険','url'=>'insurance.php','description'=>'加入希望の申請と確認用Excelを扱います。','enabled'=>($config['insurance_intents_enabled']??false)===true],
], '会費・クラブ' => [
    ['title'=>'クラブ登録の申請','url'=>'club-register.php','description'=>'新規入会・再加入・更新の受付状況と会費を確認できます。','enabled'=>true],
    ['title'=>'クラブ会費・承認','url'=>'club-finance.php','description'=>'事務局が請求を発行すると、振込先と金額を確認できます。入金や年度承認の状況もこちらで確認できます。','enabled'=>true],
    ['title'=>'会費・入金状況','url'=>'billing.php','description'=>'会費の請求・入金状況を確認します。','enabled'=>$portalReady],
], '事務局の設定' => []];
// 返金口座は事務局または対象の代表者だけに案内する。既存の受付や権限は変えない。
require_once dirname($authBootstrap).'/Club/ClubRefundAccount.php';
$refunds=(new \Jmrc\Club\ClubRefundAccount($db,$config['data_key']??null,($config['club_refund_amounts_enabled']??false)===true))->listing($identity['id']);
if ($refunds['office'] || $refunds['items'] || $refunds['pending']) {
    $groups['会費・クラブ'][] = ['title'=>'クラブの返金用口座','url'=>'club-refund.php',
        'description'=>$refunds['pending']?'クラブと返金額を確認して承認します。':($refunds['office']?'返金先を照合し、代表者に口座の確認を依頼します。振込が済んだら結果を記録します。':'事務局から届いた依頼を開き、返金先の口座を確認してください。'),'enabled'=>true];
}
// N75。明示的に閲覧を認めた代表だけに、現在の担当クラブの名簿を案内する。
if ($portalReady && $clubIds && $canForAnyClub('club.members.read')) {
    require_once dirname($authBootstrap).'/Profile/ClubMemberRoster.php';
    if (\Jmrc\Profile\ClubMemberRoster::clubs($db,(int)$identity['id'])) {
        $groups['会費・クラブ'][]=['title'=>'クラブの会員名簿','url'=>'club-members.php',
            'description'=>'所属を承認した方を確認し、CSVやExcelで保存できます。','enabled'=>true];
    }
}
if ($canForAnyClub('club.registration.write')) {
    $groups['会費・クラブ'][] = ['title'=>'正会員クラブの年度登録','url'=>'clubs.php','description'=>'担当クラブの年度登録・年会費を確認します。','enabled'=>$portalReady];
}
if ($canForAnyClub('temporary.approve')) {
    $groups['会費・クラブ'][] = ['title'=>'Temporaryの主催クラブ承認','url'=>'temporary-approve.php','description'=>'担当する主催クラブの申請を確認・承認します。','enabled'=>$portalReady];
}
if ($auth->can('billing.confirm')) {
    $groups['会費・クラブ'][] = ['title'=>'ゆうちょ銀行CSV・入金照合','url'=>'bank.php','description'=>'銀行CSVを取り込み、入金内容を照合します。','enabled'=>($config['yucho_import_enabled']??false)===true];
}
if ($auth->can('billing.accounts.manage')) {
    $groups['事務局の設定'][] = ['title'=>'入金先・決済URLの設定','url'=>'bank-settings.php','description'=>'用途別口座・ペイメントコアURL・CSV取込元を管理します。','enabled'=>($config['bank_master_enabled']??false)===true];
}
if ($auth->can('identifiers.migrate')) {
    $groups['事務局の設定'][] = ['title'=>'JAF照会用出力の確認','url'=>'license-export.php','description'=>'照会用CSVの項目を確認します。正式書式と対象範囲の確認までダウンロードは停止中です。','enabled'=>true];
}
if ($auth->can('profiles.correct')) {
    $groups['事務局の設定'][] = ['title'=>'予算・会計と追加資料の確認','url'=>'accounting-review.php','description'=>'年度予算・収支・残高・CSV・申請項目・通知文面を検証します。正式登録はしません。','enabled'=>true];
    $groups['事務局の設定'][] = ['title'=>'資料・日程・文面の下書き','url'=>'editor.php','description'=>'事務局だけでPDF・結果CSV・日程・メール文案を準備します。公開・送信は保留中です。','enabled'=>true];
    $groups['事務局の設定'][] = ['title'=>'運用開始前の確認','url'=>'preparation.php','description'=>'年度設定・クラブ請求・イベント接続・個人情報の保存先を読み取りで確認します。','enabled'=>true];
    $groups['事務局の設定'][] = ['title'=>'ユーザー・権限管理','url'=>'staff-roles.php','description'=>'担当者を検索し、役職の登録・解除を申請、承認します。受付停止中は確認のみです。','enabled'=>true];
    $groups['事務局の設定'][] = ['title'=>'会員情報の訂正・削除候補','url'=>'profile-correct.php','description'=>'氏名・生年月日の訂正と、削除候補の確認を行います。','enabled'=>($config['profile_corrections_enabled']??false)===true];
    // 付与済みの事務局権限で架空画面を説明する。情報公開など新たな実業務権限は付与しない。
    $groups['事務局の設定'][] = ['title'=>'機能の操作確認','url'=>'review.php','description'=>'架空データで登録・会計・公開情報の流れを確認します。受付は開始しません。','enabled'=>true];
    $groups['事務局の設定'][] = ['title'=>'旧HPの情報ページを確認','url'=>'information-preview.php','description'=>'お知らせ・資料・カレンダー・関連リンクの引継ぎ案を確認します。一般公開前の試作です。','enabled'=>true];
}
if (!$auth->can('profiles.correct') && ($config['staff_role_requests_enabled']??false)===true) {
    $groups['会員情報'][] = ['title'=>'ユーザー・権限管理','url'=>'staff-roles.php','description'=>'希望する役職を申請し、承認状況を確認します。','enabled'=>true];
}
$pending = [];
foreach ($groups as $items) {
    foreach ($items as $item) { if (!$item['enabled']) { $pending[] = $item; } }
}
$notice = $config['deployment_notice'] ?? null;
// クラブ受付を有効にした後は、初回導入時の定型文だけを差し替える。臨時のお知らせは残す。
if ($notice === '初回導入の確認中です。会員登録・保険・入金の受付は開始していません。'
    && \Jmrc\Club\ClubIntakePolicy::enabled($config)) {
    $notice = 'クラブを登録・更新する方は「会費・クラブ」の「クラブ登録の申請」を開いてください。'
        . ($portalReady ? '' : '個人会員の申請はまだ受け付けていません。');
}
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="ja">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>マイページ | JMRC近畿ポータル</title><script src="/manage/assets/input-normalization.js" defer></script>
  <link rel="stylesheet" href="/manage/assets/dashboard.css?v=20261216">
<link rel="stylesheet" href="/manage/assets/operation-help.css"><script src="/manage/assets/operation-help.js" defer></script></head>
<body>
<a class="skip-link" href="#main">本文へ移動</a>
<header class="portal-header">
  <div class="portal-container portal-header-inner">
    <a class="portal-brand" href="/manage/" aria-label="JMRC近畿ポータル マイページ">JMRC近畿ポータル</a>
    <form method="post" action="/manage/logout.php">
      <input type="hidden" name="_csrf" value="<?=$e($auth->csrfToken())?>">
      <button class="signout" type="submit">サインアウト</button>
    </form>
  </div>
</header>
<main id="main" class="portal-container" tabindex="-1">
  <h1>マイページ</h1>
  <p class="account"><span>サインイン中</span><span class="account-email"><?=$e($identity['email'])?></span>
    <a class="contact-link" href="#portal-contact">ポータルのお問い合わせ</a>
  </p>
  <?php if (is_string($notice) && $notice !== ''): ?>
    <p class="portal-notice" role="status"><?=$e($notice)?></p>
  <?php endif; ?>
  <?php if ($roleSummary['count']>0): ?>
    <p class="portal-notice" role="status">
      <strong>あなたの承認待ち　役職の申請 <?=$roleSummary['count']?>件</strong><br>
      <a href="/manage/staff-roles.php#staff-pending">申請内容を確認する</a>
    </p>
  <?php endif; ?>
  <?php foreach ($roleSummary['mine'] as $pending): ?>
    <p class="portal-notice" role="status">
      <strong><?=$e($pending['role'])?>の<?=$pending['operation']==='register'?'登録':'解除'?>は承認待ちです。</strong><br>
      <?php if($pending['operation']==='register'): ?>
        承認されるまで、この役職の業務は利用できません。再申請は不要です。承認後にマイページを開き直してください。
      <?php else: ?>
        承認されるまで、現在の権限は変わりません。
      <?php endif; ?>
      <a href="/manage/staff-roles.php">役職の申請状況を確認する</a>
    </p>
  <?php endforeach; ?>
  <?php if ($identity['role_id']!==4): ?>
  <section class="entry-panel" aria-labelledby="entry-heading">
    <div><h2 id="entry-heading">オンラインエントリー</h2><p>競技会の確認・申込は、既存のエントリー画面から行えます。</p>
      <p>マイページに戻るには、エントリー画面の左上にある「JMRC近畿WEB」を押してください。</p>
    </div>
    <a class="entry-link" href="<?=$e(\Jmrc\Auth\SharedAuth::entryEventsPath($identity['role_id']))?>">オンラインエントリーへ</a>
  </section>
  <?php elseif(!$roleSummary['mine']): ?>
  <p class="portal-notice">担当者用のアカウントです。「ユーザー・権限管理」で役職の承認状況を確認できます。</p>
  <?php endif; ?>
  <?php foreach ($groups as $heading => $items): $available = array_filter($items, static fn(array $item): bool => $item['enabled']); ?>
    <?php if ($available): ?>
      <section class="menu-section" aria-label="<?=$e($heading)?>">
        <h2><?=$e($heading)?></h2>
        <ul class="menu-list">
          <?php foreach ($available as $item): ?>
            <li><a class="menu-link" href="/manage/<?=$e($item['url'])?>"><span class="menu-title"><?=$e($item['title'])?></span><span class="menu-description"><?=$e($item['description'])?></span></a></li>
          <?php endforeach; ?>
        </ul>
      </section>
    <?php endif; ?>
  <?php endforeach; ?>
  <?php if ($pending): ?>
    <details class="pending-features">
      <summary>準備中の機能 <span class="pending-count"><?=count($pending)?>件</span></summary>
      <p class="pending-note">次の機能は利用開始前です。受付条件などの確認が終わるまでお待ちください。</p>
      <ul>
        <?php foreach ($pending as $item): ?>
          <li><span><?=$e($item['title'])?></span><span class="pending-badge">準備中</span></li>
        <?php endforeach; ?>
      </ul>
    </details>
  <?php endif; ?>
  <?php // D05-1の利用者向け窓口は認証後だけに表示する。本人情報はメールに転記しない。 ?>
  <section class="menu-section" id="portal-contact" aria-labelledby="contact-heading" tabindex="-1">
    <h2 id="contact-heading">ポータルのお問い合わせ</h2>
    <div class="entry-panel">
      <div>
        <p>クラブ登録や会費など、ポータルのご質問にはJMRC近畿事務局の抱（かかえ）が回答します。</p>
        <p>メールは24時間受け付けています。電話でのお問い合わせは受け付けていません。すでに担当者とつながっている方は、メッセンジャーやLINEも使えます。</p>
        <p>画面名と、どの操作で困ったかをお知らせください。パスワードや口座番号は書かないでください。</p>
      </div>
      <div class="account-email">
        <p>下のアドレスを押すとメール作成画面が開きます。開かない場合は宛先をコピーしてください。</p>
        <a class="contact-link" href="mailto:support@jmrc-kinki.com?subject=<?=rawurlencode('JMRC近畿ポータルへのお問い合わせ')?>">support@jmrc-kinki.com</a>
      </div>
    </div>
  </section>
</main>
<footer class="portal-footer"><div class="portal-container"><p><a href="http://jmrc-kinki.net/">JMRC近畿ホームページ</a></p><small>&copy; <?=gmdate('Y')?> JMRC近畿ポータル</small></div></footer>
</body>
</html>
