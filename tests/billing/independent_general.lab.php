<?php
// Path: tests/billing/independent_general.lab.php
// N70～N72。認証試験を終えた架空DBの使い捨て複製でのみ、所属なしから初回承認まで検証する。
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('JMRC_DISPOSABLE_COPY')!=='yes'){exit(1);}
require '/srv/auth/src/bootstrap.php';
restore_exception_handler();
$db=jmrc_db();
if($db->query('SELECT DATABASE()')->fetchColumn()!=='jmrckinki_auth_lab'){exit(1);}
$fixture=new PDO('mysql:host=db;dbname=jmrckinki_auth_lab;charset=utf8mb4','lab_fixture','lab_fixture_only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$year=(int)gmdate('Y')+1;
$fixture->exec("UPDATE portal_years SET valid_from=UTC_TIMESTAMP()-INTERVAL 2 DAY,member_self_open_at=UTC_TIMESTAMP()-INTERVAL 1 DAY,source_mode='portal' WHERE year=$year");
$cfg=jmrc_auth_config();
$service=new \Jmrc\Membership\MembershipService($db,$cfg);
$cards=new \Jmrc\Card\CardService($db,$cfg);
$billing=new \Jmrc\Billing\BillingService($db);
$eligibility=new \Jmrc\Billing\Eligibility($db);
$check=static function(string $name,bool $test):void{
    if(!$test){throw new RuntimeException($name);}
    echo "PASS ".$name."\n";
};
$reject=static function(string $name,callable $fn,int $status)use($check):void{
    try{$fn();$check($name,false);}catch(\Jmrc\Auth\HttpFailure $err){$check($name,$err->status===$status);}
};
$key=bin2hex(random_bytes(24));
$fields=['last_name'=>'架空','first_name'=>'花子','address'=>'試験町1','postcode'=>'5300001','phone'=>'0600000000','competition_type'=>'国内B','official_type'=>'なし'];
$submit=static fn(int $club)=>$service->submitGeneral(99070,$year,$club,99070,$key,$fields);
$id=(int)$submit(0)['id'];
$check('所属先を推測せず申請できる',!$eligibility->evaluate($id)['active'] && (int)$fixture->query("SELECT COUNT(*) FROM portal_affiliations WHERE membership_id=$id")->fetchColumn()===0);
$invoice=$billing->issue(99070,$id);
$iid=(int)$invoice['id'];
$billing->confirm(7,$iid,(int)$invoice['amount_yen'],'N70-LAB',bin2hex(random_bytes(24)));
$state=$eligibility->evaluate($id);
$check('全額で個人のみ有効',$state['active'] && !$state['affiliation_active']);
$card=$cards->issue(99070,$id);
$token=substr($card['qr_url'],strrpos($card['qr_url'],'#')+1);
$check('末尾000000で本人証とQRを発行',$card['member_number']==='FOLLOWUP99070-G-000000' && $cards->verify($token));
$reject('他人の初回所属依頼を拒否',fn()=>$service->requestFirstClub(7,$id,101),404);
$service->requestFirstClub(99070,$id,101);
$reject('同じ初回依頼の重複を拒否',fn()=>$service->requestFirstClub(99070,$id,101),409);
$check('確認待ちでも資格と番号を維持',$cards->verify($token)&&!$eligibility->evaluate($id)['affiliation_active']);
$check('所属の追加後も元申請を再送可能',$submit(0)['replayed']);
$reject('再送で所属を書き換えない',fn()=>$submit(101),409);
$service->approveGeneral(7,$id);
$check('承認後は旧QRが失効',!$cards->verify($token));
$after=$cards->issue(99070,$id);
$check('クラブコードと所属を反映',$after['member_number']==='FOLLOWUP99070-G-100001'&&$eligibility->evaluate($id)['affiliation_active']);
$check('再請求なし',(int)$billing->issue(99070,$id)['id']===$iid);
$allocation=$fixture->query("SELECT a.id FROM portal_allocations a JOIN portal_membership_charges c ON c.invoice_line_id=a.invoice_line_id WHERE c.invoice_id=$iid")->fetchColumn();
$billing->reverse(7,(int)$allocation,bin2hex(random_bytes(24)),'隔離試験の訂正');
$check('入金訂正で個人と所属を無効化',!$eligibility->evaluate($id)['active']&&!$eligibility->evaluate($id)['affiliation_active']);
