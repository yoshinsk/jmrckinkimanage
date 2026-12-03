<?php
// Path: tests/club/club_duties_http.php
// 機能: 架空の事務局・運営委員・承認者で、クラブの職務分担、直POST、兼任の自己承認、失効、既存記録の保持を検証する。
declare(strict_types=1);
(function()use($db):void{
    $cfg=jmrc_auth_config();$service=new \Jmrc\Club\ClubIntakeService($db,$cfg);$billing=new \Jmrc\Billing\BillingService($db);$clubs=new \Jmrc\Club\ClubService($db);$duties=new \Jmrc\Club\ClubDuties($db);
    $saved=$db->query('SELECT source_mode,club_open_at,club_close_at FROM portal_years WHERE year=2027')->fetch(PDO::FETCH_ASSOC);
    $db->exec("UPDATE portal_years SET source_mode='shadow',club_open_at=UTC_TIMESTAMP()-INTERVAL 1 DAY,club_close_at=UTC_TIMESTAMP()+INTERVAL 10 DAY WHERE year=2027;
        INSERT IGNORE INTO portal_roles(code,name) VALUES('COMMITTEE','架空運営委員');
        INSERT IGNORE INTO portal_role_permissions(role_id,permission_code) SELECT r.id,p.permission_code FROM portal_roles r CROSS JOIN portal_role_permissions p WHERE r.code IN ('APPROVER','COMMITTEE') AND p.role_id=1");
    foreach([90241=>'OFFICE',90242=>'APPROVER',90243=>'COMMITTEE'] as $id=>$role){
        $st=$db->prepare("INSERT INTO users(id,role_id,email,email_verified,password_hash) VALUES(?,3,?,1,?)");$st->execute([$id,'u'.$id.'@example.invalid',password_hash('lab-password-only',PASSWORD_DEFAULT)]);
        $db->exec('INSERT INTO portal_account_controls(user_id) VALUES('.$id.')');
        $st=$db->prepare("INSERT INTO portal_user_role_grants(user_id,role_id,scope_type,status,valid_from,granted_by,approved_by) SELECT ?,id,'global','active',UTC_TIMESTAMP()-INTERVAL 1 DAY,7,7 FROM portal_roles WHERE code=?");$st->execute([$id,$role]);
    }
    $office=new Browser();$office->login(90241);$approver=new Browser();$approver->login(90242);$committee=new Browser();$committee->login(90243);$owner=new Browser();$owner->login(2);
    $post=static fn(Browser $b,int $id,string $action,array $in=[])=>$b->request('/manage/club-finance.php?format=json',$in+['intake'=>$id,'action'=>$action,'_csrf'=>identity($b)['csrf']]);
    $reject=static function(string $name,callable $fn,int $code=403):void{try{$fn();check($name,false);}catch(\Jmrc\Auth\HttpFailure $e){check($name,$e->status===$code);}};
    $counts=static fn()=>$db->query('SELECT (SELECT COUNT(*) FROM portal_invoices) AS invoices,(SELECT COUNT(*) FROM portal_payments) AS payments,(SELECT COUNT(*) FROM portal_allocations) AS allocations,(SELECT COUNT(*) FROM portal_audit_events) AS audit')->fetch(PDO::FETCH_ASSOC);
    $make=static function(int $actor,string $code)use($service):array{
        $in=array_fill_keys(array_keys(\Jmrc\Club\ClubRegistrationData::LABELS),'架空');
        $in=array_replace($in,['club_name'=>'架空担当分担'.$code,'club_short'=>'担当'.$code,'jaf_number'=>$code,'registration_kind'=>'new','jaf_kind'=>'official','membership_kind'=>'regular','region'=>'27','company'=>'','same_contact'=>'1','club_postcode'=>'0000000','rep_postcode'=>'0000000','rep_email'=>'club@example.invalid']);
        return $service->submit($actor,2027,$in,bin2hex(random_bytes(24)));
    };
    check('N34 事務局・運営委員は記録でき、年度承認はできない',$duties->allowed(90241,'record')&&$duties->allowed(90243,'review')&&!$duties->allowed(90241,'approve')&&!$duties->allowed(90243,'approve'));
    check('N34 承認者は確認・年度承認でき、記録担当にはならない',$duties->allowed(90242,'read')&&$duties->allowed(90242,'approve')&&!$duties->allowed(90242,'review')&&!$duties->allowed(90242,'record'));
    $r=$make(2,'99941');$id=(int)$r['id'];
    check('承認者は他人の申請内容と一覧を読み取れる',$approver->request('/manage/club-register.php?format=json&all=1&id='.$id)['status']===200);
    $reject('承認者だけでは照合接続できない',fn()=>$service->link(90242,$id,1,0,'99941',true));
    $r=$service->link(90241,$id,1,0,'99941',true);$cy=(int)$r['club_year_id'];$before=$counts();
    check('未発行の申請には事務局の発行待ちを案内',str_contains($approver->request('/manage/club-finance.php?intake='.$id)['body'],'請求はまだ発行されていません'));
    $reject('本人はサービスを直接呼んでもクラブ請求を発行できない',fn()=>$billing->issueClub(2,$cy));
    check('承認者の直接POSTで請求発行を拒否',$post($approver,$id,'issue')['status']===403);
    check('拒否した請求は業務記録・監査を増やさない',$counts()===$before);
    $banks=$db->query("SELECT id,enabled FROM portal_bank_accounts WHERE purpose_code='club_fee'")->fetchAll(PDO::FETCH_ASSOC);$db->exec("UPDATE portal_bank_accounts SET enabled=0 WHERE purpose_code='club_fee'");
    $bank=(new \Jmrc\Bank\BankMasterService($db,$cfg))->saveAccount(7,['purpose_code'=>'club_fee','year'=>'2027','display_name'=>'架空職務口座','details'=>'架空・振込禁止','enabled'=>'1','reason'=>'担当分担の隔離検証']);
    $res=$post($office,$id,'issue');$record=json_decode($res['body'],true);$inv=(int)$record['invoice']['id'];$amount=(int)$record['invoice']['amount_yen'];
    check('事務局が請求を発行できる',$res['status']===200&&$record['capabilities']['issue']&&!$record['capabilities']['approve']);
    $html=$approver->request('/manage/club-finance.php?intake='.$id)['body'];
    check('承認者には記録フォームを出さず年度承認だけを表示',!str_contains($html,'id="confirm-amount"')&&str_contains($html,'aria-label="クラブ年度承認"'));
    $html=$owner->request('/manage/club-finance.php?intake='.$id)['body'];
    check('クラブ本人には入金・年度承認フォームを出さない',!str_contains($html,'id="confirm-amount"')&&!str_contains($html,'aria-label="クラブ年度承認"'));
    check('発行済み請求に発行待ちを誤表示しない',!str_contains($html,'請求はまだ発行されていません'));
    check('未入金は承認者でも年度承認できない',$post($approver,$id,'approve',['checked'=>'1'])['status']===409);
    $before=$counts();$reject('継承した会計権限があっても承認者単独の入金を拒否',fn()=>$billing->confirm(90242,$inv,30000,'DUTY-BLOCK',bin2hex(random_bytes(24))));
    check('拒否した入金で記録を増やさない',$counts()===$before);
    $day=(new DateTimeImmutable('today',new DateTimeZone('Asia/Tokyo')))->format('Y-m-d');
    check('運営委員が確定区分の請求額を入金記録できる',$post($committee,$id,'confirm',['amount'=>(string)$amount,'reference'=>'DUTY-OK','operation'=>bin2hex(random_bytes(24)),'received_on'=>$day])['status']===200);
    check('満額入金後も事務局単独・運営委員は年度承認できない',$post($office,$id,'approve',['checked'=>'1'])['status']===403&&$post($committee,$id,'approve',['checked'=>'1'])['status']===403);
    $allocation=$db->query('SELECT id,payment_id FROM portal_allocations WHERE invoice_line_id='.(int)$record['invoice']['invoice_line_id'].' ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    $before=$counts();$reject('承認者単独の入金訂正をサービスで拒否',fn()=>$billing->reverse(90242,(int)$allocation['id'],bin2hex(random_bytes(24)),'架空訂正'));
    $reject('承認者単独の再充当をサービスで拒否',fn()=>$billing->reallocate(90242,$inv,(int)$allocation['payment_id'],1,bin2hex(random_bytes(24))));
    $reject('承認者単独の追加入会金請求を拒否',fn()=>$billing->issueClubJoining(90242,$cy));
    check('拒否した訂正で元の入金を保持',$counts()===$before);
    $db->exec("UPDATE portal_user_role_grants SET valid_until=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE user_id=90242");
    check('期限切れの承認者は年度承認できない',$post($approver,$id,'approve',['checked'=>'1'])['status']===403);
    $db->exec('UPDATE portal_user_role_grants SET valid_until=NULL WHERE user_id=90242');
    $res=$post($approver,$id,'approve',['checked'=>'1']);$record=json_decode($res['body'],true);
    if($res['status']!==200||!($record['eligibility']['ready']??false)){throw new RuntimeException('架空の担当分担試験：年度承認 '.json_encode(['status'=>$res['status'],'eligibility'=>$record['eligibility']??null,'error'=>$record['error']??null],JSON_UNESCAPED_UNICODE));}
    check('承認者の最終確認で先行登録となりshadowは維持',$res['status']===200&&$record['eligibility']['ready']&&!$record['eligibility']['active']&&$record['intake']['source_mode']==='shadow');
    $r=$make(90242,'99942');$r=$service->link(90241,(int)$r['id'],1,0,'99942',true);$cy=(int)$r['club_year_id'];$invoice=$billing->issueClub(90241,$cy);$billing->confirm(90241,(int)$invoice['id'],(int)$invoice['amount_yen'],'DUTY-OWN',bin2hex(random_bytes(24)));
    $reject('承認者本人が申請したクラブは自己承認できない',fn()=>$clubs->approve(90242,$cy));
    check('自己承認拒否後も未承認のまま保持',!(new \Jmrc\Club\ClubEligibility($db))->evaluate($cy)['approved']);
    $db->exec('UPDATE portal_bank_accounts SET enabled=0 WHERE id='.(int)$bank['id']);foreach($banks as $b){$st=$db->prepare('UPDATE portal_bank_accounts SET enabled=? WHERE id=?');$st->execute([$b['enabled'],$b['id']]);}
    $st=$db->prepare('UPDATE portal_years SET source_mode=?,club_open_at=?,club_close_at=? WHERE year=2027');$st->execute(array_values($saved));
})();
