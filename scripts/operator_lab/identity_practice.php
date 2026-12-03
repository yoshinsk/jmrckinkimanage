<?php
// Path: scripts/operator_lab/identity_practice.php
// 機能: 専用検証サイトで同じJAF番号の3申請を案内する。入力補助と読取だけで申請・権限・入金は自動登録しない。
declare(strict_types=1);

/** 入力例は全て架空。共通の英数・空白整形を適用し、ローマ数字は保持する。 */
function operator_lab_identity_values(string $number,string $case,string $email):array
{
    $number=trim(\Jmrc\Input\TextInput::normalize($number));
    if(!preg_match('/^9[0-9]{4}$/D',$number)||!in_array($case,['A','B','C'],true)||!filter_var($email,FILTER_VALIDATE_EMAIL)){throw new InvalidArgumentException('練習用番号は9で始まる5桁、クラブはA・B・Cを指定してください');}
    $values=array_fill_keys(array_keys(\Jmrc\Club\ClubRegistrationData::LABELS),'練習');
    return array_replace($values,['year'=>'2027','club_name'=>'同じ番号の練習'.$case.($case==='B'?'Ⅲ':'Ⅰ').'（'.$number.'）','club_short'=>'TEST-'.$case.($case==='B'?'Ⅲ':'Ⅰ'),'region'=>'27','jaf_kind'=>$case==='B'?'affiliated':'official','membership_kind'=>'regular','registration_kind'=>'new','jaf_number'=>$number,'same_contact'=>'1','company'=>'','club_postcode'=>'0000000','rep_postcode'=>'0000000','rep_email'=>$email,'rep_phone'=>'0000000000','rep_mobile'=>'','contact_postcode'=>'','contact_email'=>'','candidate_ref'=>'','bank_details'=>'']);
}
if(PHP_SAPI==='cli'){return;}
// 本番ホストへ誤配置しても実行しない。共通認証・CSRFは通常の申請画面と同じ処理を使う。
if(($_SERVER['HTTP_HOST']??'')!=='portal-test.gymkinki.com'){http_response_code(404);exit;}
require __DIR__.'/manage/_bootstrap.php';
$auth=jmrc_auth();$user=$auth->requireIdentity();$db=jmrc_db();
if($db->query('SELECT DATABASE()')->fetchColumn()!=='jmrc_portal_operator_lab'){http_response_code(503);exit('検証用DBを確認してください');}
$input=$_GET['number']??'99963';
try{if(!is_string($input)){throw new InvalidArgumentException('練習用番号を入力してください');}$values=operator_lab_identity_values($input,'A',$user['email']);$number=$values['jaf_number'];}
catch(InvalidArgumentException $e){http_response_code(422);exit(htmlspecialchars($e->getMessage(),ENT_QUOTES,'UTF-8'));}
$service=new \Jmrc\Club\ClubIntakeService($db,jmrc_auth_config());$office=$service->isOffice($user['id']);
$own=array_values(array_filter($service->listing($user['id'],$office,2027),static fn($r)=>$r['data']['jaf_number']===$number));
$s=$db->prepare('SELECT cy.club_id,cy.display_code,cy.name_full FROM portal_club_years cy JOIN portal_clubs c ON c.id=cy.club_id WHERE cy.year=2027 AND c.fixed_code=? ORDER BY cy.display_code');$s->execute([$number]);$linked=$s->fetchAll(PDO::FETCH_ASSOC);
$e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');$csrf=$auth->csrfToken();
header('Content-Type: text/html; charset=utf-8');
?><!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>同じJAF番号の登録を試す</title><link rel="stylesheet" href="/lab.css"><script src="/manage/assets/input-normalization.js" defer></script></head><body class="operator-guide"><main>
<h1>同じJAF番号の登録を試す</h1>
<p>この練習は、申請と事務局の照合までです。請求・振込・年度承認は行いません。本番の受付開始や権限付与とは関係ありません。</p>
<p><a href="/">役の確認とサインイン方法へ戻る</a> ／ <a href="/manage/">マイページとサインアウト</a></p>
<section><h2 id="number-title">3クラブに共通で使う練習用番号</h2>
<form method="get" action="/identity-practice.php" aria-labelledby="number-title"><label for="practice-number">練習用番号（9で始まる5桁・必須）</label><input id="practice-number" name="number" type="text" inputmode="numeric" pattern="9[0-9]{4}" maxlength="5" value="<?=$e($number)?>" required aria-describedby="number-help"><p id="number-help">初めては99963のままで進めます。以前の練習がある場合はその申請を開き直します。最初から試す場合だけ、99964など未使用の番号に変えます。A・B・Cには全て同じ番号を使ってください。</p><button type="submit">この番号の手順と結果を表示する</button></form></section>
<section><h2>操作の順番</h2><ol>
<li>クラブ役でサインインします。下の「Aの入力済みフォームを開く」を押すと、架空の入力例が入った申請画面が開きます。内容を確認して「申請を提出する」を押し、申請番号をメモします。B、Cも同じ順に提出します。</li>
<li>マイページでサインアウトし、事務局役でサインインします。<a href="/manage/club-register.php?all=1">事務局の申請一覧</a>からメモしたAを開きます。新規なので既存クラブは選ばず、固定5桁を<?=$e($number)?>にして照合チェックを付け、「照合結果を年度登録へ接続する」を押します。</li>
<li>Bも同様に照合します。Aと同じ5桁でも、Aは公認、Bは加盟なので年度の6桁は異なり、両方を登録できます。このページへ戻ると別々の内部IDを確認できます。</li>
<li>Cを照合すると「この年度の6桁クラブコードは登録済みです」と表示されます。今回はこの表示が正しい結果です。Cを申請一覧から開き直し、「新規・再加入：事務局の確認待ち」のままであることを確認します。番号を変更して通そうとしないでください。</li>
<li>共有シートの追加手順9～12のF列へ結果、G列へ3つの申請番号と気づいた点、H列へ確認者名・日付を記入します。</li>
</ol></section>
<?php foreach(['A','B','C'] as $case):$preset=operator_lab_identity_values($number,$case,$user['email']);$code=($case==='B'?'2':'1').$number;?>
<section><h2 id="case-<?=$case?>"><?=$case?>：<?=$case==='C'?'6桁重複を確認するクラブ':'別々に登録するクラブ'?></h2><p>名称：<?=$e($preset['club_name'])?> ／ 登録方法：新規 ／ JAF番号：<?=$e($number)?> ／ 格式：<?=$case==='B'?'加盟クラブ':'公認クラブ'?> ／ 会員区分：正会員</p><p>照合後の6桁：<strong><?=$e($code)?></strong>。<?=$case==='C'?'Aと同じ6桁なので接続を止め、Cの申請は確認待ちに残ります。':'もう一方と異なる6桁なので、別の内部IDで接続します。'?></p>
<?php if(in_array((int)$user['id'],[2,3],true)):?><form method="post" action="/manage/club-register.php" aria-labelledby="case-<?=$case?>">
<input type="hidden" name="_csrf" value="<?=$e($csrf)?>"><input type="hidden" name="action" value="quote"><?php foreach($preset as $name=>$value):?><input type="hidden" name="<?=$e($name)?>" value="<?=$e($value)?>"><?php endforeach;?><button type="submit"><?=$case?>の入力済みフォームを開く</button></form><p>このボタンだけでは申請しません。次の画面で「申請を提出する」を押したときに保存します。</p><?php else:?><p>申請を作るときは、マイページでサインアウトし、クラブ役へ切り替えてください。</p><?php endif;?></section>
<?php endforeach;?>
<section id="identity-results"><h2>この番号の登録結果</h2><p>内部IDはシステム内でクラブを区別する番号です。JAF番号と同じにする必要はありません。</p>
<?php if(!$linked):?><p>年度登録へ接続されたクラブはまだありません。事務局役でAとBを照合してください。</p><?php endif;?>
<?php foreach($linked as $r):?><p class="identity-linked">名称：<?=$e($r['name_full'])?> ／ 6桁：<strong><?=$e($r['display_code'])?></strong> ／ 内部ID：<strong><?=$e($r['club_id'])?></strong></p><?php endforeach;?>
<h3>申請の状況</h3><?php if(!$own):?><p>表示できる申請はまだありません。クラブ役でA・B・Cを提出してください。</p><?php endif;?>
<?php foreach($own as $r):?><p class="identity-intake"><a href="/manage/club-register.php?id=<?=$e($r['id'])?>">申請<?=$e($r['id'])?>：<?=$e($r['data']['club_name'])?></a> ／ <?= $e(\Jmrc\Club\ClubIntakeService::LIST_STATES[$r['review_state']]??$r['review_state'])?></p><?php endforeach;?></section>
</main></body></html>
