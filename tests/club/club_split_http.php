<?php
// Path: tests/club/club_split_http.php
// 機能: 内部コンテナの架空データだけで、更新開始前の提出・変更・照合・直接請求・承認を拒否し、新規・再加入と既存履歴を維持する。
declare(strict_types=1);
if(PHP_SAPI!=='cli'||!is_file('/srv/tests/run_http.php')){exit(1);}
define('JMRC_HTTP_HELPERS_ONLY',true);require '/srv/tests/run_http.php';
set_exception_handler(static function(Throwable $e):void{global $results;fwrite(STDERR,'Split test failed: '.$e->getMessage().' / last: '.($results?end($results)['case']:'none')."\n");exit(1);});
$results=[];$db=new PDO('mysql:host=db;dbname=jmrckinki_auth_lab;charset=utf8mb4','lab_fixture','lab_fixture_only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("SET time_zone='+00:00'");
$configPath='/srv/private/auth.config.php';$original=file_get_contents($configPath);$cfg=require $configPath;
$saved=$db->query('SELECT club_open_at,club_close_at,source_mode FROM portal_years WHERE year=2027')->fetch(PDO::FETCH_ASSOC);
$legacy=$db->query('CHECKSUM TABLE users,entrants,clubs,jmrc_entries,jmrc_entry_fees,jmrc_events,jmrc_annual_memberships')->fetchAll(PDO::FETCH_ASSOC);
$tables=$db->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE' AND table_name NOT IN ('audit_logs','portal_audit_events') ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
$fingerprint=static fn()=>$db->query('CHECKSUM TABLE '.implode(',',array_map(static fn($n)=>'`'.$n.'`',$tables)))->fetchAll(PDO::FETCH_ASSOC);
$reject=static function(string $name,callable $call)use($fingerprint):void{
    $before=$fingerprint();try{$out=$call();$status=$out['status']??0;}catch(\Jmrc\Auth\HttpFailure $e){$status=$e->status;}
    check($name,$status===422);check($name.' 業務表不変',$before===$fingerprint());
};
try{
    $cfg['club_renewal_open_at'][2027]=(new DateTimeImmutable('+1 day',new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
    file_put_contents($configPath,"<?php return ".var_export($cfg,true).";\n");
    $db->exec("UPDATE portal_years SET source_mode='shadow',club_open_at=UTC_TIMESTAMP()-INTERVAL 1 DAY,club_close_at=UTC_TIMESTAMP()+INTERVAL 40 DAY WHERE year=2027");
    $owner=new Browser();$owner->login(1);$office=new Browser();$office->login(7);
    $in=array_fill_keys(array_keys(\Jmrc\Club\ClubRegistrationData::LABELS),'架空分離試験');
    $in=array_replace($in,['club_name'=>'架空分離Ⅲ','club_short'=>'SPLITⅢ','jaf_number'=>'99781','registration_kind'=>'new','jaf_kind'=>'associate_org','membership_kind'=>'regular','region'=>'27','company'=>'','same_contact'=>'1','club_postcode'=>'0000000','rep_postcode'=>'0000000','rep_email'=>'split@example.invalid','candidate_ref'=>'']);
    $path='/manage/club-register.php?format=json';$post=static fn(array $extra=[])=>$owner->request($path,array_replace($in,['action'=>'submit','jaf_confirmed'=>'1','year'=>'2027','request_key'=>bin2hex(random_bytes(24)),'_csrf'=>identity($owner)['csrf']],$extra));
    // 回帰試験は複数年度を作るため、既存申請の年度で2027年度を明示して表示を確認する。
    $new=$post();$r=json_decode($new['body'],true,512,JSON_THROW_ON_ERROR);$id=(int)$r['id'];
    $page=json_decode($owner->request($path.'&id='.$id)['body'],true,512,JSON_THROW_ON_ERROR);
    check('受付分離 HTTPは新規・再加入だけ提出可能',$page['open_by_kind']===['new'=>true,'rejoin'=>true,'renewal'=>false]);
    check('受付分離 HTMLで更新開始と新規受付を説明',str_contains($owner->request('/manage/club-register.php')['body'],'登録方法ごとの受付状況'));
    $reject('受付分離 更新開始前の直接POST',fn()=>$post(['registration_kind'=>'renewal']));
    $service=new \Jmrc\Club\ClubIntakeService($db,$cfg);
    $reject('受付分離 更新開始前のサービス直接提出',fn()=>$service->submit(1,2027,array_replace($in,['registration_kind'=>'renewal']),bin2hex(random_bytes(24))));
    check('受付分離 新規はshadowのまま提出',$new['status']===200&&$r['registration_kind']==='new'&&$r['joining_yen']==10000);
    $reject('受付分離 新規から更新へ直接訂正',fn()=>$service->update(1,$id,1,array_replace($in,['registration_kind'=>'renewal'])));
    $rejoin=$post(['registration_kind'=>'rejoin','jaf_number'=>'99782']);$rr=json_decode($rejoin['body'],true,512,JSON_THROW_ON_ERROR);
    check('受付分離 旧保存値rejoinと入会金を保持',$rejoin['status']===200&&$rr['registration_kind']==='rejoin'&&$rr['joining_yen']==10000);
    $db->exec("UPDATE portal_club_intakes SET registration_kind='renewal' WHERE id=$id");
    $reject('受付分離 保存済み更新を開始前に事務局接続',fn()=>$service->link(7,$id,1,0,'99781',true));
    $db->exec("UPDATE portal_club_intakes SET registration_kind='new' WHERE id=$id");
    $linked=$service->link(7,$id,1,0,'99781',true);$cy=(int)$linked['club_year_id'];
    check('受付分離 新規を事務局照合できる',$linked['review_state']==='linked'&&$cy>0);
    $db->exec("UPDATE portal_club_intakes SET registration_kind='renewal' WHERE id=$id");
    $reject('受付分離 更新開始前の請求直接呼出し',fn()=>(new \Jmrc\Billing\BillingService($db))->issueClub(7,$cy));
    $reject('受付分離 更新開始前の承認直接呼出し',fn()=>(new \Jmrc\Club\ClubService($db))->approve(7,$cy));
    $db->exec("UPDATE portal_club_intakes SET registration_kind='new' WHERE id=$id");
    $invoice=(new \Jmrc\Billing\BillingService($db))->issueClub(7,$cy);
    check('受付分離 新規請求は一意で再送しても同一',(int)$invoice['id']===(int)(new \Jmrc\Billing\BillingService($db))->issueClub(7,$cy)['id']);
    $key=bin2hex(random_bytes(24));$repeat=['request_key'=>$key,'jaf_number'=>'99783'];$replay=$post($repeat);$replay2=$post($repeat);
    check('受付分離 先行受付の再送は同一申請',json_decode($replay['body'],true)['id']===json_decode($replay2['body'],true)['id']&&json_decode($replay2['body'],true)['replayed']);
    $cfg['club_renewal_open_at'][2027]='2000-01-01 00:00:00.000000';file_put_contents($configPath,"<?php return ".var_export($cfg,true).";\n");
    check('受付分離 更新開始後は同じHTTP入口で提出',$post(['registration_kind'=>'renewal','jaf_number'=>'99784'])['status']===200);
    $cfg['club_renewal_open_at']=[];file_put_contents($configPath,"<?php return ".var_export($cfg,true).";\n");
    $reject('受付分離 更新の日時未設定は停止',fn()=>$post(['registration_kind'=>'renewal']));
    check('受付分離 更新未設定でも新規を停止しない',$post(['jaf_number'=>'99785'])['status']===200);
}finally{
    file_put_contents($configPath,$original);
    $q=$db->prepare('UPDATE portal_years SET club_open_at=?,club_close_at=?,source_mode=? WHERE year=2027');$q->execute(array_values($saved));
}
check('受付分離 既存アカウント・パスワード・エントリー・ダート設定不変',$legacy===$db->query('CHECKSUM TABLE users,entrants,clubs,jmrc_entries,jmrc_entry_fees,jmrc_events,jmrc_annual_memberships')->fetchAll(PDO::FETCH_ASSOC));
echo json_encode(['status'=>'PASS','cases'=>$results,'fixture_only'=>true,'production_changed'=>false],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
