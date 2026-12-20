<?php
// Path: public/manage/preparation.php
// 機能: 事務局向けの運用開始前確認。実DBを参照するが、GETによる確認のみで設定・業務記録を更新しない。
declare(strict_types=1);
require_once __DIR__.'/_bootstrap.php';require_once __DIR__.'/_card-public.php';
$actor=jmrc_auth()->requireIdentity()['id'];
$service=new \Jmrc\Operations\PreparationService(jmrc_db(),jmrc_auth_config());$service->access($actor);
if ($_SERVER['REQUEST_METHOD']!=='GET') { header('Allow: GET');http_response_code(405);exit('この画面は確認専用です'); }
$integer=static function(string $key):int { $v=filter_var($_GET[$key]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if (!$v) { throw new \Jmrc\Auth\HttpFailure(422,'確認する番号を入力してください'); }return $v; };
$section=$_GET['section']??'overview';
if (!is_string($section) || !in_array($section,['overview','member_opening','club_opening','club','event','privacy','membership'],true)) { throw new \Jmrc\Auth\HttpFailure(422,'確認する項目を選択してください'); }
$data=null;
if ($section==='overview') { $data=$service->overview($actor); }
elseif($section==='member_opening'){$data=$service->memberOpening($actor);}
elseif($section==='club_opening'){$data=$service->clubOpening($actor,isset($_GET['year'])?$integer('year'):2027);}
elseif (isset($_GET['id'])) {
    $id=$integer('id');
    if ($section==='club') {
        foreach (['category','membership','registration'] as $key) { if (!is_string($_GET[$key]??null)) { throw new \Jmrc\Auth\HttpFailure(422,'料金の条件を選択してください'); } }
        $data=$service->clubPlan($actor,$id,2027,$_GET['category'],$_GET['membership'],$_GET['registration']);
    } elseif ($section==='event') { $data=$service->eventPlan($actor,$id); }
    elseif ($section==='privacy') { $data=$service->personalDataInventory($actor,$id); }
    else { $data=$service->latestMembership($actor,$id); }
}
if (($_GET['format']??null)==='json') { header('Content-Type: application/json; charset=utf-8');echo json_encode(['section'=>$section,'data'=>$data],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);exit; }
$e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
$labels=['overview'=>'年度・入金先の設定','member_opening'=>'個人会員の受付準備','club_opening'=>'クラブ受付の日程・手順','club'=>'クラブ請求の事前確認','event'=>'既存イベントとの接続','privacy'=>'個人情報の保存先','membership'=>'照会時点の個人会員資格'];
require_once __DIR__.'/_office-layout.php';jmrc_office_header('運用開始前の確認');
?>
<p class="office-readonly" role="status">確認専用です。この画面では受付開始、請求発行、入金、資格変更、個人情報の削除を行いません。</p>
<p class="office-intro">現在の登録・設定から、準備状況を確認します。機能の操作確認にある架空データとは別です。未確定の条件は保留として表示します。</p>
<nav class="office-actions" aria-label="確認する項目"><?php foreach ($labels as $key=>$label): ?><a class="office-button secondary" href="?section=<?=$e($key)?>"><?=$e($label)?></a><?php endforeach; ?><a class="office-button secondary" href="staff-roles.php">役職の申請・承認</a></nav>
<section class="office-panel"><h2><?=$e($labels[$section])?></h2>
<?php if (!in_array($section,['overview','member_opening','club_opening'],true)): ?>
<form method="get" class="office-form"><input type="hidden" name="section" value="<?=$e($section)?>">
<div class="office-field"><label for="target-id"><?=$section==='club'?'ポータルのクラブID':($section==='event'?'既存エントリーのイベントID':'共通ユーザーID')?></label><input id="target-id" name="id" type="number" min="1" required value="<?=$e($_GET['id']??'')?>"></div>
<?php if ($section==='club'): ?>
<p class="office-wide">2027年度の確認です。下の区分は今回の計算用で、実在クラブの正式な区分や新規・再加入を確定しません。</p>
<?php foreach (['category'=>['会費区分',\Jmrc\Club\ClubFeePolicy::CATEGORIES],'membership'=>['計算する会員区分',['regular'=>'正会員','supporting'=>'賛助会員']],'registration'=>['計算する登録方法',\Jmrc\Club\ClubRegistrationData::REGISTRATION_CHOICES]] as $key=>[$label,$options]): ?><div class="office-field"><label for="<?=$e($key)?>"><?=$e($label)?></label><select id="<?=$e($key)?>" name="<?=$e($key)?>" required><option value="">選択してください</option><?php foreach ($options as $value=>$text): ?><option value="<?=$e($value)?>" <?=($_GET[$key]??null)===$value?'selected':''?>><?=$e($text)?></option><?php endforeach; ?></select></div><?php endforeach; ?>
<?php endif; ?><div class="office-submit"><button class="office-button" type="submit">現在の状態を確認する</button></div></form>
<?php endif; ?>
<?php if ($data && $section==='overview'): ?>
<p>確認日時：<?=$e($data['checked_at'])?></p><h3>年度の参照先</h3>
<?php foreach ($data['years'] as $year): ?><p><?=$e($year['year'])?>年度：<?=$e(['shadow'=>'個人会費・年度資格の正本は未切替','legacy'=>'既存エントリーを参照','portal'=>'ポータルを参照'][$year['source_mode']])?></p><?php endforeach; ?>
<?php if (!$data['years']): ?><p>年度設定はありません。</p><?php endif; ?>
<h3>機能の受付設定</h3><dl class="office-definition"><?php foreach (['club_intake_enabled'=>'クラブ登録','license_self_service_enabled'=>'ライセンス本人更新','insurance_intents_enabled'=>'保険加入の意思受付','yucho_import_enabled'=>'銀行CSV取込','staff_role_requests_enabled'=>'役職の申請受付'] as $key=>$label): ?><dt><?=$e($label)?></dt><dd><?=$data['flags'][$key]?'設定あり（利用条件は各画面で確認）':'保留中'?></dd><?php endforeach; ?></dl>
<p><a href="editor.php">資料・日程・文面の下書きを準備する</a></p><h3>登録済みの件数</h3><dl class="office-definition"><?php foreach (['clubs'=>'クラブ','club_years'=>'クラブ年度登録','event_links'=>'既存イベントとの対応','organizer_links'=>'主催者との対応','invoices'=>'請求','payments'=>'入金','bank_review'=>'手動確認待ちの銀行明細'] as $key=>$label): ?><dt><?=$e($label)?></dt><dd><?=$e($data['counts'][$key])?>件</dd><?php endforeach; ?></dl>
<h3>用途別口座・決済URL・CSV取込元</h3><p>口座番号やURLそのものは表示しません。設定内容は「入金先・決済URLの設定」で確認してください。</p>
<?php if (!$data['accounts']): ?><p>入金先口座は未登録です。</p><?php endif; ?>
<?php foreach ($data['accounts'] as $account): ?><article class="office-history"><h3>口座設定 #<?=$e($account['id'])?> / <?=$e($account['purpose_code'])?></h3><p>年度：<?=$e($account['year']??'共通')?> / 設定：<?=$account['enabled']?'有効':'無効'?></p><p>決済URL：<?=$account['has_payment_url']?'登録あり':'未登録'?> / CSV取込元：<?=$account['source_id']===null?'未対応':'#'.$e($account['source_id']).($account['source_enabled']?' 有効':' 無効')?></p><p>有効期間：<?=$e($account['valid_from']??'開始指定なし')?> ～ <?=$e($account['valid_until']??'終了指定なし')?>（UTC）</p></article><?php endforeach; ?>
<?php if ($data['accounts_truncated']): ?><p>口座設定は先頭200件を表示しています。</p><?php endif; ?>
<p>「クラブ受付の日程・手順」で、新規入会・再加入と更新の受付状況を確認できます。</p>
<?php elseif ($data && $section==='member_opening'): ?>
<h3>2027年度の個人会員（General）</h3>
<p role="status" class="office-readonly"><?=$data['form_open']?'本人申請の受付期間中です。':'現在、本人申請は受け付けていません。'?></p>
<dl class="office-definition">
<dt>本人受付の開始日時（日本時間）</dt><dd><?=$e($data['scheduled_jst'])?>。<?=$data['dates_match']?'予定どおりです。':'開始日時と年度の期間を確認してください。'?></dd>
<dt>年度資格の判定</dt><dd><?=$data['portal_source']?'ポータルに切替済み':'切替前です。日時の設定だけでは受付は始まりません。'?></dd>
<dt>ライセンスの本人登録</dt><dd><?=$data['license_enabled']?'登録できます。':'停止中です。新規の方が発行日を登録できません。'?></dd>
<dt>選択できるクラブ</dt><dd><?=$e($data['eligible_clubs'])?>件。年度承認済みで、停止していないクラブを数えています。</dd>
<dt>既存エントリーの個人会費</dt><dd><?=$e($data['legacy_fee_count'])?>件。<?=$data['legacy_fee_count']?'支払い状況を照合してください。同じ人に重ねて請求しないでください。':'照合対象の明細はありません。'?></dd>
</dl>
<h3>会費と振込先</h3><p><?=$e($data['check_jst'])?>（日本時間）に有効な設定を確認しています。</p>
<dl class="office-definition">
<dt>年会費</dt><dd><?=$data['fee_ready']?'年額2,000円です。':'設定は'.$e($data['fee_count']).'件です。年額2,000円の設定が1件だけになるよう確認してください。'?></dd>
<dt>個人会費の振込先</dt><dd><?=$data['bank_ready']?'1件の振込案内を読み取れました。':'口座の設定は'.$e($data['bank_count']).'件です。口座の重複や未登録、案内の内容を確認してください。'?></dd>
</dl>
<p>この画面で設定を確認しても、受付は始まりません。本人申請から入金、会員証の表示まで試した後、運営側が開始を決めます。</p>
<?php elseif ($data && $section==='club_opening'):
$dateText=static fn($value)=>$value?(new DateTimeImmutable($value))->format('Y/m/d H:i:s').'（日本時間）':'未設定'; ?>
<?php // 練習用の認証情報を含めず、確認先だけを固定のHTTPSリンクで案内する。 ?>
<h3>クラブ手続きを練習する</h3>
<p>本番に架空の申請・請求・入金を作らず、専用の検証サイトで試してください。入口の認証情報は技術担当から別途受け取ります。本番のアカウントは使いません。</p>
<nav class="office-actions" aria-label="クラブ操作練習の確認先">
<a class="office-button secondary" href="https://portal-test.gymkinki.com/" target="_blank" rel="noopener noreferrer">検証サイトを開く（別タブ）</a>
<a class="office-button secondary" href="https://docs.google.com/spreadsheets/d/1z0WuTupTRBSXgzMNBRjosTNgOi13HyVPYtn1knIsato/edit#gid=202611262" target="_blank" rel="noopener noreferrer">操作手順・確認結果を開く（別タブ）</a>
<a class="office-button secondary" href="https://docs.google.com/spreadsheets/d/1z0WuTupTRBSXgzMNBRjosTNgOi13HyVPYtn1knIsato/edit#gid=202611261" target="_blank" rel="noopener noreferrer">残る確認事項へ回答する（別タブ）</a>
</nav>
<ol><li>検証サイトの操作手順を開き、クラブ役・事務局役・承認者役を順番に使って8手順を試します。事務局役が照合・請求・入金記録、承認者役が満額の確認・年度承認を担当します。役を替えるたびにサインアウトします。</li><li>共有表の「クラブ操作確認_20261126」で、F列に結果、G列に気づいたこと、H列に確認者・日付を記入してください。途中まででも構いません。認証情報は書かないでください。</li><li>練習データは共用です。1人ずつ操作し、検証サイトのタブは1枚だけにします。最初からやり直す場合は、他の方の練習終了後に技術担当へ初期化を依頼してください。</li></ol>
<p class="office-readonly">練習をしても、本番の受付設定や担当者の権限は変わりません。</p>
<form method="get" action="/manage/preparation.php" class="office-form" aria-label="クラブ受付の日程確認"><input type="hidden" name="section" value="club_opening"><div class="office-field"><label for="opening-year">確認する年度（必須）</label><input id="opening-year" name="year" type="number" min="1" required value="<?=$e($data['year'])?>"></div><div class="office-submit"><button type="submit" class="office-button secondary">日程を確認する</button></div></form>
<p>確認日時：<time datetime="<?=$e($data['checked_at'])?>"><?=$e($dateText($data['checked_at']))?></time></p>
<dl class="office-definition"><dt>新規入会・再加入の開始（この時刻を含む）</dt><dd><?php if($data['opens_at_jst']):?><time datetime="<?=$e($data['opens_at_jst'])?>"><?=$e($dateText($data['opens_at_jst']))?></time><?php else:?>未設定<?php endif;?></dd><dt>申請の締切（この秒まで）</dt><dd><?=$e($dateText($data['last_submission_jst']))?></dd><dt>受付終了の境界（この時刻から提出不可）</dt><dd><?=$e($dateText($data['closes_at_exclusive_jst']))?></dd><dt>日程上の状態</dt><dd><?=$e(['unconfigured'=>'日程の確認が必要','not_open'=>'開始前','open'=>'受付期間内','closed'=>'締切後'][$data['period_state']])?></dd><dt>更新受付の開始</dt><dd><?=$data['renewal_opens_at_jst']?$e($dateText($data['renewal_opens_at_jst'])):'設定待ち（更新は提出できません）'?></dd><dt>更新の受付状況</dt><dd><?=$data['renewal_submission_open']?'受付中':'提出できません'?></dd><dt>クラブ受付の設定</dt><dd><?=$data['intake_enabled']?'設定あり':'保留中'?></dd><dt>新規入会・再加入の受付状況</dt><dd><?=$data['new_submission_open']?'受付中':'提出できません'?></dd><dt>年度の正本</dt><dd><?=$e(['shadow'=>'個人会費・年度資格は未切替','portal'=>'ポータルを参照','legacy'=>'既存エントリーを参照'][$data['source_mode']])?>。クラブ受付の設定とは別です。</dd><dt>有効な年度料金</dt><dd><?=$e($data['enabled_fee_profiles'])?>区分</dd><dt>有効期間内のクラブ振込先設定</dt><dd><?=$e($data['eligible_bank_settings'])?>件。振込先は「入金先・決済URLの設定」で確認してください。</dd><dt>この年度の提出済み申請</dt><dd><?=$e($data['intakes'])?>件</dd></dl>
<?php // N28の方針と実際の受付期限を区別し、延長後には設定前の注意を残さない。 ?>
<?php if($data['year']===2027 && $data['last_submission_jst'] && substr($data['last_submission_jst'],0,10)<'2027-12-31'):?>
<p class="office-readonly">新規申請は2027年12月31日まで受け付ける方針です。現在の設定では<?=$e($dateText($data['last_submission_jst']))?>までしか提出できません。延長後の受付を案内する前に、技術担当に設定の確認を依頼してください。</p>
<?php endif;?>
<p class="office-readonly">この画面から受付を開始できません。個人会員の受付と年度資格の参照先は、クラブの受付とは別に管理します。</p>
<h3>手続きを進められる担当者がいるか</h3>
<p>「確認時点」は現在の人数、「設定された開始日時」は新規入会・再加入の開始時点で権限を持つ人数です。更新の受付が始まったら、もう一度「確認時点」の人数を確認してください。</p>
<?php foreach($data['staff_readiness']['items'] as $item):?><article class="office-history"><h4><?=$e($item['label'])?></h4><dl class="office-definition"><dt>確認時点</dt><dd><?=$e($item['current_count'])?>人<?=$item['current_count']===0?'（不足）':''?></dd><dt>設定された開始日時</dt><dd><?=$item['at_opening_count']===null?'日程未設定':$e($item['at_opening_count']).'人'.($item['at_opening_count']===0?'（不足）':'')?></dd></dl></article><?php endforeach;?>
<p><?=$data['staff_readiness']['all_duties_available']?'確認時点では4つの操作すべてに担当できる人がいます。':'担当者が不足する操作があります。N23で担当者の決定状況を確認し、技術担当へ不足する操作名を伝えてください。権限付与は別途承認が必要です。'?></p>
<p>申請者本人以外の承認者がいない提出済み申請：<?=$e($data['staff_readiness']['submitted_without_other_approver'])?>件。兼任は可能ですが、自分が申請したクラブの年度承認はできません。該当する場合は別の承認者が必要です。この件数は入金・照合の完了状況を判定するものではありません。</p>
<p class="office-readonly">人数がそろっても、担当者による操作確認と運営の開始承認は別途必要です。氏名やログイン情報はここには表示せず、この確認で権限を付与することもありません。</p>
<h3>料金表に不足や金額違いがないか</h3>
<p>年会費と新規入会金を、確定済みの区分ごとに照合します。前年度登録がある更新の入会金は0円、前年度登録がない再加入は新規扱いで10,000円です。関連団体・企業の入会金免除は維持します。料金表の件数だけでは準備完了になりません。</p>
<?php if(!$data['fee_readiness']['supported']):?><p>この年度の確定料金は照合できません。2027年度以外の金額は補いません。</p>
<?php else:?><p role="status"><?=$data['fee_readiness']['ready']?'料金13区分は確定金額と一致しています。':'料金表に確認が必要な区分があります。技術担当へ以下の区分名と状態を伝えてください。'?></p>
<?php foreach($data['fee_readiness']['items'] as $item):?><article class="office-history"><h4><?=$e($item['label'])?>：<?=$e(['ready'=>'一致','missing'=>'未登録','disabled'=>'無効','mismatch'=>'金額違い'][$item['state']])?></h4><p>確定額：年会費 <?=number_format($item['expected_annual_yen'])?>円・新規入会金 <?=number_format($item['expected_joining_yen'])?>円。</p><p>登録額：<?=$item['annual_yen']===null?'未登録':'年会費 '.number_format($item['annual_yen']).'円・新規入会金 '.number_format($item['joining_yen']).'円'?>。</p></article><?php endforeach;?><?php endif;?>
<h3>振込先が使える期間か</h3>
<p>現在の有効な設定は <?=$e($data['eligible_bank_settings'])?>件、システムに設定された開始日時では <?=$data['bank_at_opening']===null?'日程未設定':$e($data['bank_at_opening']).'件'?>です。0件は未設定または期間外、2件以上は重複の確認が必要です。1件でも口座内容の確認・復号確認・運営の適用承認は別途必要です。予定日時は正式な開始承認ではありません。</p>
<h3>運営側にお願いする準備</h3><ol><li>検証サイトで8手順を試し、共有表のD04と「クラブ操作確認_20261126」へ結果を記入します。分からない手順は画面名と止まったところを記入してください。</li><li>D01の振込先とD05の問い合わせ先は回答済みです。案内に誤りがある場合だけ、修正箇所を記入します。</li><li>N23で初期承認者の指定を受けました。指定だけで権限は付きません。N24の2クラブは回答が来るまで自動結合しません。</li><?php if($data['year']===2027):?><li>2027年度の新規入会・再加入は2026年12月10日に受付を開始しました。更新の開始日時は12月15日00:00（日本時間）です。現在提出できる申請は、上の「受付状況」で確認してください。</li><?php endif;?></ol>
<p>シリーズポイントのクラブ登録期限は、12月9日の運営委員会でA案に決定しました。開幕戦の申込開始日の前日23:59までに、正会員クラブの年度承認と会費の満額入金確認を完了します。開催日の前日ではありません。後日の救済はなく、対象外でもエントリー受付は止めず注意表示だけにします。現在の正本設定と既存エントリーは変更していません。</p>
<h3>事務局が確認する順番</h3><ol><li>事務局・運営委員・承認者・クラブ本人の担当を確認し、各自の既存アカウントでサインインできることを確かめます。</li><li>この画面で年度と登録方法ごとの受付状況、締切を確認します。支払いは銀行振込です。事務局が銀行明細を見て入金を記録します。</li><li>「クラブ登録の申請」で提出内容・更新候補・JAF番号と区分を照合します。誤りは理由付きで差し戻し、本人の訂正再申請を待ちます。</li><li>照合後は「クラブ会費・承認」で請求・銀行明細の入金日と金額・残額を確認します。入金記録後は承認者が満額を確認し、年度登録を承認します。</li><li>誤入金の訂正では元の充当と理由を残し、資格を再確認します。実返金や別クラブへの振替は行いません。</li></ol>
<p>更新料金は3月31日（日本時間）までの満額確認で判定し、期限後の追加入会金と既存請求を重複させない処理を実装済みです。事務局による差し戻しは締切前後とも可能です。L09により、未確認・差し戻し中がないことを確認し、事務局が年度全体の訂正再申請を終了する方式とします。「クラブ登録の申請」の事務局一覧から操作します。終了は新規提出の締切後だけで、年度承認・入金確認を終了する操作とは別です。事務局は理由を記録して訂正受付だけを再開できます。入金・年度承認の終了条件は運営回答待ちです。</p>
<p>手動入力・入金確認の方式と、受領した口座をクラブ・個人会費に使う用途は了承済みです。2027年度への適用はD01で了承済みです。実口座の登録状況と案内文は「入金先・決済URLの設定」で確認してください。問い合わせ窓口は事務局、責任者は運営委員長です。当面の窓口は抱（かかえ）様、メールは <a href="mailto:support@jmrc-kinki.com">support@jmrc-kinki.com</a> です。メール・メッセージは24時間受付、電話連絡は不可です。メッセンジャー・LINEは既につながりがある場合に利用します。</p>
<p>事務局長の2027年1月1日～12月31日の任期と、運営委員会の決定後に担当者情報を受領する予定です。承認者候補は事務局長・運営委員長・副運営委員長2名の4職位で、当面の最上位担当者の指定は受領済みですが、2027年度の担当者・会計承認の指名は決定待ちです。既存アカウントの照合と権限付与は別で、今回は付与しません。2027年度の正会員団体は区分5・6・8が年会費20,000円です。区分7は加盟対象外、賛助登録団体の年会費も20,000円です。新規入会金10,000円、前年度登録のある更新は3月31日までに満額確認が済めば0円、前年登録なしの再加入は10,000円です。関連団体・企業は入会金が免除されます。</p>
<h3>二重送信・エラー・障害が起きたとき</h3><ol><li>送信中に反応が止まった場合は、再入力する前に同じアカウントの申請一覧を確認します。申請があれば、その申請番号を事務局へ伝えます。</li><li>「別の更新」「処理キーの重複」が出た場合は、一覧から最新の内容を読み直します。新しい申請を何件も作らないでください。</li><li>他人の申請を開けない場合は、共有IDを使わず本人・担当クラブ・職務権限を確認します。事務局の判断で差し戻し・照合を行います。</li><li>障害時は発生時刻・画面名・申請番号・操作の順番を記録し、技術担当へ連絡します。パスワード・口座番号を問い合わせへ貼り付けません。</li><li>復元は技術担当が非公開バックアップと変更前後のハッシュを確認して限定実行します。事務局の判断でDB全体を上書きしたり、既存エントリー・ダート受付を停止したりしません。</li></ol>
<nav class="office-actions" aria-label="クラブ運用の確認先"><a class="office-button secondary" href="club-register.php?all=1">クラブ登録の申請</a><a class="office-button secondary" href="club-finance.php">クラブ会費・承認</a><a class="office-button secondary" href="bank-settings.php">入金先・決済URLの設定</a></nav>
<?php elseif ($data && $section==='club'): ?>
<dl class="office-definition"><?php foreach ($data['lines'] as $line): ?><dt><?=$e($line['label'])?></dt><dd><?=number_format($line['amount_yen'])?>円</dd><?php endforeach; ?><dt>合計</dt><dd><?=number_format($data['quote']['total_yen'])?>円</dd></dl>
<p>今回の条件のコード先頭：<?=$e($data['quote']['code_prefix'])?>。正会員の登録団体も6のため、コードだけで会員区分を決めません。</p>
<p>過年度の登録：<?=count($data['prior_years'])?>件。当年度の登録：<?=$data['current']?'あり':'なし'?>。</p>
<?php if ($data['current'] && $data['current']['invoice_id']!==null): ?><p>発行済み請求 #<?=$e($data['current']['invoice_id'])?>：<?=number_format((int)$data['current']['amount_yen'])?>円。確認用計算との金額：<?=$data['existing_invoice_amount_matches']?'一致':'不一致（要確認）'?>。請求は変更しません。</p><?php endif; ?>
<p class="office-readonly">請求は発行できません。先頭桁は賛助6、正会員は区分別です。実在クラブの正会員・賛助区分と新規・再加入の履歴確認が必要です。ポータルの履歴が0件でも、新規とは判断しません。</p>
<?php elseif ($data && $section==='event'): ?>
<dl class="office-definition"><dt>開催日</dt><dd><?=$e($data['event_date'])?></dd><dt>申込締切日</dt><dd><?=$e($data['entry_end_date'])?></dd><dt>照会開始</dt><dd><?=$e($data['lookup_from'])?></dd><dt>照会終了境界（この時刻は対象外）</dt><dd><?=$e($data['lookup_until_exclusive'])?></dd><dt>現在の期間判定</dt><dd><?=$e(['open'=>'照会期間内','not_open'=>'開始前','expired'=>'終了後','unconfirmed'=>'対応確認待ち'][$data['window']])?></dd></dl>
<p>翌年イベントを前年中に受け付けない設定：<?=$data['entry_year_policy_ok']?'開催年と受付開始年が一致':'要確認（既存受付は変更しません）'?></p><p><?=$e($data['reason'])?></p><p>主催者への資格表示は照会時点、ポイント対象資格は申込時点です。申込時の記録がない過去分を、現在の資格で埋め直しません。</p>
<?php elseif ($data && $section==='privacy'): ?>
<p><?=$e($data['retained'])?></p><p>以下は保存先の棚卸しです。削除対象者の確定や、削除実行ではありません。</p>
<?php foreach ($data['items'] as $item): ?><article class="office-history"><h3><?=$e($item['label'])?>：<?=$e($item['count'])?>件</h3><p><?=$e(['candidate'=>'ポータル個人情報の削除対象候補','review'=>'履歴・複製の扱いを確認する記録','keep'=>'保持する記録'][$item['scope']])?></p></article><?php endforeach; ?><p><?=$e($data['external_copies'])?></p>
<?php elseif ($data && $section==='membership'): ?>
<p>確認日時：<?=$e($data['checked_at'])?></p><p>照会時点の個人会員資格：<?=$data['member_active']===null?'確認できません（年度未切替等）':($data['member_active']?'有効':'有効な資格なし')?></p><p><?=$e($data['regular_club_reason'])?></p><p>過去のポイントは再計算せず、エントリーの受理も変更しません。</p>
<?php endif; ?></section><?php jmrc_office_footer(); ?>
