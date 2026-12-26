<?php
// Path: tests/club/club_operations_http.php
// 機能: C5～C6の振込案内・実入金日・入金訂正・年度承認と、旧クラブ/個人情報の本人限定再利用を架空データで検証する。
declare(strict_types=1);
(function()use($db):void{
    $cfg=require '/srv/private/auth.config.php';$ops=new \Jmrc\Club\ClubOperations($db,$cfg);$entry=new \Jmrc\Profile\EntryProfile($db);
    $saved=$db->query('SELECT source_mode,club_open_at,club_close_at FROM portal_years WHERE year=2027')->fetch(PDO::FETCH_ASSOC);
    $db->exec("UPDATE portal_years SET source_mode='shadow',club_open_at=UTC_TIMESTAMP()-INTERVAL 1 DAY,club_close_at=UTC_TIMESTAMP()+INTERVAL 40 DAY WHERE year=2027");
    $db->exec("INSERT INTO users(id,role_id,email,email_verified,password_hash) VALUES(90071,3,'u90071@example.invalid',1,".$db->quote(password_hash('lab-password-only',PASSWORD_DEFAULT)).");INSERT INTO portal_account_controls(user_id) VALUES(90071);
      INSERT INTO entrants(user_id,last_name,first_name,last_kana,first_kana,entry_name,postcode,address,phone,contact_mobile,birthday,license_no,license_expiry,jaf_license_no,jaf_license_type,club_abbrev,club_code) VALUES(90071,'旧姓','既存ＡⅠ','キュウセイ','キソン','競技Ａ　Ⅲ','0000000','架空既存住所Ａ','0000000','0000000','1990-01-02','LAB-DRIVER-NEVER-REUSE','2030-12-31','1234599999','国内Ｂ','旧所属Ⅲ','199972');
      INSERT INTO portal_profiles(user_id,last_name,first_name,birthday) VALUES(90071,'訂正後姓','本人Ⅲ','1991-02-03');");
    $db->exec("INSERT INTO users(id,role_id,email,email_verified,password_hash) SELECT 90072,role_id,'u90072@example.invalid',email_verified,password_hash FROM users WHERE id=90071;INSERT INTO portal_account_controls(user_id) VALUES(90072);
      INSERT INTO entrants(user_id,last_name,first_name,last_kana,first_kana,entry_name,postcode,address,phone,contact_mobile,birthday,license_no,license_expiry,jaf_license_no,jaf_license_type,club_abbrev,club_code) SELECT 90072,last_name,first_name,last_kana,first_kana,entry_name,postcode,address,phone,contact_mobile,birthday,license_no,license_expiry,jaf_license_no,jaf_license_type,club_abbrev,club_code FROM entrants WHERE user_id=90071");
    $legacy=$db->query('CHECKSUM TABLE users,entrants,clubs,jmrc_entries,jmrc_entry_fees,jmrc_events,jmrc_annual_memberships')->fetchAll(PDO::FETCH_ASSOC);
    $clubUser=new Browser();$clubUser->login(2);$person=new Browser();$person->login(90071);$office=new Browser();$office->login(7);$finance=new Browser();$finance->login(13);$other=new Browser();$other->login(8);$anon=new Browser();
    check('既存CLUBアカウントはentryとportalで同じ本人',identity($clubUser,'entry')['uid']===2&&identity($clubUser)['uid']===2);
    check('既存個人アカウントはentryとportalで同じ本人',identity($person,'entry')['uid']===90071&&identity($person)['uid']===90071);
    $view=$person->request('/manage/memberships.php?reuse=entry')['body'];
    check('要望28・30 以前の所属を自動選択せずに年度と所属を再確認',!preg_match('/<select id="club-year"[^>]*>(?:(?!<\/select>).)* selected[^>]*>.*?<\/select>/sU',$view)&&str_contains($view,'name="club_checked"')&&!str_contains($view,'変更が必要な場合は'));
    check('N47 本人の競技会名を保持しJAF登録名と区別',str_contains($view,'競技A Ⅲ')&&str_contains($view,'JAFライセンス登録名')&&str_contains($view,'自動で変換することはありません'));
    $view=$person->request('/manage/club-register.php')['body'];
    check('N45・N48 個人アカウントからの申請と5桁の説明',str_contains($view,'個人用アカウントでも')&&str_contains($view,'>JAF登録番号（5桁）</label>')&&str_contains($view,'同じ番号の別クラブ'));
    check('N49 関連団体・企業には確認不要と明示',str_contains($view,'関連団体・企業はチェック不要です'));
    $legacyClub=$entry->club(2);check('既存の氏名・所在地を再利用し口座は取得しない',$legacyClub['values']['club_name']==='架空主催'&&$legacyClub['values']['rep_name']==='架空 代表'&&!isset($legacyClub['values']['bank_details'])&&!isset($legacyClub['values']['membership_kind']));
    $page=$clubUser->request('/manage/club-register.php?reuse=entry');check('既存クラブ情報を入力欄へ表示',$page['status']===200&&str_contains($page['body'],'value="架空主催"'));
    $personal=$entry->personal(90071);check('個人情報の再利用はportalの訂正済み氏名・生年月日を優先',$personal['last_name']==='訂正後姓'&&$personal['birthday']==='1991-02-03'&&$personal['address']==='架空既存住所A'&&$personal['entry_name']==='競技A Ⅲ');
    check('初回移行後に登録した既存個人も元情報を参照できる',$entry->personal(90072)['name_source']==='entry'&&$entry->personal(90072)['first_name']==='既存AⅠ');
    $l=$entry->license(90071);check('旧JAF番号は再利用し運転免許証の番号・期限を引き継がない',$l['number']==='1234599999'&&$l['expires_on']===''&&!array_key_exists('license_no',$l));
    $page=$person->request('/manage/licenses.php?reuse=entry');check('本人の旧JAF情報を表示',$page['status']===200&&str_contains($page['body'],'value="1234599999"')&&!str_contains($page['body'],'2030-12-31')&&!str_contains($page['body'],'LAB-DRIVER-NEVER-REUSE'));
    $page=$person->request('/manage/memberships.php?reuse=entry&format=json&user_id=2');$data=json_decode($page['body'],true);check('指定IDではなくログインした本人の個人情報だけ再利用',$page['status']===200&&$data['reused_profile']['user_id']===90071);
    try{$entry->personal(5);check('停止アカウントの再利用を拒否',false);}catch(\Jmrc\Auth\HttpFailure $ex){check('停止アカウントの再利用を拒否',$ex->status===401);}
    $intake=new \Jmrc\Club\ClubIntakeService($db,$cfg);
    $make=static function(string $code,string $name)use($intake):array{
        $in=array_fill_keys(array_keys(\Jmrc\Club\ClubRegistrationData::LABELS),'架空');$in=array_replace($in,['club_name'=>$name,'club_short'=>$name,'jaf_number'=>$code,'registration_kind'=>'new','jaf_kind'=>'organization','membership_kind'=>'regular','region'=>'27','company'=>'','same_contact'=>'1','club_postcode'=>'0000000','rep_postcode'=>'0000000','rep_email'=>'club@example.invalid']);
        $r=$intake->submit(2,2027,$in,bin2hex(random_bytes(24)));return $intake->link(7,(int)$r['id'],1,0,$code,true);
    };
    $a=$make('99972','架空C5本体Ⅲ');$id=(int)$a['id'];$path='/manage/club-finance.php';
    // メールを外部ブラウザーで開いた場合。リンクは実際のメール作成処理と同じ形式にする。
    $annualLink=$path.'?intake='.$id.'&charge=annual';
    $mailBrowser=new Browser();
    foreach([$annualLink,$path.'?intake='.$id.'&charge=joining',$path.'?intake='.$id.'&charge=refund-5',
        '/manage/club-register.php?id='.$id,'/manage/clubs.php?id=15','/manage/billing.php?invoice=7','/manage/staff-roles.php'] as $link){
        $redirect=$mailBrowser->request($link);
        $loginPage='/entry/login.php?'.http_build_query(['app'=>'manage','return_key'=>$link]);
        check('メールの閲覧リンクを共通サインインへ '.$link,$redirect['status']===303&&$redirect['location']===$loginPage);
        $form=$mailBrowser->request($loginPage);
        check('サインイン前に案内と復帰先を表示 '.$link,$form['status']===200&&str_contains($form['body'],'現在、サインインしていません。')
            &&str_contains($form['body'],'name="return_key" value="'.htmlspecialchars($link,ENT_QUOTES,'UTF-8').'"'));
    }
    $return=['app'=>'manage','return_key'=>$annualLink];
    check('失敗しても元の申請への案内を保持',str_contains($mailBrowser->login(2,$return,'wrong')['body'],'申請したアカウント'));
    check('本人の共通サインイン後は元の年会費を表示',$mailBrowser->login(2,$return)['location']===$annualLink&&$mailBrowser->request($annualLink)['status']===200);
    $wrongClub=new Browser();
    check('別利用者のサインインでは申請内容を開けない',$wrongClub->login(8,$return)['location']===$annualLink&&$wrongClub->request($annualLink)['status']===403);
    foreach(['https://example.invalid/','//example.invalid/',$annualLink.'&next=external',$annualLink."\r\nX: bad",'/manage/staff-invite.php','/manage/club-register.php?id=0'] as $caseIndex=>$badLink){
        $forged=$mailBrowser->request('/entry/login.php?'.http_build_query(['app'=>'manage','return_key'=>$badLink]));
        check('通知用の復帰先に外部URL・対象外の値を拒否 '.$caseIndex,$forged['status']===400);
    }
    check('未認証の請求POSTをサインイン後に再送しない',$anon->request($annualLink,['action'=>'issue'])['status']===401);
    check('通常のサインインにメール向けの案内を出さない',!str_contains($anon->request('/entry/login.php')['body'],'現在、サインインしていません。'));
    $save=static fn($b,$action,$params)=>$b->request('/manage/club-register.php',$params+['action'=>$action,'id'=>$id,'row_version'=>$a['row_version'],'revision'=>'0','_csrf'=>identity($b)['csrf']])['status'];
    $dates=['first_on'=>'2000-03-01','current_on'=>'2025-12-09'];
    $db->exec("UPDATE portal_club_intakes SET jaf_first_on='1998-11-30' WHERE id=$id");
    check('N65 当年度の存在しない日は拒否',$save($office,'jaf_dates',['current_on'=>'2025-02-29']+$dates)===422);
    check('N65 当年度を保存して古い版を拒否',$save($office,'jaf_dates',$dates)===303&&$save($office,'jaf_dates',$dates)===409);
    $note=['note'=>'限定Ａ１２　Ⅲ <script>'];
    check('N67 クラブ代表・財務の直接更新を拒否',$save($clubUser,'office_note',$note)===403&&$save($finance,'office_note',$note)===403);
    check('N67 事務局の保存と競合防止',$save($office,'office_note',$note)===303&&$save($office,'office_note',$note)===409);
    $viewPath='/manage/club-register.php?id='.$id;
    $view=$office->request($viewPath)['body'];
    check('N65・67 事務局の画面で日付と正規化した備考を表示',!str_contains($view,'name="first_on"')&&$db->query("SELECT jaf_first_on FROM portal_club_intakes WHERE id=$id")->fetchColumn()==='1998-11-30' &&str_contains($view,'2025-12-09')&&str_contains($view,'限定A12 Ⅲ &lt;script&gt;'));
    check('N67 クラブと他の役職に備考を出さない',!str_contains($clubUser->request($viewPath)['body'],'限定A12')&&!str_contains($finance->request($viewPath)['body'],'限定A12'));
    $get=static fn(Browser $b,int $i)=>$b->request($path.'?format=json&intake='.$i);
    $post=static fn(Browser $b,int $i,string $act,array $data=[])=>$b->request($path.'?format=json',$data+['intake'=>$i,'action'=>$act,'_csrf'=>identity($b)['csrf']]);
    check('クラブ会計の未認証拒否',$get($anon,$id)['status']===401);check('別クラブの申請者は参照拒否',$get($other,$id)['status']===403);
    check('本人・事務局・財務が照合後のクラブを参照',$get($clubUser,$id)['status']===200&&$get($office,$id)['status']===200&&$get($finance,$id)['status']===200);
    check('クラブ会計のCSRF拒否',$clubUser->request($path,['intake'=>$id,'action'=>'issue'])['status']===400);
    $banks=$db->query("SELECT id,enabled FROM portal_bank_accounts WHERE purpose_code='club_fee'")->fetchAll(PDO::FETCH_ASSOC);$db->exec("UPDATE portal_bank_accounts SET enabled=0 WHERE purpose_code='club_fee'");
    $count=(int)$db->query('SELECT COUNT(*) FROM portal_invoices')->fetchColumn();check('未確定の振込先では請求を発行しない',$post($office,$id,'issue')['status']===409&&(int)$db->query('SELECT COUNT(*) FROM portal_invoices')->fetchColumn()===$count);
    $bm=new \Jmrc\Bank\BankMasterService($db,$cfg);$bank=$bm->saveAccount(7,['purpose_code'=>'club_fee','year'=>'2027','display_name'=>'架空C5専用口座','details'=>"【保険料振込先】\n架空ゆうちょ銀行\n架空店 普通 0000000\n架空口座名義 <script>対象外</script>",'enabled'=>'1','reason'=>'架空の一連確認']);
    $bank=$bm->saveAccount(7,['id'=>$bank['id'],'row_version'=>$bank['row_version'],'purpose_code'=>'club_fee','year'=>'2027','display_name'=>'架空C5専用口座','payment_url'=>'https://example.invalid/club-pay','enabled'=>'1','reason'=>'N32 架空クラブ決済URL']);
    $res=$post($office,$id,'issue');$r=json_decode($res['body'],true);$invoice=(int)$r['invoice']['id'];
    check('shadowでも請求から振込先とクラブ決済URLへ接続',$res['status']===200&&$r['guide']['ready']&&$r['stage']==='unpaid'&&(int)$r['invoice']['amount_yen']===30000&&$r['invoice']['payment_url_snapshot']==='https://example.invalid/club-pay');
    $bm->saveAccount(7,['id'=>$bank['id'],'row_version'=>$bank['row_version'],'purpose_code'=>'club_fee','year'=>'2027','display_name'=>'架空C5専用口座','payment_url'=>'https://example.invalid/club-new','enabled'=>'1','reason'=>'発行済み請求の保護確認']);
    $readback=json_decode($get($clubUser,$id)['body'],true)['record'];
    check('口座URL変更後も発行時のURLと未入金を保持',$readback['invoice']['payment_url_snapshot']==='https://example.invalid/club-pay'&&!$readback['eligibility']['paid']);
    check('口座暗号文をJSONへ返さない',!str_contains($res['body'],'gcm1:')&&!str_contains($res['body'],'account_snapshot_cipher'));
    check('再発行で請求を二重作成しない',(int)json_decode($post($office,$id,'issue')['body'],true)['invoice']['id']===$invoice);
    $html=$clubUser->request($path.'?intake='.$id);check('案内はHTMLエスケープして表示',str_contains($html['body'],'&lt;script&gt;対象外&lt;/script&gt;')&&!str_contains($html['body'],'<script>対象外'));
    $raw=$db->query("SELECT account_snapshot_cipher,account_id FROM portal_invoices WHERE id=$invoice")->fetch(PDO::FETCH_ASSOC);
    $original=(new \Jmrc\Card\SecretBox($cfg['data_key']))->open($raw['account_snapshot_cipher'],'jmrc:bank-account:v1:'.$raw['account_id']);
    check('要望27 発行時の原文を保ち、クラブ請求の見出しとIDだけ変更',str_starts_with($original,'【保険料振込先】')
        &&$readback['guide']['details']===str_replace('【保険料振込先】','【請求額の振込先】',$original)
        &&str_contains($html['body'],'【請求額の振込先】')&&str_contains($html['body'],'申請者のID <strong>2</strong>')
        &&!str_contains($html['body'],'エントラントID')&&!str_contains($html['body'],'【保険料振込先】'));
    try{(new \Jmrc\Club\ClubOperations($db,array_replace($cfg,['club_intake_enabled'=>false])))->execute(7,$id,'confirm',[]);check('保留中は新会計処理も拒否',false);}catch(\Jmrc\Auth\HttpFailure $ex){check('保留中は新会計処理も拒否',$ex->status===503);}
    $day=(new DateTimeImmutable('today',new DateTimeZone('Asia/Tokyo')))->modify('-1 day')->format('Y-m-d');$key=bin2hex(random_bytes(24));$data=['amount'=>'5000','reference'=>'C5-FIRST','operation'=>$key,'received_on'=>$day,'passbook_on'=>$day];
    check('代表者本人の自己入金確認を拒否',$post($clubUser,$id,'confirm',$data)['status']===403);
    check('銀行明細の未来日を拒否',$post($office,$id,'confirm',array_replace($data,['received_on'=>'2099-01-01']))['status']===422);
    $res=$post($finance,$id,'confirm',$data);$r=json_decode($res['body'],true);check('財務が実入金日で不足入金を記録',$res['status']===200&&(int)$r['invoice']['balance_yen']===25000&&!$r['eligibility']['ready']);
    // 架空の受信箱から、この申請に対する年度承認の依頼だけを抽出する。
    $approvalMails=static function()use($id):array{
        $rows=array_map(static fn($line)=>json_decode($line,true),file('/tmp/lab-club-notices',FILE_IGNORE_NEW_LINES));
        return array_values(array_filter($rows,static fn($m)=>str_starts_with($m[1],'【承認依頼】')&&str_contains($m[1],"申請番号 {$id}）")));
    };
    check('一部入金では年度承認を依頼しない',!$approvalMails());
    check('N66 初回の通帳確認日を記録',$r['payments'][0]['passbook_on']===$day);
    $details=$office->request($path.'?intake='.$id)['body'];
    $confirmed=(new DateTimeImmutable($r['payments'][0]['confirmed_at'],new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y/m/d H:i');
    // N61。事務局が既存の一部入金を検算する。保存の有効化は隔離DBを使う直接試験だけ。
    $partsPath='/manage/club-fee-parts.php?intake='.$id;
    $preview=$office->request($partsPath);
    check('N61 事務局だけが合算請求の内訳を開ける',str_contains($details,$partsPath)&&$preview['status']===200
        &&$clubUser->request($partsPath)['status']===403&&$finance->request($partsPath)['status']===403
        &&preg_match('/name="version" value="([a-f0-9]{64})"/',$preview['body'],$match)===1);
    $receipt=(int)$r['payments'][0]['id'];
    $form=['action'=>'check','_csrf'=>identity($office)['csrf'],'intake'=>$id,'version'=>$match[1],
        'parts'=>[$receipt=>['annual'=>'3000','joining'=>'2000']]];
    $trial=$office->request($partsPath,$form);
    check('N61 5千円を3千円と2千円に分けて両方の残額を確認', $trial['status']===200
        &&str_contains($trial['body'],'17,000円')&&str_contains($trial['body'],'8,000円')&&!str_contains($trial['body'],'value="save"'));
    foreach([['parts'=>[$receipt=>['annual'=>'0','joining'=>'100']]],['parts'=>[$receipt=>['annual'=>'-1','joining'=>'5001']]]] as $bad){
        check('N61 合計不一致・負数を拒否 '.$bad['parts'][$receipt]['annual'],$office->request($partsPath,$bad+$form)['status']===422);
    }
    check('N61 別の入金・古い明細・CSRFを拒否',$office->request($partsPath,['parts'=>[999999=>['annual'=>'10']]]+$form)['status']===409
        &&$office->request($partsPath,['version'=>'old']+$form)['status']===409
        &&$office->request($partsPath,['_csrf'=>'invalid']+$form)['status']===400);
    check('N61 検算だけでは保存せず直接の保存も拒否',$office->request($partsPath,['action'=>'save','checked'=>'1']+$form)['status']===409
        &&!(int)$db->query('SELECT COUNT(*) FROM portal_club_fee_parts')->fetchColumn()&&!$approvalMails());
    require_once '/srv/auth/src/Club/ClubFeeParts.php';
    $stored=new \Jmrc\Club\ClubFeeParts($db,['club_fee_parts_enabled'=>true]+$cfg);
    $saveParts=['version'=>$stored->inspect(7,$id)['version'],'checked'=>'1']+$form;
    $stored->inspect(7,$id,$saveParts,true);
    $partsView=$stored->inspect(7,$id);
    check('N61 隔離DBで内訳と履歴を一度だけ保存',$partsView['pending']===[]&&$partsView['annual']===17000&&$partsView['joining']===8000
        &&(int)$db->query("SELECT COUNT(*) FROM portal_audit_events WHERE action='CLUB_FEE_PARTS_RECORDED' AND entity_id=$receipt")->fetchColumn()===1);
    try{$stored->inspect(7,$id,$saveParts,true);check('N61 二重登録を拒否',false);}
    catch(\Jmrc\Auth\HttpFailure $ex){check('N61 二重登録を拒否',$ex->status===409);}
    check('明細で実入金日と事務局の確認日時を日本時間で区別',str_contains($details,'実際の入金日（日本時間）</dt><dd>'.str_replace('-','/',$day))&&str_contains($details,'システムに記録した日時（日本時間）</dt><dd>'.$confirmed));
    $expected=(new DateTimeImmutable($day.'T00:00:00+09:00'))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');check('実入金日と確認時刻を区別して保存',$r['payments'][0]['received_at']===$expected&&$r['payments'][0]['confirmed_at']!==$expected);
    $payCount=(int)$db->query('SELECT COUNT(*) FROM portal_payments')->fetchColumn();check('同じ入金を再送しても一件',$post($finance,$id,'confirm',$data)['status']===200&&(int)$db->query('SELECT COUNT(*) FROM portal_payments')->fetchColumn()===$payCount);
    check('同じ処理キーで日付変更は拒否',$post($finance,$id,'confirm',array_replace($data,['received_on'=>(new DateTimeImmutable($day))->modify('-1 day')->format('Y-m-d')]))['status']===409);
    check('不足入金は年度承認不可',$post($office,$id,'approve',['checked'=>'1'])['status']===409);
    $changed=(new DateTimeImmutable($day))->modify('-1 day')->format('Y-m-d');
    $correction=['payment'=>(string)$r['payments'][0]['id'],'received_on'=>$changed,'passbook_on'=>$day,'revision'=>'0'];
    check('N66 事務局以外・通帳確認日逆転を拒否',$post($finance,$id,'correct_dates',$correction)['status']===403&&$post($office,$id,'correct_dates',['passbook_on'=>'2000-01-01']+$correction)['status']===422);
    $edited=$post($office,$id,'correct_dates',$correction);
    $paid=json_decode($edited['body'],true)['payments'][0]??[];
    check('N66 日付の訂正は確認操作日時と金額を維持',$edited['status']===200&&$paid['passbook_on']===$day&&$paid['confirmed_at']===$r['payments'][0]['confirmed_at']&&(int)$paid['amount_yen']===5000);
    $history=$office->request($path.'?intake='.$id)['body'];
    check('N66 変更前後・担当者・再送拒否',str_contains($history,$day.' → '.$changed)&&str_contains($history,'担当者ID 7')&&$post($office,$id,'correct_dates',$correction)['status']===409);
    try{$stored->inspect(7,$id);check('N61 入金日の訂正後は再照合',false);}
    catch(\Jmrc\Auth\HttpFailure $ex){check('N61 入金日の訂正後は再照合',$ex->status===409);}
    $finalPayment=['amount'=>'27000','reference'=>'C5-SECOND','operation'=>bin2hex(random_bytes(24)),'received_on'=>$day];
    $res=$post($office,$id,'confirm',$finalPayment);$r=json_decode($res['body'],true);
    check('事務局も入金確認でき過入金は未充当で保持',$res['status']===200&&(int)$r['invoice']['balance_yen']===0&&$r['payments'][1]['unallocated_yen']===2000&&!$r['eligibility']['ready']);
    $requests=$approvalMails();
    // 本番と同じ検算モードでは、2回の入金をまとめて指定しても入金や承認依頼を増やさない。
    $inspect=new \Jmrc\Club\ClubFeeParts($db,$cfg);
    try{$inspect->inspect(7,$id);check('N61 過入金の内訳は先に照合',false);}
    catch(\Jmrc\Auth\HttpFailure $ex){check('N61 過入金の内訳は先に照合',$ex->status===409);}
    // 隔離試験の架空入金だけを一時的に満額へ合わせる。後続の過入金試験へ同じ条件で戻す。
    $second=(int)$r['payments'][1]['id'];
    $db->exec("UPDATE portal_payments SET amount_yen=25000 WHERE id=$second AND amount_yen=27000");
    try{
        $both=$inspect->inspect(7,$id);
        check('N61 二回分の内訳をそれぞれ入力',count($both['pending'])===2&&$both['pending'][0]===$receipt);
        $next=$both['pending'][1];
        $two=['version'=>$both['version'],'parts'=>[$receipt=>['annual'=>'3000','joining'=>'2000'],$next=>['annual'=>'17000','joining'=>'8000']]];
        $balanced=$inspect->inspect(7,$id,$two);
        check('N61 合計三万円の照合で残額ゼロ・通知の重複なし',$balanced['annual']===0&&$balanced['joining']===0&&$approvalMails()===$requests);
        $two['parts'][$next]=['annual'=>'16999','joining'=>'8001'];
        try{$inspect->inspect(7,$id,$two);check('N61 累計で入会金の上限を超えたら拒否',false);}
        catch(\Jmrc\Auth\HttpFailure $ex){check('N61 累計で入会金の上限を超えたら拒否',$ex->status===422);}
    }finally{
        $db->exec("UPDATE portal_payments SET amount_yen=27000 WHERE id=$second AND amount_yen=25000");
    }
    $eligible=(new \Jmrc\Club\ClubDuties($db))->actors('approve');
    $expected=[];
    foreach(array_diff($eligible,[2]) as $uid){$expected[]=$db->query("SELECT email FROM users WHERE id=$uid")->fetchColumn();}
    check('満額で有効な承認者だけに個別送信し事務局控えは作らない',$expected&&array_column($requests,0)===array_values(array_unique($expected)));
    $approvalLink=$path.'?intake='.$id;
    check('承認依頼には本人情報や口座を載せず、年度と番号と承認画面を案内',
        str_contains($requests[0][2],"2027年度　申請番号 $id")&&str_contains($requests[0][2],'https://jmrc-kinki.com'.$approvalLink)
        &&str_contains($requests[0][2],'年度登録を承認する')&&!str_contains($requests[0][2],'架空')&&!str_contains($requests[0][2],'口座'));
    $recipient=new Browser();
    $landing=$recipient->request($approvalLink);
    check('未認証の承認者を担当画面に戻し、リンクを開くだけでは承認しない',
        $landing['status']===303&&str_contains($recipient->request($landing['location'])['body'],'承認者のアカウント')
        &&$recipient->login(7,['app'=>'manage','return_key'=>$approvalLink])['location']===$approvalLink
        &&str_contains($recipient->request($approvalLink)['body'],'年度登録を承認する')&&$ops->read(7,$id)['stage']==='approval');
    check('同じ入金の再実行は承認依頼を増やさない',$post($office,$id,'confirm',$finalPayment)['status']===200&&$approvalMails()===$requests);
    $year=(int)$r['intake']['club_year_id'];
    $event=(int)$db->query("SELECT id FROM portal_audit_events WHERE entity_id=$year AND entity_type='club_approval_mail' AND action='ACCEPTED'")->fetchColumn();
    check('年度承認依頼の履歴は担当者だけが参照し申請者宛てには再送できない',$event>0
        &&str_contains($office->request($approvalLink)['body'],'承認者への年度承認依頼　送信受付')
        &&!str_contains($clubUser->request($approvalLink)['body'],'承認者への年度承認依頼')
        &&$office->request('/manage/club-mail-resend.php',['action'=>'preview','type'=>'year','intake'=>$id,'latest'=>$event,'_csrf'=>identity($office)['csrf']])['status']===409);
    check('財務単独・本人は年度承認不可',$post($finance,$id,'approve',['checked'=>'1'])['status']===403&&$post($clubUser,$id,'approve',['checked'=>'1'])['status']===403);
    $res=$post($office,$id,'approve',['checked'=>'1']);$r=json_decode($res['body'],true);check('満額確認と承認で先行登録済み・個人正本は維持',$res['status']===200&&$r['eligibility']['ready']&&!$r['eligibility']['active']&&$r['intake']['source_mode']==='shadow');
    // 請求・複数の入金・年度承認は別々の履歴から元の申請を復元する。
    $resend=static fn(array $data)=>$office->request('/manage/club-mail-resend.php',$data+['_csrf'=>identity($office)['csrf']]);
    $cy=(int)$r['intake']['club_year_id'];
    $events=$db->query("SELECT id,request_id FROM portal_audit_events WHERE entity_type='club_mail_year'
        AND entity_id=$cy AND action='BOTH' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    check('請求1件・入金2件・承認1件の履歴',count($events)===4);
    foreach($events as $event){
        $page=$resend(['action'=>'preview','type'=>'year','intake'=>$id,'latest'=>$event['id']]);
        preg_match('/name="ticket" value="([a-f0-9]{64})"/',$page['body'],$tokens);
        check('会費履歴から再送 '.$event['request_id'],$page['status']===200&&isset($tokens[1])
            &&str_contains($page['body'],'申請番号 '.$id)&&$resend(['action'=>'confirm','ticket'=>$tokens[1],'checked'=>'1'])['status']===303);
    }
    check('会計画面の履歴に4回分の再送記録、本人は閲覧不可',
        substr_count($office->request($path.'?intake='.$id)['body'],'再送　担当者ID 7')===4
        &&!str_contains($clubUser->request($path.'?intake='.$id)['body'],'再送内容を確認'));
    $first=(int)$r['allocations'][0]['id'];$payment=(int)$r['payments'][0]['id'];$badAllocation=(int)$db->query('SELECT id FROM portal_allocations WHERE invoice_line_id<>'.(int)$r['invoice']['invoice_line_id'].' LIMIT 1')->fetchColumn();
    check('別請求の充当をこの画面から訂正しない',$post($office,$id,'reverse',['allocation'=>$badAllocation,'operation'=>bin2hex(random_bytes(24)),'reason'=>'架空'])['status']===409);
    $res=$post($finance,$id,'reverse',['allocation'=>$first,'operation'=>bin2hex(random_bytes(24)),'reason'=>'銀行照合の訂正']);$r=json_decode($res['body'],true);check('財務の入金訂正で先行登録済みを取り消す',$res['status']===200&&!$r['eligibility']['ready']&&(int)$r['invoice']['balance_yen']===5000);
    $res=$post($office,$id,'reallocate',['payment'=>$payment,'amount'=>'5000','operation'=>bin2hex(random_bytes(24))]);check('同じ請求への再充当で再判定',$res['status']===200&&json_decode($res['body'],true)['eligibility']['ready']);
    check('年度承認後の入金訂正と再充当では再び承認依頼を送らない',$approvalMails()===$requests);
    $db->exec("UPDATE portal_club_years SET status='returned' WHERE id=".(int)$a['club_year_id']);
    check('差し戻し状態を入金待ちと区別し承認で変更しない',$ops->read(2,$id)['stage']==='inactive'&&$post($office,$id,'approve',['checked'=>'1'])['status']===409);
    $db->exec("UPDATE portal_club_years SET status='approved' WHERE id=".(int)$a['club_year_id']);
    check('状況別一覧は本人・クラブで絞り込む',count($ops->listing(2,2027,'ready'))>=1&&count(array_filter($ops->listing(8,2027),static fn($x)=>(int)$x['intake']['id']===$id))===0);
    foreach(['chromium'=>'99973','webkit'=>'99974'] as $engine=>$code){$mobile=$make($code,'架空C5Mobile-'.$engine);$ops->execute(7,(int)$mobile['id'],'issue',[]);}
    // 他の実ブラウザー試験へ架空の口座の有効設定を持ち越さない。発行済みの振込案内は固定記録から読む。
    $db->exec('UPDATE portal_bank_accounts SET enabled=0 WHERE id='.(int)$bank['id']);foreach($banks as $b){$s=$db->prepare('UPDATE portal_bank_accounts SET enabled=? WHERE id=?');$s->execute([$b['enabled'],$b['id']]);}
    check('口座設定変更後も発行時の振込先を保持',$ops->read(2,$id)['guide']['ready']);
    $s=$db->prepare('UPDATE portal_years SET source_mode=?,club_open_at=?,club_close_at=? WHERE year=2027');$s->execute(array_values($saved));
    check('再利用・会計操作で旧エントリーとプロフィールを更新しない',$db->query('CHECKSUM TABLE users,entrants,clubs,jmrc_entries,jmrc_entry_fees,jmrc_events,jmrc_annual_memberships')->fetchAll(PDO::FETCH_ASSOC)===$legacy);
})();
