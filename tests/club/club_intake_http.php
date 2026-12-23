<?php
// Path: tests/club/club_intake_http.php
// 機能: 架空データだけでC1～C4、更新候補、共通整形、暗号保存、請求と既存entryの不変を検証する。
declare(strict_types=1);
use Jmrc\Club\ClubIntakeService as Intake;
use Jmrc\Club\ClubRegistrationData as Registration;
use Jmrc\Club\ClubIntakePolicy as IntakePolicy;
use Jmrc\Input\TextInput as TextInput;
(function()use($db):void{
    $cfg=require '/srv/private/auth.config.php';$service=new Intake($db,$cfg);$path='/manage/club-register.php';
    $savedYear=$db->query('SELECT * FROM portal_years WHERE year=2027')->fetch(PDO::FETCH_ASSOC);
    check('2027年度の隔離マスターあり',(bool)$savedYear);
    $db->exec("UPDATE portal_years SET source_mode='shadow',club_open_at=UTC_TIMESTAMP()-INTERVAL 1 DAY,club_close_at=UTC_TIMESTAMP()+INTERVAL 40 DAY,valid_until='2027-12-31 15:00:00' WHERE year=2027");
    if(!(int)$db->query('SELECT COUNT(*) FROM portal_club_fee_profiles')->fetchColumn()){$db->exec(file_get_contents('/srv/tests/013_club_fee_profiles_2027.sql'));}
    $legacy=$db->query('CHECKSUM TABLE jmrc_entries,jmrc_entry_fees,jmrc_events,jmrc_annual_memberships,users,jmrc_affiliated_clubs')->fetchAll(PDO::FETCH_ASSOC);
    check('半角整形でもローマ数字を保持',TextInput::normalize('Ａｚ０９　ⅠⅡⅢⅣⅤⅥⅦⅧⅨⅩ')==='Az09 ⅠⅡⅢⅣⅤⅥⅦⅧⅨⅩ');
    foreach(['100001'=>'official','200001'=>'affiliated','300001'=>'associate','500001'=>'official_org','800001'=>'associate_org','600001'=>'','700001'=>'','00001'=>'','９００００１'=>'','1234567'=>'','Ⅰ23456'=>''] as $code=>$kind){
        $fields=\Jmrc\Club\ClubFeePolicy::candidateFields((string)$code);
        check('候補の先頭区分と未判別を分離 '.$code,$fields['candidate_jaf_kind']===$kind);
    }
    check('候補の先頭ゼロを保持',\Jmrc\Club\ClubFeePolicy::candidateFields('１００００１')['candidate_jaf_number']==='00001');
    $roster=\Jmrc\Club\ClubRoster::rows();check('共有名簿は90件で6桁コードが一意',count($roster)===90&&count(array_unique(array_column($roster,'code')))===90);
    $old=[['ref'=>'legacy:9001','code'=>'228050','name'=>'架空旧名称Ⅰ','short_name'=>'DSP-R']];$merged=\Jmrc\Club\ClubRoster::candidates($old);
    check('コード一致の表示補助は旧IDを保持し元配列を変更しない',$merged[0]['ref']==='legacy:9001'&&$merged[0]['short_name']==='DSR'&&!isset($merged[0]['_search_aliases'])&&$old[0]['name']==='架空旧名称Ⅰ');
    $dups=\Jmrc\Club\ClubRoster::candidates([$old[0],array_replace($old[0],['ref'=>'legacy:9002','name'=>'別候補'])]);
    check('同一6桁の複数台帳を自動確定しない',!in_array('legacy:9001',array_column($dups,'ref'),true)&&in_array('roster2026:228050',array_column($dups,'ref'),true));
    $five=\Jmrc\Club\ClubRoster::candidates([['ref'=>'portal:9001','code'=>'27089','name'=>'架空5桁','short_name'=>'架空']]);
    check('同じ固定5桁の別クラブは結合しない',$five[0]['name']==='架空5桁'&&in_array('roster2026:227089',array_column($five,'ref'),true)&&in_array('roster2026:327089',array_column($five,'ref'),true));
    $normal=TextInput::http(['name'=>'　ＡＢＣⅢ１２３　','password'=>'ＰＡＳＳ　Ⅰ','_csrf'=>'ＴＯＫＥＮ','csv_text'=>'Ａ,　Ｂ','nested'=>['name'=>'Ｘ　Ⅲ']]);
    check('共通整形は配列へ適用し認証値とCSV原本を保持',$normal===['name'=>' ABCⅢ123 ','password'=>'ＰＡＳＳ　Ⅰ','_csrf'=>'ＴＯＫＥＮ','csv_text'=>'Ａ,　Ｂ','nested'=>['name'=>'X Ⅲ']]);
    try{TextInput::normalize("\xff");check('不正UTF8を拒否',false);}catch(\Jmrc\Auth\HttpFailure $e){check('不正UTF8を拒否',$e->status===422);}
    $window=['source_mode'=>'shadow','club_open_at'=>'2026-11-30 15:00:00.000000','club_close_at'=>'2027-02-07 15:00:00.000000','valid_until'=>'2027-12-31 15:00:00.000000'];
    check('クラブ開始境界は日本時間12月1日0時',!IntakePolicy::open($window,new DateTimeImmutable('2026-12-01T00:00:00+09:00'),[])&&!IntakePolicy::open($window,new DateTimeImmutable('2026-11-30T23:59:59+09:00'),$cfg)&&IntakePolicy::open($window,new DateTimeImmutable('2026-12-01T00:00:00+09:00'),$cfg));
    check('クラブ締切境界は2月7日終日',IntakePolicy::open($window,new DateTimeImmutable('2027-02-07T23:59:59+09:00'),$cfg)&&!IntakePolicy::open($window,new DateTimeImmutable('2027-02-08T00:00:00+09:00'),$cfg));
    foreach(['official'=>50000,'affiliated'=>30000,'associate'=>20000,'organization'=>20000,'official_org'=>20000,'associate_org'=>20000] as $kind=>$annual){
        foreach(['regular','supporting'] as $member){foreach(['new','renewal','rejoin'] as $reg){$a=$annual;$q=Registration::quote($db,2027,$kind,$member,$reg);check('年度料金 '.$kind.' '.$member.' '.$reg,$q['annual_yen']===$a&&$q['joining_yen']===($reg!=='renewal'?10000:0)&&$q['total_yen']===$a+($reg!=='renewal'?10000:0));}}
    }
    check('関連団体企業は入会金なし',Registration::quote($db,2027,'business','supporting','new')['total_yen']===50000);
    $input=array_fill_keys(array_keys(Registration::LABELS),'架空');$input=array_replace($input,['club_name'=>'架空ＡＢＣ　Ⅲ','club_short'=>'ＡＢＣⅢ','region'=>'27','jaf_kind'=>'organization','membership_kind'=>'regular','registration_kind'=>'new','same_contact'=>'1','company'=>'','club_postcode'=>'０００－００００','rep_postcode'=>'0000000','rep_email'=>'ｃｌｕｂ@example.invalid','rep_phone'=>'００００００００００','rep_mobile'=>'00000000000','contact_postcode'=>'','contact_email'=>'','candidate_ref'=>'']);
    // 英数字と空白だけを変換するため、区切り記号は半角で入力する。
    $input['club_postcode']='０００-００００';
    $input['jaf_number']='９９９９０';
    foreach([['rep_phone'=>'','rep_mobile'=>'0000000000'],['rep_phone'=>'0000000000','rep_mobile'=>'']] as $phones){$n=Registration::normalize(array_replace($input,$phones));check('代表者は片方の電話だけで兼任を転記',$n['contact_phone']===$n['rep_phone']&&$n['contact_mobile']===$n['rep_mobile']);}
    foreach([['rep_phone'=>'　','rep_mobile'=>''],['same_contact'=>'0','contact_phone'=>'','contact_mobile'=>'']] as $phones){try{Registration::normalize(array_replace($input,$phones));check('担当者ごとの電話両方空欄を拒否',false);}catch(\Jmrc\Auth\HttpFailure $e){check('担当者ごとの電話両方空欄を拒否',$e->status===422);}}
    check('旧再加入コードは読込互換のため保持',Registration::normalize(array_replace($input,['registration_kind'=>'rejoin']))['registration_kind']==='rejoin');
    $owner=new Browser();$owner->login(1);$office=new Browser();$office->login(7);$other=new Browser();$other->login(2);$anon=new Browser();
    $post=static function(Browser $b,array $in)use($path):array{return $b->request($path.'?format=json',$in+['_csrf'=>identity($b)['csrf']]);};
    $get=static fn(Browser $b,int $id)=>$b->request($path.'?format=json&id='.$id);
    check('未認証はクラブ申請不可',$anon->request($path.'?format=json')['status']===401);
    $formPage=$owner->request($path);
    check('一般本人も事前代表権限なしで入力可能',$formPage['status']===200);
    check('クラブ申請で旧日程や一律の保留案内を出さない',
        !str_contains($formPage['body'],'クラブ受付は12月1日')&&!str_contains($formPage['body'],'受付開始は引き続き保留'));
    check('マイページのクラブ登録に準備中の固定文を出さない',
        !str_contains($owner->request('/manage/')['body'],'受付は準備中です。'));
    // 登録方法に「再加入」という選択肢はない。候補を選んだときは実際の項目名で戻し方を示す。
    try{
        Registration::normalize(array_replace($input,['registration_kind'=>'new','candidate_ref'=>'roster2026:330028']));
        check('更新候補と新規入会の同時指定を拒否',false);
    }catch(\Jmrc\Auth\HttpFailure $e){
        check('再加入のエラーで更新候補の解除と新規入会を案内',
            $e->status===422&&str_contains($e->getMessage(),'候補を選ばず入力する')&&str_contains($e->getMessage(),'「新規入会」'));
    }
    check('一般本人は事務局一覧不可',$owner->request($path.'?all=1')['status']===403);
    check('CSRFなしのクラブ申請を拒否',$owner->request($path,['action'=>'submit'])['status']===400);
    $before=(int)$db->query('SELECT COUNT(*) FROM portal_club_intakes')->fetchColumn();
    try{(new Intake($db,array_replace($cfg,['club_intake_enabled'=>false])))->submit(1,2027,$input,bin2hex(random_bytes(24)));check('受付保留は直接呼出しも拒否',false);}catch(\Jmrc\Auth\HttpFailure $e){check('受付保留は直接呼出しも拒否',$e->status===503&&(int)$db->query('SELECT COUNT(*) FROM portal_club_intakes')->fetchColumn()===$before);}
    $key=bin2hex(random_bytes(24));$form=$input+['action'=>'submit','year'=>'２０２７','request_key'=>$key];
    foreach([[],['jaf_confirmed'=>'0'],['jaf_confirmed'=>['1']]] as $bad){
        check('JAF未確認や不正形式の提出は保存しない '.count($bad).gettype($bad['jaf_confirmed']??null),
            $post($owner,$form+$bad)['status']===422&&(int)$db->query('SELECT COUNT(*) FROM portal_club_intakes')->fetchColumn()===$before);
    }
    $form['jaf_confirmed']='1';
    $response=$post($owner,$form);check('shadowでもクラブ申請を提出できる',$response['status']===200);
    $r=json_decode($response['body'],true,512,JSON_THROW_ON_ERROR);$id=(int)$r['id'];
    check('事前照合なしで正式入力を保存',$r['review_state']==='submitted'&&$r['club_year_id']===null&&$r['data']['club_name']==='架空ABC Ⅲ'&&$r['data']['club_short']==='ABCⅢ'&&$r['data']['company']===''&&$r['data']['contact_email']==='club@example.invalid');
    // 架空の申請だけで未記録・日本の年越し・再提出を試す。作成日時や更新日時で代用しない。
    $stamp=$db->prepare('UPDATE portal_applications SET submitted_at=? WHERE id=?');
    $stamp->execute([null,$r['application_id']]);
    check('申請日が未記録のときに当日を表示しない',str_contains($office->request($path.'?all=1')['body'],'申請日 記録なし'));
    $stamp->execute(['2026-12-31 14:59:59.999999',$r['application_id']]);
    check('自分の一覧に日本時間の初回申請日を表示',str_contains($owner->request($path)['body'],'申請日 <time datetime="2026-12-31">2026/12/31</time>'));
    $stamp->execute(['2026-12-31 15:00:00.000000',$r['application_id']]);
    check('担当者の絞り込み一覧では日本の午前0時に日付が変わる',str_contains($office->request($path.'?all=1&list_year=2027&list_state=submitted')['body'],'申請日 <time datetime="2027-01-01">2027/01/01</time>'));
    $filtered=$owner->request($path.'?format=json&list_year=2027&list_state=submitted');$found=json_decode($filtered['body'],true)['applications'];
    check('本人の年度と確認状況で絞り込む',$filtered['status']===200&&in_array($id,array_map(static fn($x)=>(int)$x['id'],$found),true)&&count(array_filter($found,static fn($x)=>(int)$x['applicant_user_id']!==1||$x['review_state']!=='submitted'||(int)$x['year']!==2027))===0);
    check('別年度の申請を混在させない',json_decode($owner->request($path.'?format=json&list_year=2028')['body'],true)['applications']===[]);
    foreach(['list_state=unknown','list_state%5B%5D=returned','list_year=-1','before=-1','before=99999999999999999999999999'] as $bad){check('不正な一覧条件を拒否 '.$bad,$owner->request($path.'?'.$bad)['status']===422);}
    check('絞込条件を付けても事務局の一覧へ昇格しない',$other->request($path.'?all=1&list_state=submitted&list_year=2027')['status']===403);
    $raw=$db->query('SELECT payload_cipher,payload_hmac FROM portal_club_intakes WHERE id='.$id)->fetch(PDO::FETCH_ASSOC);
    check('入力は暗号保存し暗号文とHMACは応答へ返さない',str_starts_with($raw['payload_cipher'],'gcm1:')&&!str_contains($raw['payload_cipher'],'架空ABC')&&!str_contains($response['body'],'payload_cipher')&&!str_contains($response['body'],'payload_hmac'));
    check('他人の申請参照を拒否',$get($other,$id)['status']===403&&$get($office,$id)['status']===200);
    $replay=$post($owner,$form);check('同じ申請の再送は一件のみ',json_decode($replay['body'],true)['replayed']&&(int)$db->query('SELECT COUNT(*) FROM portal_club_intakes')->fetchColumn()===$before+1);
    $htmlReplay=$owner->request($path,$form+['_csrf'=>identity($owner)['csrf']]);
    // 連絡先欄の入力値ではなく、申請本人の確認済みアドレスへ送る。再送信で通数が増えないことも確認する。
    $pair=static function(string $subject)use($db,$id):bool{
        $messages=[];
        foreach(file('/tmp/lab-club-notices',FILE_IGNORE_NEW_LINES) as $line){
            [$to,$title,$body]=json_decode($line,true);
            if(str_ends_with($title,$subject)&&str_contains($body,'club-register.php?id='.$id."\n")){
                $messages[]=[$to,$title,$body];
            }
        }
        return count($messages)===2 && $messages[0][0]===$db->query('SELECT email FROM users WHERE id=1')->fetchColumn()
            &&$messages[1]===['support@jmrc-kinki.com','【控え】'.$messages[0][1],$messages[0][2]];
    };
    check('受付メールと控えは再送操作後も各一通',$pair('申請受付'));
    $htmlDone=$owner->request($path.'?id='.$id);
    check('HTMLの成功後に上部で申請完了を通知',$htmlReplay['status']===303&&str_contains($htmlDone['body'],'id="submitted-title"')&&str_contains($htmlDone['body'],'事務局の確認待ちです。'));
    check('再読込やGETの偽完了パラメータでは完了通知を作らない',!str_contains($owner->request($path.'?id='.$id.'&done=submit')['body'],'id="submitted-title"'));
    check('内容を変えた同キー再送を拒否',$post($owner,array_replace($form,['club_name'=>'別の申請']))['status']===409);
    check('不存在の更新候補を拒否',$post($owner,array_replace($form,['request_key'=>bin2hex(random_bytes(24)),'registration_kind'=>'renewal','candidate_ref'=>'legacy:99999999']))['status']===422);
    check('不存在の名簿候補を拒否',$post($owner,array_replace($form,['request_key'=>bin2hex(random_bytes(24)),'registration_kind'=>'renewal','candidate_ref'=>'roster2026:999999']))['status']===422);
    $sent=count(file('/tmp/lab-club-notices'));
    $duplicate=$post($owner,array_replace($form,['request_key'=>bin2hex(random_bytes(24)),'club_name'=>'架空aＢcⅢ','rep_address'=>'変更後']));
    check('別キーと住所変更でも同一クラブは追加せず本人に既存番号を案内',$duplicate['status']===409&&str_contains($duplicate['body'],'申請番号'.$id)&&count(file('/tmp/lab-club-notices'))===$sent);
    $edit=$post($owner,array_replace($input,['action'=>'update','id'=>$id,'row_version'=>$r['row_version'],'rep_name'=>'訂正ＡⅠ']));$r=json_decode($edit['body'],true);
    check('正式入力の訂正と暗号化履歴',$edit['status']===200&&$r['data']['rep_name']==='訂正AⅠ'&&(int)$db->query('SELECT COUNT(*) FROM portal_club_intake_revisions WHERE intake_id='.$id)->fetchColumn()===1);
    check('差し戻し前の訂正は再申請として通知しない',(int)$db->query("SELECT COUNT(*) FROM portal_audit_events
        WHERE entity_type='club_mail_intake' AND entity_id=$id AND request_id LIKE 'club:corrected:%'")->fetchColumn()===0);
    check('古い版の訂正を拒否',$post($owner,array_replace($input,['action'=>'update','id'=>$id,'row_version'=>1]))['status']===409);
    $returned=$post($office,['action'=>'return','id'=>$id,'row_version'=>$r['row_version'],'reason'=>'JAF番号・区分Ａを確認してくださいⅢ']);$rr=json_decode($returned['body'],true);
    check('差し戻しで登録先と控えを受付、送信結果は事務局だけに表示',($rr['mail_status']??'')==='BOTH'
        &&str_contains($office->request($path.'?id='.$id)['body'],'メールサーバーが受け付けました')
        &&!str_contains($owner->request($path.'?id='.$id)['body'],'メールサーバーが受け付けました'));
    // 独立した2セッションで同じ履歴を確認。先に確定した1件だけが配送される。
    $resend='/manage/club-mail-resend.php';
    $previous=(int)$db->query("SELECT MAX(id) FROM portal_audit_events WHERE entity_type='club_intake' AND entity_id=$id AND action='CLUB_RETURN_MAIL_BOTH'")->fetchColumn();
    $preview=['action'=>'preview','type'=>'intake','intake'=>$id,'latest'=>$previous];
    $perform=static fn(Browser $b,array $p)=>$b->request($resend,$p+['_csrf'=>identity($b)['csrf']]);
    $take=static function(array $response):string{
        preg_match('/name="ticket" value="([a-f0-9]{64})"/',$response['body'],$m);
        return $m[1]??'';
    };
    check('本人・未認証・CSRFなしのメール再送を拒否',$perform($owner,$preview)['status']===403
        &&$anon->request($resend,$preview)['status']===401&&$office->request($resend,$preview)['status']===400);
    check('URL直打ちや履歴の入れ替えで再送しない',$office->request($resend)['status']===405
        &&$perform($office,['latest'=>$previous+10000]+$preview)['status']===409);
    $firstPage=$perform($office,$preview);
    check('確認画面に申請者、本文、確認欄がある',$firstPage['status']===200&&$take($firstPage)!==''
        &&str_contains($firstPage['body'],'【再送】JMRC近畿 クラブ登録の訂正のお願い')
        &&str_contains($firstPage['body'],'name="checked"')&&!is_file('/tmp/lab-resends'));
    check('チェックなしでは配送しない',$perform($office,['action'=>'confirm','ticket'=>$take($firstPage)])['status']===422);
    $office2=new Browser();$office2->login(7);
    $send=['action'=>'confirm','checked'=>'1','ticket'=>$take($perform($office,$preview)),'to'=>'fake@example.invalid'];
    $send2=['ticket'=>$take($perform($office2,$preview))]+$send;
    check('他のセッションへの確認票の流用を拒否',$perform($office2,$send)['status']===409);
    check('確認済みの差し戻しを一回だけ再送',$perform($office,$send)['status']===303
        &&$perform($office,$send)['status']===409&&$perform($office2,$send2)['status']===409);
    $inbox=file('/tmp/lab-resends',FILE_IGNORE_NEW_LINES);
    check('任意宛先と控えには再送せず、担当者と結果を表示',count($inbox)===1
        &&json_decode($inbox[0],true)[0]===$db->query('SELECT email FROM users WHERE id=1')->fetchColumn()
        &&str_contains($office->request($path.'?id='.$id)['body'],'再送　担当者ID 7')
        &&!str_contains($owner->request($path.'?id='.$id)['body'],'再送内容を確認'));
    $preview['latest']=(int)$db->query("SELECT MAX(id) FROM portal_audit_events WHERE entity_type='club_resend_intake' AND entity_id=$id")->fetchColumn();
    $stale=$take($perform($office,$preview));
    check('同じ版の差し戻しを再送しない',$post($office,['action'=>'return','id'=>$id,'row_version'=>$r['row_version'],'reason'=>'再送'])['status']===409
        &&(int)$db->query("SELECT COUNT(*) FROM portal_audit_events WHERE entity_id=$id AND action='CLUB_RETURN_MAIL_BOTH'")->fetchColumn()===1);
    check('事務局は理由付きで差し戻す',$returned['status']===200&&$rr['review_state']==='returned'&&$rr['data']['return_reason']==='JAF番号・区分Aを確認してくださいⅢ');
    check('差し戻し中は年度接続を拒否',$post($office,['action'=>'link','id'=>$id,'row_version'=>$rr['row_version'],'fixed_code'=>'99990','checked'=>'1'])['status']===409);
    check('本人は差し戻し操作不可',$post($owner,['action'=>'return','id'=>$id,'row_version'=>$rr['row_version'],'reason'=>'本人差し戻し'])['status']===403);
    $again=$post($owner,array_replace($input,['action'=>'update','id'=>$id,'row_version'=>$rr['row_version']]));$r=json_decode($again['body'],true);
    check('再申請後に古い差し戻しは送らない',$stale!==''&&$perform($office,['ticket'=>$stale]+$send)['status']===409);
    foreach(['received','corrected'] as $kind){
        $preview['latest']=(int)$db->query("SELECT MAX(id) FROM portal_audit_events WHERE entity_type='club_mail_intake'
            AND entity_id=$id AND request_id LIKE 'club:$kind:%'")->fetchColumn();
        $t=$take($perform($office,$preview));
        check($kind.' は元の履歴を選んで再送できる',$t!==''&&$perform($office,['ticket'=>$t]+$send)['status']===303);
    }
    check('訂正再申請でも初回申請日を維持',$r['submitted_date']==='2027-01-01'&&str_contains($office->request($path.'?all=1')['body'],'申請日 <time datetime="2027-01-01">2027/01/01</time>'));
    check('訂正再申請にも本人と控えを各一通',$pair('訂正再申請'));
    check('訂正して再申請し差し戻し理由を履歴へ保存',$again['status']===200&&$r['review_state']==='submitted'&&!isset($r['data']['return_reason'])&&(int)$db->query('SELECT COUNT(*) FROM portal_club_intake_revisions WHERE intake_id='.$id)->fetchColumn()===3);
    check('申請JAF番号と別の番号で接続しない',$post($office,['action'=>'link','id'=>$id,'row_version'=>$r['row_version'],'fixed_code'=>'12345','checked'=>'1'])['status']===409);
    check('申請者自身は照合接続できない',$post($owner,['action'=>'link','id'=>$id,'row_version'=>$r['row_version'],'fixed_code'=>'99990','checked'=>'1'])['status']===403);
    $linked=$post($office,['action'=>'link','id'=>$id,'row_version'=>$r['row_version'],'fixed_code'=>'９９９９０','checked'=>'1']);$linked=json_decode($linked['body'],true);$cy=(int)($linked['club_year_id']??0);
    check('事務局の申請後接続と先頭6のコード',$cy>0&&$db->query('SELECT display_code FROM portal_club_years WHERE id='.$cy)->fetchColumn()==='699990');
    check('照合前提のない申請へ既存権限を付与しない',(int)$db->query('SELECT COUNT(*) FROM portal_user_role_grants WHERE user_id=1 AND scope_club_id=(SELECT club_id FROM portal_club_years WHERE id='.$cy.')')->fetchColumn()===0);
    $savedBanks=$db->query("SELECT id,enabled FROM portal_bank_accounts WHERE purpose_code='club_fee'")->fetchAll(PDO::FETCH_ASSOC);$db->exec("UPDATE portal_bank_accounts SET enabled=0 WHERE purpose_code='club_fee'");
    $db->exec("INSERT INTO portal_bank_accounts(purpose_code,year,display_name,details_cipher,payment_url,enabled,updated_by) VALUES('club_fee',2027,'架空C1確認口座','fixture','https://example.invalid/ignored',1,7)");$bank=(int)$db->lastInsertId();
    $bill=$post($office,['action'=>'issue','id'=>$id]);$invoice=json_decode($bill['body'],true);$inv=(int)($invoice['id']??0);
    $mails=array_map(static fn($line)=>json_decode($line,true),file('/tmp/lab-club-notices',FILE_IGNORE_NEW_LINES));
    $linked=array_filter($mails,static fn($m)=>str_ends_with($m[1],'請求書発行')&&str_contains($m[2],"club-finance.php?intake=$id&charge=annual"));
    check('請求の通知と控えは申請に対応するクラブ会費画面を案内',count($linked)===2);
    check('受付と訂正再申請の履歴は事務局だけに表示',str_contains($office->request($path.'?id='.$id)['body'],'メールの送信履歴')&&!str_contains($owner->request($path.'?id='.$id)['body'],'メールの送信履歴'));
    check('正会員の加盟団体の新規は年会費と入会金と決済URLを一意請求',$bill['status']===200&&(int)$invoice['amount_yen']===30000&&$invoice['payment_url_snapshot']==='https://example.invalid/ignored');
    check('クラブ請求の再送でも二重請求なし',(int)json_decode($post($office,['action'=>'issue','id'=>$id])['body'],true)['id']===$inv);

    // 以前に受け付けた重複分を隔離DBにだけ再現する。通常の申請経路は重複を拒否する。
    $protected=static fn()=>[$db->query("SELECT * FROM portal_club_intakes WHERE id=$id")->fetch(),
        $db->query("SELECT * FROM portal_invoices WHERE id=$inv")->fetch(),file_get_contents('/tmp/lab-club-notices')];
    $original=$protected();
    $s=$db->prepare("INSERT INTO portal_applications(kind,applicant_user_id,year,status,request_key,submitted_at)
        VALUES('club',1,2027,'submitted',?,UTC_TIMESTAMP(6))");
    $s->execute([bin2hex(random_bytes(24))]);$parent=(int)$db->lastInsertId();
    $db->exec("INSERT INTO portal_club_intakes(application_id,applicant_user_id,year,registration_kind,jaf_kind,membership_kind,
        annual_yen,joining_yen,category_digit,payload_cipher,payload_hmac,review_state)
        SELECT $parent,1,year,'renewal',jaf_kind,membership_kind,annual_yen,0,category_digit,'pending',payload_hmac,'renewal_review'
        FROM portal_club_intakes WHERE id=$id");
    $dup=(int)$db->lastInsertId();
    $details=array_replace($service->read(7,$id)['data'],['registration_kind'=>'renewal','bank_details'=>'']);
    $setDetails=static function(array $data)use($db,$cfg,$dup){
        $cipher=(new \Jmrc\Card\SecretBox($cfg['data_key']))->seal(json_encode($data,JSON_THROW_ON_ERROR),'jmrc:club-intake:v1:'.$dup);
        $db->prepare('UPDATE portal_club_intakes SET payload_cipher=? WHERE id=?')->execute([$cipher,$dup]);
    };
    $setDetails(['club_name'=>'別のクラブ']+$details);
    check('JAF番号だけの一致と照合済みの原本は取消不可',$service->duplicatePreview(7,$dup)===null&&$service->duplicatePreview(7,$id)===null);
    $setDetails($details);
    $close=new \Jmrc\Club\ClubReviewClosure($db,$cfg);
    $pending=$close->state(2027)['pending_count'];
    $url=$path.'?all=1&id='.$dup.'&confirm_duplicate=1';
    $cancel=['action'=>'cancel_duplicate','id'=>$dup,'keep_id'=>$id,'row_version'=>1,'confirmed'=>'1'];
    check('本人の取消と確認を経ない直接送信を拒否',$post($owner,$cancel)['status']===403&&$post($office,$cancel)['status']===409);
    $preview=$office->request($url);
    check('確認だけでは重複分を変更しない',$preview['status']===200&&str_contains($preview['body'],"残す申請番号 $id")
        &&preg_match('/name="cancel_token" value="([a-f0-9]+)"/',$preview['body'],$match)&&$service->read(7,$dup)['review_state']==='renewal_review');
    $cancel['cancel_token']=$match[1];
    check('残す番号の変更・取消対象の入れ替え・未確認を拒否',$post($office,['keep_id'=>$dup]+$cancel)['status']===409
        &&$post($office,['id'=>$id]+$cancel)['status']===409&&$post($office,['confirmed'=>'0']+$cancel)['status']===422);
    $db->exec("UPDATE portal_club_intakes SET row_version=2 WHERE id=$dup");
    check('確認後の版変更を拒否',$post($office,$cancel)['status']===409);
    preg_match('/name="cancel_token" value="([a-f0-9]+)"/',$office->request($url)['body'],$match);
    $cancel['row_version']=2;$cancel['cancel_token']=$match[1];
    check('事務局が一度だけ重複分を取り消す',$post($office,$cancel)['status']===303&&$post($office,$cancel)['status']===409);
    $history=$service->read(7,$dup);
    check('取消履歴・変更前の版・監査記録を保持',$history['review_state']==='cancelled'&&$history['cancelled_by']===7
        &&str_ends_with($history['cancellation_reason']," $id")&&!isset($service->read(1,$dup)['cancelled_by'])
        &&(int)$db->query("SELECT COUNT(*) FROM portal_club_intake_revisions WHERE intake_id=$dup AND row_version=2")->fetchColumn()===1
        &&(int)$db->query("SELECT COUNT(*) FROM portal_audit_events WHERE action='CLUB_DUPLICATE_CANCELLED' AND entity_id=$dup")->fetchColumn()===1);
    check('取消済みは未確認件数から除き履歴から検索可能',$close->state(2027)['pending_count']===$pending-1
        &&(int)$service->listing(7,true,2027,'cancelled')[0]['id']===$dup
        &&!in_array($dup,array_column($service->listing(7,true,2027,'renewal_review'),'id'))
        &&str_contains($owner->request($path.'?id='.$dup)['body'],'重複のため取消済み'));
    foreach(['update','link','return','issue'] as $operation){
        check('取消後の操作を拒否 '.$operation,$post($operation==='update'?$owner:$office,['action'=>$operation,'id'=>$dup,
            'row_version'=>3,'checked'=>'1','reason'=>'架空の確認']+$input)['status']===409);
    }
    check('元の申請・請求・送信記録を維持',$original===$protected());
    $billing=new \Jmrc\Billing\BillingService($db);$paymentOperation=bin2hex(random_bytes(24));$billing->confirm(7,$inv,30000,'fixture-intake-'.$id,$paymentOperation);
    $approved=(new \Jmrc\Club\ClubService($db,$cfg['data_key']))->approve(7,$cy);
    check('クラブの先行承認はできるがshadow資格は有効化しない',$approved['eligibility']['ready']&&!$approved['eligibility']['active']&&$db->query('SELECT source_mode FROM portal_years WHERE year=2027')->fetchColumn()==='shadow');
    $allocation=$db->prepare('SELECT id FROM portal_allocations WHERE operation_key=?');$allocation->execute([$paymentOperation]);$billing->reverse(7,(int)$allocation->fetchColumn(),bin2hex(random_bytes(24)),'架空訂正');
    check('先行承認後も入金訂正でreadyを取り消す',!(new \Jmrc\Club\ClubEligibility($db))->evaluate($cy)['ready']);
    $db->exec("INSERT INTO jmrc_affiliated_clubs(club_code,name,short_name,branch_name,format_status,join_date) VALUES('199991','既存ＡＢＣ　Ⅲ','既存Ⅲ','架空','架空','2020-01-01')");$legacyId=(int)$db->lastInsertId();
    // 追加候補も架空データ。区分6をJAF格式へ自動変換しないことをブラウザーで確認する。
    $db->exec("INSERT INTO jmrc_affiliated_clubs(club_code,name,short_name,branch_name,format_status,join_date) VALUES('199975','既存ＡＢＣ　Ⅲ公認補助','公認補助','架空','架空','2020-01-01'),('699974','既存ＡＢＣ　Ⅲ未判別補助','未判別補助','架空','架空','2020-01-01')");
    $db->exec('UPDATE jmrc_affiliated_clubs SET is_kinki_member=1 WHERE id='.$legacyId);
    $candidates=$service->candidates(1,'ＡＢＣ　Ⅲ');check('名簿外の近畿旧名称は候補に使わない',!in_array('legacy:'.$legacyId,array_column($candidates,'ref'),true));
    check('近畿以外の旧候補は資格根拠ではない参考情報として保持',in_array('legacy:'.($legacyId+1),array_column($candidates,'ref'),true));
    check('旧近畿候補のIDを直接送っても流用を拒否',$post($owner,array_replace($form,['jaf_number'=>'99991','request_key'=>bin2hex(random_bytes(24)),'registration_kind'=>'renewal','candidate_ref'=>'legacy:'.$legacyId]))['status']===422);
    check('候補検索でもローマ数字を英字に変換しない',!in_array('legacy:'.$legacyId,array_column($service->candidates(1,'ABC III'),'ref'),true));
    $renew=$post($owner,array_replace($form,['jaf_number'=>'27018','club_name'=>'関西医科大学自動車部','club_short'=>'KMUAC','jaf_kind'=>'associate','request_key'=>bin2hex(random_bytes(24)),'registration_kind'=>'renewal','candidate_ref'=>'']));$renew=json_decode($renew['body'],true);$rid=(int)$renew['id'];
    check('更新選択は事務局確認待ちで保存し権限を自動付与しない',$renew['review_state']==='renewal_review'&&$renew['club_year_id']===null&&(int)$renew['joining_yen']===0);
    check('更新の確認チェックなしは接続できない',$post($office,['action'=>'link','id'=>$rid,'row_version'=>1,'target_ref'=>'roster2026:327018','fixed_code'=>'27018'])['status']===409);
    $db->exec("INSERT INTO jmrc_affiliated_clubs(club_code,name,short_name,branch_name,format_status,join_date) VALUES('227018','架空ＡＢＣ　Ⅲ','候補','架空','架空','2020-01-01')");
    $candidate=(int)$db->lastInsertId();
    // 架空の旧台帳には同じ末尾5桁の他地区クラブと、名簿に載った対象クラブを用意する。
    $db->exec("UPDATE jmrc_affiliated_clubs SET club_code='327018' WHERE id=$legacyId");
    $choices=$office->request($path.'?q=99999&id='.$rid)['body'];
    check('照合欄に候補と一致理由を表示し自動接続しない',str_contains($choices,'id="target-hint"')&&str_contains($choices,'名称一致')&&str_contains($choices,'JAF番号一致'));
    preg_match('/<select id="target-ref"[^>]*>(.*?)<\/select>/s',$choices,$select);
    preg_match_all('/value="roster2026:([0-9]{6})"/',$select[1]??'',$options);
    $codes=array_column(\Jmrc\Club\ClubRoster::rows(),'code');
    check('更新照合は検索条件によらず公式90件だけでKMUACが先頭',count($options[1])===90&&!array_diff($codes,$options[1])&&$options[1][0]==='327018'&&str_contains($select[1],'KMUAC')&&!str_contains($select[1],'legacy:')&&!str_contains($select[1],' selected'));
    check('同じ5桁の別クラブも6桁ごとに残す',in_array('227089',$options[1],true)&&in_array('327089',$options[1],true));
    check('名簿外の他地区IDの直接送信を拒否',$post($office,['action'=>'link','id'=>$rid,'row_version'=>1,'target_ref'=>'legacy:'.$candidate,'fixed_code'=>'27018','checked'=>'1'])['status']===409);
    $db->exec("DELETE FROM jmrc_affiliated_clubs WHERE id=$candidate");
    $linked=$office->request($path,['action'=>'link','id'=>$rid,'row_version'=>1,'target_ref'=>'roster2026:327018','fixed_code'=>'27018','checked'=>'1','_csrf'=>identity($office)['csrf']]);
    check('接続完了と請求への案内を一度だけ表示',$linked['status']===303&&str_contains($office->request($path.'?id='.$rid)['body'],'年度登録に接続しました。')
        &&!str_contains($office->request($path.'?id='.$rid)['body'],'年度登録に接続しました。'));
    check('旧クラブは照合後にだけ新台帳へ接続',$linked['status']===303&&(int)$db->query('SELECT COUNT(*) FROM portal_clubs WHERE legacy_affiliated_id='.$legacyId)->fetchColumn()===1);
    $db->exec('UPDATE portal_bank_accounts SET enabled=0 WHERE id='.$bank);foreach($savedBanks as $b){$s=$db->prepare('UPDATE portal_bank_accounts SET enabled=? WHERE id=?');$s->execute([$b['enabled'],$b['id']]);}
    // 名簿の公開コードを使った隔離申請。申請者情報は架空とし、旧台帳には本物の行を複写しない。
    $sample=array_replace($input,['jaf_number'=>'30028','jaf_kind'=>'associate','registration_kind'=>'renewal','candidate_ref'=>'roster2026:330028','club_name'=>'架空名簿の接続確認','club_short'=>'架空確認']);
    $made=[];$addedClub=0;$addedYear=0;
    try{
        $m=$service->submit(2,2027,$sample,bin2hex(random_bytes(24)));$made[]=$m;
        check('名簿のみの候補で更新確認待ちになり入会金は不要',$m['review_state']==='renewal_review'&&(int)$m['joining_yen']===0&&$m['club_year_id']===null);
        try{$service->link(2,(int)$m['id'],1,0,'30028',true,0,'330028');check('名簿候補でも本人の照合接続不可',false);}catch(\Jmrc\Auth\HttpFailure $e){check('名簿候補でも本人の照合接続不可',$e->status===403);}
        $m=$service->link(7,(int)$m['id'],1,0,'30028',true,0,'330028');$addedYear=(int)$m['club_year_id'];$addedClub=(int)$db->query('SELECT club_id FROM portal_club_years WHERE id='.$addedYear)->fetchColumn();
        check('事務局照合後だけ名簿候補を別のポータル台帳へ接続',$m['review_state']==='linked'&&$addedClub>0&&(int)$db->query('SELECT COUNT(*) FROM jmrc_affiliated_clubs WHERE club_code=330028')->fetchColumn()===0);
        check('名簿から年度資格や代表権限を自動付与しない',!(new \Jmrc\Club\ClubEligibility($db))->evaluate($addedYear)['active']&&(int)$db->query('SELECT COUNT(*) FROM portal_user_role_grants WHERE scope_club_id='.$addedClub)->fetchColumn()===0);
        // 名簿選択の有無と住所だけが違う照合済み申請の再提出を再現する。
        $changed=array_replace($sample,['candidate_ref'=>'','rep_address'=>'変更した住所','contact_address'=>'変更した住所']);
        try{$service->submit(2,2027,$changed,bin2hex(random_bytes(24)));check('照合済み更新の再提出拒否',false);}
        catch(\Jmrc\Auth\HttpFailure $e){check('照合済み更新の再提出拒否',$e->status===409&&str_contains($e->getMessage(),'申請番号'.$m['id']));}
        $second=$service->submit(2,2027,array_replace($changed,['club_name'=>'別クラブ']),bin2hex(random_bytes(24)));$made[]=$second;
        try{$service->link(7,(int)$second['id'],1,0,'30028',true,0,'330028');check('固定5桁だけでは既存台帳へ結合しない',false);}catch(\Jmrc\Auth\HttpFailure $e){check('固定5桁だけでは既存台帳へ結合しない',$e->status===409);}
    }finally{
        foreach($made as $m){$db->exec('DELETE FROM portal_club_intake_revisions WHERE intake_id='.(int)$m['id']);$db->exec('DELETE FROM portal_club_intakes WHERE id='.(int)$m['id']);}
        if($addedYear){$db->exec('DELETE FROM portal_club_years WHERE id='.$addedYear);}
        foreach($made as $m){$db->exec('DELETE FROM portal_applications WHERE id='.(int)$m['application_id']);}
        if($addedClub){$db->exec('DELETE FROM portal_clubs WHERE id='.$addedClub);}
    }
    // N51: 申請時の空欄とJAF回答の追記を分け、番号の確定前には請求へ進めない。
    $biz=array_replace($form,['jaf_kind'=>'business','membership_kind'=>'supporting','jaf_number'=>'','request_key'=>bin2hex(random_bytes(24)),'bank_details'=>'架空の新口座']);
    unset($biz['jaf_confirmed']);
    foreach([['jaf_kind'=>'organization','jaf_confirmed'=>'1'],['membership_kind'=>'regular'],['jaf_number'=>'1234'],['jaf_number'=>'12Ⅲ45']] as $bad){
        check('N51 区分違いと不正な番号を拒否',$post($owner,array_replace($biz,$bad))['status']===422);
    }
    $pending=json_decode($post($owner,$biz)['body'],true);$bid=(int)$pending['id'];
    check('N51 JAF回答待ちは未接続、入会金なし',$pending['data']['jaf_number']===''&&$pending['club_year_id']===null&&(int)$pending['joining_yen']===0);
    $link=['action'=>'link','id'=>$bid,'row_version'=>1,'checked'=>'1'];
    check('N51 申請者の接続と事務局の空欄・桁不足を拒否',$post($owner,$link+['fixed_code'=>'00987'])['status']===403&&$post($office,$link)['status']===422&&$post($office,$link+['fixed_code'=>'1234'])['status']===422);
    check('N51 番号確定まで請求不可',$post($office,['action'=>'issue','id'=>$bid])['status']===409);
    $result=json_decode($post($office,$link+['fixed_code'=>'００９８７'])['body'],true);
    check('N51 JAF回答の先頭ゼロを保持し二重接続を拒否',$result['data']['jaf_number']==='00987'&&$result['club_year_id']&&$post($office,$link+['fixed_code'=>'00987'])['status']===409);
    check('N52 年度申請から送った口座は保存しない',!isset($result['data']['bank_details'])&&$db->query('SELECT bank_details_cipher FROM portal_club_years WHERE id='.(int)$result['club_year_id'])->fetchColumn()===null);
    // 旧形式で保存した架空の口座を使い、差し戻し、訂正、年度接続を通して保全を確認する。
    $legacyForm=array_replace($form,['request_key'=>bin2hex(random_bytes(24)),'jaf_number'=>'00988']);
    $oldId=(int)json_decode($post($owner,$legacyForm)['body'],true)['id'];
    $box=new \Jmrc\Card\SecretBox($cfg['data_key']);$oldData=Registration::normalize($legacyForm);$oldData['bank_details']='架空の旧口座';
    $db->prepare('UPDATE portal_club_intakes SET payload_cipher=? WHERE id=?')->execute([$box->seal(json_encode($oldData,JSON_THROW_ON_ERROR),'jmrc:club-intake:v1:'.$oldId),$oldId]);
    check('N52 本人と事務局の応答に旧口座を返さない',!str_contains($get($owner,$oldId)['body'],'bank_details')&&!str_contains($get($office,$oldId)['body'],'bank_details'));
    $post($office,['action'=>'return','id'=>$oldId,'row_version'=>1,'reason'=>'架空の訂正']);
    $post($owner,array_replace($legacyForm,['action'=>'update','id'=>$oldId,'row_version'=>2,'bank_details'=>'置換不可']));
    $oldCy=json_decode($post($office,['action'=>'link','id'=>$oldId,'row_version'=>3,'checked'=>'1'])['body'],true)['club_year_id'];
    check('N52 旧口座を訂正で上書きせず保全',$box->open($db->query('SELECT bank_details_cipher FROM portal_club_years WHERE id='.(int)$oldCy)->fetchColumn(),'jmrc:club-bank:v1')==='架空の旧口座');
    // 100件を超える架空申請だけを一時追加。暗号文は各IDに結び直し、検証後は全てrollbackする。
    $db->beginTransaction();
    try{
        $box=new \Jmrc\Card\SecretBox($cfg['data_key']);$fixture=Registration::normalize($input);
        for($n=0;$n<105;$n++){
            $s=$db->prepare("INSERT INTO portal_applications(kind,applicant_user_id,year,status,request_key,submitted_at) VALUES('club',2,2027,'submitted',?,UTC_TIMESTAMP(6))");$s->execute([bin2hex(random_bytes(24))]);$app=(int)$db->lastInsertId();
            $s=$db->prepare("INSERT INTO portal_club_intakes(application_id,applicant_user_id,year,registration_kind,jaf_kind,membership_kind,annual_yen,joining_yen,category_digit,payload_cipher,payload_hmac,review_state) SELECT ?,2,year,registration_kind,jaf_kind,membership_kind,annual_yen,joining_yen,category_digit,payload_cipher,payload_hmac,'submitted' FROM portal_club_intakes WHERE id=?");$s->execute([$app,$id]);$new=(int)$db->lastInsertId();
            $s=$db->prepare('UPDATE portal_club_intakes SET payload_cipher=? WHERE id=?');$s->execute([$box->seal(json_encode($fixture,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'jmrc:club-intake:v1:'.$new),$new]);
        }
        $expected=array_map('intval',$db->query("SELECT id FROM portal_club_intakes WHERE applicant_user_id=2 AND year=2027 AND review_state='submitted' ORDER BY id DESC")->fetchAll(PDO::FETCH_COLUMN));
        $first=$service->listing(2,false,2027,'submitted');$second=$service->listing(2,false,2027,'submitted',(int)$first[99]['id']);
        $actual=array_map(static fn($x)=>(int)$x['id'],[...$first,...$second]);
        check('100件を超える申請も重複や取りこぼしなく取得',count($first)===100&&$actual===$expected&&count(array_unique($actual))===count($actual));
        check('古い申請のページでも別人の申請は表示しない',count(array_filter([...$first,...$second],static fn($x)=>(int)$x['applicant_user_id']!==2))===0);
        check('状況の絞込を件数制限より前に適用',$service->listing(2,false,2027,'returned')===[]);
        check('事務局は同じ絞込で申請を確認できる',count($service->listing(7,true,2027,'submitted'))===100);
    }finally{$db->rollBack();}
    $s=$db->prepare('UPDATE portal_years SET source_mode=?,club_open_at=?,club_close_at=?,valid_until=? WHERE year=2027');$s->execute([$savedYear['source_mode'],$savedYear['club_open_at'],$savedYear['club_close_at'],$savedYear['valid_until']]);
    // 旧クラブへの追加は架空候補3件だけ。それ以外のentry・料金・イベント・ユーザーは不変。
    $after=$db->query('CHECKSUM TABLE jmrc_entries,jmrc_entry_fees,jmrc_events,jmrc_annual_memberships,users')->fetchAll(PDO::FETCH_ASSOC);
    check('新しい申請・請求でも既存エントリーとユーザーを変更しない',$after===array_slice($legacy,0,5));
})();
