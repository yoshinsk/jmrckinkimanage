<?php
// Path: tests/club/club_joining_http.php
// 機能: 合成クラブ・任意時計・確認時刻でN29/N30の期限、追加請求、訂正、競合、権限、GET不変を検証する。
declare(strict_types=1);
(function()use($db):void{
    $cfg=jmrc_auth_config();$billing=new \Jmrc\Billing\BillingService($db);$service=new \Jmrc\Club\ClubIntakeService($db,$cfg);
    $saved=$db->query('SELECT source_mode,club_open_at,club_close_at FROM portal_years WHERE year=2027')->fetch(PDO::FETCH_ASSOC);
    $db->exec("UPDATE portal_years SET source_mode='shadow',club_open_at=UTC_TIMESTAMP()-INTERVAL 1 DAY,club_close_at=UTC_TIMESTAMP()+INTERVAL 10 DAY WHERE year=2027");
    $banks=$db->query("SELECT id,enabled FROM portal_bank_accounts WHERE purpose_code='club_fee'")->fetchAll(PDO::FETCH_ASSOC);$db->exec("UPDATE portal_bank_accounts SET enabled=0 WHERE purpose_code='club_fee'");
    $bank=(new \Jmrc\Bank\BankMasterService($db,$cfg))->saveAccount(7,['purpose_code'=>'club_fee','year'=>'2027','display_name'=>'架空追加請求口座','details'=>'架空ゆうちょ 普通0000000','enabled'=>'1','reason'=>'隔離N29/N30試験']);
    $legacy=$db->query('CHECKSUM TABLE users,entrants,clubs,jmrc_events,jmrc_entries,jmrc_entry_fees')->fetchAll(PDO::FETCH_ASSOC);
    $make=static function(string $code,string $category='organization',string $membership='regular')use($db,$service,$billing):array{
        $in=array_fill_keys(array_keys(\Jmrc\Club\ClubRegistrationData::LABELS),'架空');$in=array_replace($in,['club_name'=>'架空期限'.$code,'club_short'=>'期限'.$code,'jaf_number'=>$code,'registration_kind'=>'new','jaf_kind'=>$category,'membership_kind'=>$membership,'region'=>'27','company'=>'','same_contact'=>'1','club_postcode'=>'0000000','rep_postcode'=>'0000000','rep_email'=>'club@example.invalid']);
        $r=$service->submit(2,2027,$in,bin2hex(random_bytes(24)));$r=$service->link(7,(int)$r['id'],1,0,$code,true);
        // fixture管理接続だけで更新の金額状態を用意する。本番への移行・利用者入力の受入れは行わない。
        $db->exec("UPDATE portal_club_intakes SET registration_kind='renewal',joining_yen=0 WHERE id=".(int)$r['id']);
        $r['invoice']=$billing->issueClub(2,(int)$r['club_year_id']);return $r;
    };
    $at=static fn(string $s)=>new DateTimeImmutable($s);
    $before=$at('2027-03-31T23:59:59.999999+09:00');$after=$at('2027-04-01T00:00:00+09:00');
    $reject=static function(string $name,callable $fn,int $status=409):void{try{$fn();check($name,false);}catch(\Jmrc\Auth\HttpFailure $e){check($name,$e->status===$status);}};
    $stamp=static function(int $payment,string $time)use($db):void{$s=$db->prepare('UPDATE portal_payments SET confirmed_at=? WHERE id=?');$s->execute([$time,$payment]);$s=$db->prepare('UPDATE portal_allocations SET created_at=? WHERE payment_id=?');$s->execute([$time,$payment]);};
    $a=$make('88861');$cy=(int)$a['club_year_id'];$inv=(int)$a['invoice']['id'];
    $reject('期限直前は追加請求を作らない',fn()=>$billing->issueClubJoining(7,$cy,$before));
    check('4月1日0時から不足更新に追加入会金が必要',(new \Jmrc\Club\ClubEligibility($db))->evaluate($cy,$after)['joining_required_yen']===10000);
    $payment=$billing->confirm(7,$inv,20000,'JOIN-LATE',bin2hex(random_bytes(24)));$stamp((int)$payment['payment_id'],'2027-03-31 15:00:00.000000');
    check('確認が期限ちょうどなら免除しない',!(new \Jmrc\Club\ClubEligibility($db))->evaluate($cy,$after)['paid']);
    $original=$db->query('SELECT * FROM portal_invoices WHERE id='.$inv)->fetch(PDO::FETCH_ASSOC);$originalAlloc=$db->query('SELECT * FROM portal_allocations WHERE payment_id='.(int)$payment['payment_id'])->fetchAll(PDO::FETCH_ASSOC);
    $reject('申請者の自己追加請求を拒否',fn()=>$billing->issueClubJoining(2,$cy,$after),403);
    $extra=$billing->issueClubJoining(7,$cy,$after);$extraId=(int)$extra['id'];
    check('追加分だけ別請求し元請求と入金を保持',(int)$extra['amount_yen']===10000&&$db->query('SELECT * FROM portal_invoices WHERE id='.$inv)->fetch(PDO::FETCH_ASSOC)===$original&&$db->query('SELECT * FROM portal_allocations WHERE payment_id='.(int)$payment['payment_id'])->fetchAll(PDO::FETCH_ASSOC)===$originalAlloc);
    check('再実行でも追加請求は1件',(int)$billing->issueClubJoining(7,$cy,$after)['id']===$extraId&&(int)$db->query('SELECT COUNT(*) FROM portal_club_joining_charges WHERE club_year_id='.$cy)->fetchColumn()===1);
    $billing->confirm(7,$extraId,4000,'JOIN-PART',bin2hex(random_bytes(24)));check('追加分の一部入金で有効化しない',!(new \Jmrc\Club\ClubEligibility($db))->evaluate($cy,$after)['paid']);
    $full=$billing->confirm(7,$extraId,6000,'JOIN-FULL',bin2hex(random_bytes(24)));check('元請求と追加請求の両方の満額で入金済み',(new \Jmrc\Club\ClubEligibility($db))->evaluate($cy,$after)['paid']);
    $approved=(new \Jmrc\Club\ClubService($db))->approve(7,$cy);check('満額後の年度承認でもshadowは資格有効にしない',$approved['eligibility']['ready']&&!$approved['eligibility']['active']);
    $allocation=(int)$db->query('SELECT id FROM portal_allocations WHERE payment_id='.(int)$full['payment_id'].' AND amount_yen>0')->fetchColumn();$billing->reverse(7,$allocation,bin2hex(random_bytes(24)),'架空入金の訂正');
    check('追加分の入金訂正で資格を再判定し無効へ',!(new \Jmrc\Club\ClubEligibility($db))->evaluate($cy,$after)['paid']&&$db->query('SELECT status FROM portal_club_years WHERE id='.$cy)->fetchColumn()==='pending');
    $b=$make('88862');$p=$billing->confirm(7,(int)$b['invoice']['id'],20000,'JOIN-TIMELY',bin2hex(random_bytes(24)));$stamp((int)$p['payment_id'],'2027-03-31 14:59:59.999999');
    check('3月31日末までの全額確認なら4月以降も免除',(new \Jmrc\Club\ClubEligibility($db))->evaluate((int)$b['club_year_id'],$after)['joining_required_yen']===0);
    $reject('期限内完了への追加請求を拒否',fn()=>$billing->issueClubJoining(7,(int)$b['club_year_id'],$after));
    $paidId=(int)$p['payment_id'];$al=(int)$db->query('SELECT id FROM portal_allocations WHERE payment_id='.$paidId.' AND amount_yen>0')->fetchColumn();$op=bin2hex(random_bytes(24));$billing->reverse(7,$al,$op,'期限後の架空訂正');$s=$db->prepare('UPDATE portal_allocations SET created_at=? WHERE operation_key=?');$s->execute(['2027-04-02 00:00:00',$op]);
    $short=(new \Jmrc\Club\ClubEligibility($db))->evaluate((int)$b['club_year_id'],new DateTimeImmutable('2027-04-03T00:00:00+09:00'));
    check('N37 期限後訂正でも免除を維持し年会費不足だけ無効',$short['joining_required_yen']===0&&!$short['paid']&&!$short['renewal_review_required']);
    $op=bin2hex(random_bytes(24));$billing->reallocate(7,(int)$b['invoice']['id'],$paidId,20000,$op);$s->execute(['2027-04-02 01:00:00',$op]);
    $review=(new \Jmrc\Club\ClubEligibility($db))->evaluate((int)$b['club_year_id'],new DateTimeImmutable('2027-04-03T00:00:00+09:00'));
    check('N37 不足分の再確認後は免除のまま満額へ戻る',!$review['renewal_review_required']&&$review['paid']&&$review['joining_required_yen']===0);
    $reject('N37 免除維持のクラブに追加請求を作らない',fn()=>$billing->issueClubJoining(7,(int)$b['club_year_id'],new DateTimeImmutable('2027-04-03T00:00:00+09:00')));
    $c=$make('88863');$p=$billing->confirm(7,(int)$c['invoice']['id'],10000,'JOIN-TIMELY-PART',bin2hex(random_bytes(24)));$stamp((int)$p['payment_id'],'2027-03-30 00:00:00');
    check('期限内一部入金だけでは免除しない',(new \Jmrc\Club\ClubEligibility($db))->evaluate((int)$c['club_year_id'],$after)['joining_required_yen']===10000);
    $business=$make('88865','business','supporting');$p=$billing->confirm(7,(int)$business['invoice']['id'],50000,'JOIN-BUSINESS',bin2hex(random_bytes(24)));$stamp((int)$p['payment_id'],'2027-03-31 14:59:59');
    $al=(int)$db->query('SELECT id FROM portal_allocations WHERE payment_id='.(int)$p['payment_id'].' AND amount_yen>0')->fetchColumn();$op=bin2hex(random_bytes(24));$billing->reverse(7,$al,$op,'入会金不要の区分の訂正');$s=$db->prepare('UPDATE portal_allocations SET created_at=? WHERE operation_key=?');$s->execute(['2027-04-02 00:00:00',$op]);$op=bin2hex(random_bytes(24));$billing->reallocate(7,(int)$business['invoice']['id'],(int)$p['payment_id'],50000,$op);$s->execute(['2027-04-02 01:00:00',$op]);
    $noJoin=(new \Jmrc\Club\ClubEligibility($db))->evaluate((int)$business['club_year_id'],new DateTimeImmutable('2027-04-03T00:00:00+09:00'));
    check('元々入会金不要の区分は期限後の免除取消検討から除外',$noJoin['joining_required_yen']===0&&!$noJoin['renewal_review_required']&&$noJoin['paid']);
    $split=$make('88866');$splitCy=(int)$split['club_year_id'];$splitBase=(int)$split['invoice']['id'];$splitExtra=(int)$billing->issueClubJoining(7,$splitCy,$after)['id'];
    $single=$billing->confirm(7,$splitBase,30000,'ONE-TRANSFER-30000',bin2hex(random_bytes(24)));$singleId=(int)$single['payment_id'];
    $stamp($singleId,'2027-04-02 00:00:00');
    $reject('N38 代表本人による分割を拒否',fn()=>$billing->splitClubPayment(2,$splitExtra,$singleId,10000,bin2hex(random_bytes(24))),403);
    $reject('N38 他クラブの振込を転用できない',fn()=>$billing->splitClubPayment(7,$extraId,$singleId,10000,bin2hex(random_bytes(24))));
    $otherBank=(int)$db->query('SELECT id FROM portal_bank_accounts WHERE id<>'.(int)$bank['id'].' LIMIT 1')->fetchColumn();
    $db->exec('UPDATE portal_invoices SET account_id='.$otherBank.' WHERE id='.$splitExtra);
    $reject('N38 同じクラブでも2請求の口座違いは拒否',fn()=>$billing->splitClubPayment(7,$splitExtra,$singleId,10000,bin2hex(random_bytes(24))));
    $db->exec('UPDATE portal_invoices SET account_id='.(int)$bank['id'].' WHERE id='.$splitExtra);
    $oldPayments=$db->query('CHECKSUM TABLE portal_payments')->fetchAll(PDO::FETCH_ASSOC);$op=bin2hex(random_bytes(24));
    $billing->splitClubPayment(7,$splitExtra,$singleId,4000,$op);$billing->splitClubPayment(7,$splitExtra,$singleId,4000,$op);
    check('N38 同一操作の再送で分割額を二重計上しない',(int)$db->query('SELECT SUM(amount_yen) FROM portal_allocations WHERE payment_id='.$singleId.' AND invoice_line_id=(SELECT invoice_line_id FROM portal_club_joining_charges WHERE club_year_id='.$splitCy.')')->fetchColumn()===4000);
    check('N38 分割で銀行入金自体を増やさない',$oldPayments===$db->query('CHECKSUM TABLE portal_payments')->fetchAll(PDO::FETCH_ASSOC));
    $reject('N38 再送キーの金額改変を拒否',fn()=>$billing->splitClubPayment(7,$splitExtra,$singleId,5000,$op));
    $reject('N38 未充当額以上を振り分けない',fn()=>$billing->splitClubPayment(7,$splitExtra,$singleId,7000,bin2hex(random_bytes(24))),422);
    check('N38 追加分の一部充当だけでは資格未完了',!(new \Jmrc\Club\ClubEligibility($db))->evaluate($splitCy,$after)['paid']);
    $splitStart=microtime(true)+0.3;$splitWorkers=[];
    for($k=0;$k<2;$k++){$proc=proc_open([PHP_BINARY,'/srv/tests/concurrent_split.php',(string)$splitStart,(string)$splitExtra,(string)$singleId],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);fclose($pipes[0]);$splitWorkers[]=[$proc,$pipes];}
    $statuses=[];foreach($splitWorkers as [$proc,$pipes]){$out=json_decode(stream_get_contents($pipes[1]),true);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);check('N38 別接続の分割試験が正常終了',proc_close($proc)===0&&$err==='');$statuses[]=$out['status'];}sort($statuses);
    check('N38 同じ未充当額の同時使用は1件だけ成功',$statuses===[200,422]);
    check('N38 元請求と追加分の合計満額だけ入金完了',(new \Jmrc\Club\ClubEligibility($db))->evaluate($splitCy,$after)['paid']);
    $splitAl=(int)$db->query('SELECT id FROM portal_allocations WHERE payment_id='.$singleId.' AND amount_yen=6000')->fetchColumn();$billing->reverse(7,$splitAl,bin2hex(random_bytes(24)),'架空の分割充当を訂正');
    check('N38 分割した充当の訂正で資格を再判定',!(new \Jmrc\Club\ClubEligibility($db))->evaluate($splitCy,$after)['paid']);
    $race=$make('88864');$start=microtime(true)+0.3;$workers=[];
    for($i=0;$i<2;$i++){$proc=proc_open([PHP_BINARY,'/srv/tests/concurrent_joining.php',(string)$start,(string)$race['club_year_id']],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);fclose($pipes[0]);$workers[]=[$proc,$pipes];}
    $ids=[];foreach($workers as [$proc,$pipes]){$row=json_decode(stream_get_contents($pipes[1]),true);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);check('別接続の追加請求が正常終了',proc_close($proc)===0&&$err===''&&$row['status']===200);$ids[]=$row['id'];}
    check('同時実行も同じ追加請求1件',$ids[0]===$ids[1]&&(int)$db->query('SELECT COUNT(*) FROM portal_club_joining_charges WHERE club_year_id='.(int)$race['club_year_id'])->fetchColumn()===1);
    $owner=new Browser();$owner->login(2);$other=new Browser();$other->login(8);$office=new Browser();$office->login(7);
    $splitUrl='/manage/club-finance.php?intake='.(int)$split['id'].'&charge=joining';$page=$office->request($splitUrl);check('N38 まとめ振込の手順と元入金を表示',$page['status']===200&&str_contains($page['body'],'まとめ振込を2つの請求へ分ける')&&str_contains($page['body'],'ONE-TRANSFER-30000'));
    $splitPost=['intake'=>$split['id'],'charge'=>'joining','action'=>'split','payment'=>$singleId,'amount'=>'6000','operation'=>bin2hex(random_bytes(24)),'_csrf'=>identity($office)['csrf']];
    check('N38 確認欄なしの操作を拒否',$office->request('/manage/club-finance.php?format=json',$splitPost)['status']===422);
    $splitPost['split_checked']='1';check('N38 CSRF付きの手動分割で満額へ戻る',$office->request('/manage/club-finance.php?format=json',$splitPost)['status']===200&&(new \Jmrc\Club\ClubEligibility($db))->evaluate($splitCy,$after)['paid']);
    $held=(new \Jmrc\Club\ClubOperations($db,array_replace($cfg,['club_intake_enabled'=>false])));
    $reject('N38 受付保留時の分割も拒否',fn()=>$held->execute(7,(int)$split['id'],'split',$splitPost),503);
    $rows=$db->query('CHECKSUM TABLE portal_invoices,portal_club_charges,portal_club_joining_charges,portal_payments,portal_allocations')->fetchAll(PDO::FETCH_ASSOC);
    $url='/manage/club-finance.php?intake='.(int)$a['id'].'&charge=joining';$get=$owner->request($url.'&format=json');$body=json_decode($get['body'],true);
    check('本人は追加請求を選択し元請求も保持',$get['status']===200&&(int)$body['record']['invoice']['id']===$extraId&&(int)$body['record']['invoices']['annual']['id']===$inv);
    check('別クラブの追加請求を照会できない',$other->request($url)['status']===403);
    check('任意の請求種別・CSRFなし操作を拒否',$owner->request('/manage/club-finance.php?intake='.(int)$a['id'].'&charge=other')['status']===422&&$office->request('/manage/club-finance.php',['intake'=>$a['id'],'action'=>'issue_joining'])['status']===400);
    check('GETだけで請求・入金を変更しない',$rows===$db->query('CHECKSUM TABLE portal_invoices,portal_club_charges,portal_club_joining_charges,portal_payments,portal_allocations')->fetchAll(PDO::FETCH_ASSOC));
    $reject('受付保留中の追加請求も拒否',fn()=>(new \Jmrc\Club\ClubOperations($db,array_replace($cfg,['club_intake_enabled'=>false])))->execute(7,(int)$a['id'],'issue_joining',[]),503);
    check('追加請求で既存エントリーとアカウントを変更しない',$legacy===$db->query('CHECKSUM TABLE users,entrants,clubs,jmrc_events,jmrc_entries,jmrc_entry_fees')->fetchAll(PDO::FETCH_ASSOC));
    require_once '/srv/tests/ClubJoiningDatabase.php';$migration=new \Jmrc\Deployment\ClubJoiningDatabase($db,'jmrckinki_auth_lab','auth_runtime','%');$hasData=$migration->snapshot();
    try{$migration->rollback(['before'=>$hasData,'after'=>$hasData]);check('追加請求があるDBの撤去を拒否',false);}catch(RuntimeException $e){check('追加請求があるDBの撤去を拒否',$hasData['rows']>0&&$migration->snapshot()===$hasData);}
    $db->exec('UPDATE portal_bank_accounts SET enabled=0 WHERE id='.(int)$bank['id']);foreach($banks as $row){$s=$db->prepare('UPDATE portal_bank_accounts SET enabled=? WHERE id=?');$s->execute([$row['enabled'],$row['id']]);}
    $s=$db->prepare('UPDATE portal_years SET source_mode=?,club_open_at=?,club_close_at=? WHERE year=2027');$s->execute(array_values($saved));
})();
