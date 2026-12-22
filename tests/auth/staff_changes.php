<?php
// Path: tests/auth/staff_changes.php
// 機能: 共通認証の架空担当者で代理申請・解除・任期・招待メールの一連の操作を検証する。
declare(strict_types=1);
if (PHP_SAPI!=='cli' || $db->query('SELECT DATABASE()')->fetchColumn()!=='jmrckinki_auth_lab') { exit(1); }
$path='/manage/staff-roles.php';
$postStaff=static fn(Browser $b,array $data)=>$b->request($path,$data+['_csrf'=>$b->token($path)])['status'];
$officeWeb=new Browser();
$officeWeb->login(90103);
$regularWeb=new Browser();
$regularWeb->login(2);
$lookup=['action'=>'search','email'=>'u90104@example.invalid'];
check('権限のない会員は検索不可',$postStaff($regularWeb,$lookup)===403);
check('事務局は完全一致検索可',$postStaff($officeWeb,$lookup)===200);
check('一般利用者に履歴を出さない',json_decode($regularWeb->request($path.'?format=json')['body'],true)['changes']===[]);
check('担当者検索のCSRF検証',$officeWeb->request($path,$lookup)['status']===400);
// 実際のメールは使わず、隔離環境でだけ作成する役職通知専用の受信箱を読む。
$notices=static function():array{
    return array_map(static fn($line)=>json_decode($line,true,512,JSON_THROW_ON_ERROR),
        file('/tmp/lab-role-notices',FILE_IGNORE_NEW_LINES)?:[]);
};
$start=count($notices());
$initial=$service->dashboard(90101)['count'];
check('本人申請の承認完了通知は本人だけ',count(array_filter($notices(),static fn($m)=>$m[0]==='u90106@example.invalid'&&str_starts_with($m[1],'【承認完了】')))===1);
$reg=['action'=>'register','subject'=>'90104','role'=>'OFFICE','reason'=>'交代Ａ　Ⅲ','last_day'=>'2099-12-31','email'=>$lookup['email']];
check('事務局が兼任の登録を申請',$postStaff($officeWeb,$reg)===303);
$x=$service->changes(90101)[0];
check('理由の英数・空白のみ半角化と日本時間の任期',$x['reason']==='交代A Ⅲ' && str_starts_with($x['term_until'],'2099-12-31 15:00:00'));
check('申請中は兼任分が無効',$service->activeRoles(90104)===['COMMITTEE']);
check('代理申請の二重送信を拒否',$postStaff($officeWeb,$reg)===409);
$denied('本人申請との競合を拒否',fn()=>$service->request(90104,'OFFICE'),409);
$messages=array_slice($notices(),$start);
$to=array_column($messages,0);
check('代理申請は承認者だけに各1通、再送なし',in_array('u90101@example.invalid',$to)&&in_array('u90105@example.invalid',$to)
    &&!in_array('u90104@example.invalid',$to)&&!in_array('u90103@example.invalid',$to)&&count($to)===count(array_unique($to)));
check('通知に役職と管理画面を記載し、理由と宛先を載せない',str_contains($messages[0][1],'【承認依頼】事務局の登録')
    &&str_contains($messages[0][2],'https://jmrc-kinki.com/manage/staff-roles.php')&&!str_contains($messages[0][2],'交代')&&!str_contains($messages[0][2],'@'));
check('承認できる件数を表示し対象本人には申請状況だけを表示',
    str_contains($webApprover->request('/manage/')['body'],'役職の申請 '.($initial+1).'件')
    &&$service->dashboard(90104)['mine'][0]['role']==='事務局'&&!$service->dashboard(90103)['count']);
$decide=['action'=>'approved','change'=>$x['id']];
check('事務局だけでは登録承認不可',$postStaff($officeWeb,$decide)===403);
check('承認者が登録を確定',$postStaff($webApprover,$decide)===303);
check('二重決定を拒否',$postStaff($webApprover,$decide)===409);
$completed=array_slice($notices(),$start+count($messages));
check('代理申請の承認メールは本人だけに1通、二重承認なし',count($completed)===1&&$completed[0][0]==='u90104@example.invalid'
    &&str_contains($completed[0][1],'【承認完了】事務局の登録')&&$service->dashboard(90101)['count']===$initial);
$assigned=$service->search(90103,$lookup['email']);
$g=array_values(array_filter($assigned['roles'],static fn($r)=>$r['code']==='OFFICE'))[0];
$remove=['action'=>'revoke','role'=>'OFFICE','grant'=>$g['id'],'version'=>$g['row_version'],'subject'=>'90104','email'=>$lookup['email'],'reason'=>'担当交代'];
check('自己解除不可',$postStaff($officeWeb,array_replace($remove,['subject'=>'90103','email'=>'u90103@example.invalid']))===403);
check('空の理由を拒否',$postStaff($officeWeb,array_replace($remove,['reason'=>'　']))===422);
check('古い版で解除不可',$postStaff($officeWeb,array_replace($remove,['version'=>90]))===409);
$offset=count($notices());
check('承認者も代理で解除申請可',$postStaff($webApprover,$remove)===303);
$removal=array_slice($notices(),$offset);
check('解除依頼は申請した承認者と対象者を除く',!in_array('u90101@example.invalid',array_column($removal,0))
    &&in_array('u90105@example.invalid',array_column($removal,0))&&str_contains($removal[0][1],'事務局の解除')
    &&$service->dashboard(90101)['count']===$initial);
$rid=(int)$service->changes(90101)[0]['id'];
$denied('申請した承認者の自己承認不可',fn()=>$service->decide(90101,$rid,'approved'));
check('承認待ちでは両方有効',count($service->activeRoles(90104))===2);
$service->decide(90105,$rid,'approved');
check('解除後も運営委員は残る',$service->activeRoles(90104)===['COMMITTEE']);
check('解除理由と決定者・日時を記録',(bool)$db->query("SELECT id FROM portal_staff_role_changes WHERE id=$rid AND decided_by=90105 AND decided_at IS NOT NULL AND reason='担当交代'")->fetchColumn());
$again=$service->propose(90103,90104,'register','OFFICE','再任');
$service->decide(90101,$again,'approved');
check('解除後に同じアカウントで再任できる',count($service->activeRoles(90104))===2);
$rid=$service->propose(90103,90105,'revoke','APPROVER','退任','',$approver['id'],2);
$denied('事務局だけで承認者を解除できない',fn()=>$service->decide(90106,$rid,'approved'));
$denied('対象の承認者も自己解除不可',fn()=>$service->decide(90105,$rid,'approved'));
$service->decide(90102,$rid,'declined');
check('見送りでは有効なまま',$service->activeRoles(90105)===['APPROVER']);
$rid=$service->propose(90103,90105,'revoke','APPROVER','引き継ぎ','',$approver['id'],2);
// 申請後に他の承認者が失効した場合も、決定時に最後の一人を保護する。
$only=static function(int $subject,string $codes,callable $test) use ($db): void {
    $others=$db->query("SELECT g.id FROM portal_user_role_grants g JOIN portal_roles r ON r.id=g.role_id
        WHERE r.code IN ($codes) AND g.user_id<>$subject AND g.status='active' AND g.revoked_at IS NULL")->fetchAll(PDO::FETCH_COLUMN);
    $list=implode(',',array_map('intval',$others))?:'0';
    try {
        $db->exec("UPDATE portal_user_role_grants SET revoked_at=UTC_TIMESTAMP() WHERE id IN ($list)");
        $test();
    } finally {
        $db->exec("UPDATE portal_user_role_grants SET revoked_at=NULL WHERE id IN ($list)");
    }
};
$only(90105,"'APPROVER'",fn()=>$denied('最後の承認者は解除不可',fn()=>$service->decide(90102,$rid,'approved'),409));
$service->decide(90103,$rid,'withdrawn');
$rid=$service->propose(90103,90105,'revoke','APPROVER','任期途中の退任','',$approver['id'],2);
$service->decide(90102,$rid,'approved');
check('運営委員による承認者の解除',!$service->activeRoles(90105));
$rid=$service->propose(90103,90105,'register','APPROVER','後任として再任');
$service->decide(90102,$rid,'approved');
$g=$service->search(90103,'u90102@example.invalid')['roles'][0];
$only(90102,"'COMMITTEE','FINANCE'",fn()=>$denied('最後の運営委員を保護',
    fn()=>$service->propose(90103,90102,'revoke','COMMITTEE','交代','',$g['id'],$g['row_version']),409));
$invite=['action'=>'invite','email'=>'new-staff@example.invalid','confirm_email'=>'new-staff@example.invalid','role'=>'OFFICE','reason'=>'事務局を増員','last_day'=>'2099-12-31'];
$accept='/manage/staff-invite.php';
$recipient=new Browser();
$acceptPost=static fn(string $token)=>$recipient->request($accept,['_csrf'=>$recipient->token($accept),'token'=>$token,
    'password'=>'lab-secret-only','password_confirm'=>'lab-secret-only'])['status'];
$readToken=static function(): string {
    $message=file_get_contents('/tmp/lab-staff-message');
    if (!preg_match('~https://jmrc-kinki\.com/manage/staff-invite\.php#([0-9a-f]{64})~',$message,$m)) {
        throw new RuntimeException('招待リンクがありません');
    }
    return $m[1];
};
$prior=count($notices());
check('本人確認前の招待メールをテスト用配送先で受信',$postStaff($officeWeb,$invite)===303);
$first=$readToken();
check('重複招待を拒否',$postStaff($officeWeb,$invite)===409);
$inv=$service->invitations(90103)[0];
check('招待を取り消す',$postStaff($officeWeb,['action'=>'cancel_invite','invitation'=>$inv['id']])===303);
check('取消済みリンクを拒否',$acceptPost($first)===410);
check('期限試験用の招待を発行',$postStaff($officeWeb,$invite)===303);
$expired=$readToken();
$db->exec("UPDATE portal_staff_invitations SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE email='new-staff@example.invalid' AND status='sent'");
check('期限切れリンクを拒否',$acceptPost($expired)===410);
check('送信失敗は招待を無効にする',$postStaff($officeWeb,array_replace($invite,['email'=>'fail@example.invalid','confirm_email'=>'fail@example.invalid']))===503
    && $db->query("SELECT status FROM portal_staff_invitations WHERE email='fail@example.invalid'")->fetchColumn()==='failed');
check('再招待を発行',$postStaff($officeWeb,$invite)===303);
$token=$readToken();
check('招待登録のCSRF検証',$recipient->request($accept,['token'=>$token])['status']===400);
check('招待の発行・取消だけでは承認依頼を出さない',count($notices())===$prior);
check('本人がパスワードを設定',$acceptPost($token)===303);
$uid=(int)$db->query("SELECT id FROM users WHERE email='new-staff@example.invalid' AND role_id=4")->fetchColumn();
$ids[]=$uid;
check('招待完了後も承認待ちの案内',str_contains($recipient->request($accept)['body'],'別の担当者が承認'));
check('リンクの再利用不可',$acceptPost($token)===410);
check('既存メールで再招待不可',$postStaff($officeWeb,$invite)===409);
check('ライセンスや車両情報なしで役職は未付与',$uid>0 && !$service->activeRoles($uid) && !$db->query("SELECT 1 FROM entrants WHERE user_id=$uid")->fetchColumn());
$login=$recipient->request('/entry/login.php',['_csrf'=>$recipient->token(),'email'=>$invite['email'],'password'=>'lab-secret-only']);
check('招待された担当者も共通サインイン可',$login['location']==='/manage/' && $recipient->request('/manage/')['status']===200);
check('招待された本人が承認待ちを確認できる',str_contains($recipient->request($path)['body'],'事務局の登録は承認待ち'));
$inviteRequests=array_slice($notices(),$prior);
check('招待受諾で事務局の承認依頼を各1通、再読込やリンク再利用で送らない',
    in_array('u90101@example.invalid',array_column($inviteRequests,0))&&count($inviteRequests)===count(array_unique(array_column($inviteRequests,0)))
    &&!str_contains(json_encode($inviteRequests),$token)&&!str_contains(json_encode($inviteRequests),'lab-secret-only'));
check('招待された本人のマイページに承認待ちと再申請不要を明示',
    str_contains($recipient->request('/manage/')['body'],'事務局の登録は承認待ちです。')
    &&str_contains($recipient->request('/manage/')['body'],'再申請は不要です。'));
check('承認前は事務局操作不可',$recipient->request('/manage/review.php')['status']===403);
$rid=(int)$service->changes(90101)[0]['id'];
$offset=count($notices());
check('招待後の登録を画面から承認',$postStaff($webApprover,['action'=>'approved','change'=>$rid])===303);
$done=array_slice($notices(),$offset);
check('招待受諾後の承認完了は本人へ1通、承認待ち表示を解除',count($done)===1&&$done[0][0]===$invite['email']
    &&str_contains($done[0][1],'【承認完了】事務局の登録')&&!str_contains($recipient->request('/manage/')['body'],'事務局の登録は承認待ち'));
check('承認直後に同じセッションで事務局権限が有効',$recipient->request('/manage/review.php')['status']===200);
$g=$service->search(90103,$invite['email'])['roles'][0];
$rid=$service->propose(90103,$uid,'revoke','OFFICE','退任','',$g['id'],$g['row_version']);
$offset=count($notices());
check('解除の承認を画面から実行',$postStaff($webApprover,['action'=>'approved','change'=>$rid])===303);
$done=array_slice($notices(),$offset);
check('解除完了は本人だけ',count($done)===1&&$done[0][0]===$invite['email']&&str_contains($done[0][1],'【承認完了】事務局の解除'));
check('解除直後に既存セッションでも失効し共通アカウントは維持',$recipient->request('/manage/review.php')['status']===403 && $recipient->request('/manage/')['status']===200);
// 配送失敗でも申請を再作成しない。承認者の申請先は運営委員であることも確認する。
$attempts=[];
$unavailable=new \Jmrc\Mail\PortalMailer(static function($to)use(&$attempts,$db):bool{
    $attempts[]=[$to,$db->inTransaction()];return false;
},true);
$failedService=new \Jmrc\Auth\StaffRoleService($db,true,$unavailable);
$pending=$failedService->request(90106,'APPROVER');
check('承認者の希望を確定後に運営委員へ通知、配送失敗でも申請を維持',
    $failedService->noticeFailed()&&in_array(['u90102@example.invalid',false],$attempts,true)
    &&!in_array('u90101@example.invalid',array_column($attempts,0))&&$service->dashboard(90106)['mine'][0]['role']==='承認者');
$sent=count($attempts);
check('本人申請を再送してもメールを繰り返さない',$failedService->request(90106,'APPROVER')['replayed']&&count($attempts)===$sent);
