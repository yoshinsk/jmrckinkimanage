<?php
// Path: tests/club/club_refund_http.php
// 機能: 架空の入金に紐づく返金だけを使用し、口座の依頼・旧口座・確認・完了と他役職への非開示を検証。
declare(strict_types=1);
(function()use($db,$office,$finance,$rep,$payment,$cyId,$cipher,$invoice,$fixtureConfig){
    $url='/manage/club-refund.php';
    $other=new Browser();$other->login(3);
    require_once '/srv/auth/src/Club/ClubRefundAccount.php';
    $off=new \Jmrc\Club\ClubRefundAccount($db,null);
    try{$off->amount(7,'propose',[]);throw new RuntimeException('本番既定値で返金入力を許可');}
    catch(\Jmrc\Auth\HttpFailure $e){check('N60 設定なしでは金額入力と承認を閉じる',$e->status===403&&!$off->listing(7)['amounts']);}
    $propose=static fn($b,$n)=>$b->request($url,['action'=>'propose','payment'=>$payment,'amount'=>$n,'checked'=>'1','_csrf'=>identity($b)['csrf']])['status'];
    check('N60 財務・代表者は登録不可',$propose($finance,500)===403&&$propose($rep,500)===403);
    check('N60 金額ゼロ・入金超過を拒否',$propose($office,0)===422 && $propose($office,9001)===422);
    check('N60 事務局の申請だけ1件登録',$propose($office,'５００')===303 && $propose($office,500)===409);
    $id=(int)$db->query("SELECT id FROM portal_refunds WHERE payment_id=$payment AND amount_yen=500 AND requested_by=7")->fetchColumn();
    $post=static fn($b,$action,$args=[])=>$b->request($url,$args+['action'=>$action,'refund'=>$id,'_csrf'=>identity($b)['csrf']]);
    check('N54 事務局だけに依頼画面',str_contains($office->request($url)['body'],'代表者に口座の確認を依頼する')&&$rep->request($url)['status']===403);
    check('N54 未認証・CSRF・財務委員・本人による依頼を拒否',(new Browser())->request($url)['status']===401&&$office->request($url,['action'=>'request','refund'=>$id])['status']===400&&$post($finance,'request')['status']===403&&$post($rep,'request')['status']===403);
    check('N54 事務局の依頼と二重依頼拒否',$post($office,'request')['status']===303&&$post($office,'request')['status']===403);
    check('N54 依頼者と日時を記録',(int)$db->query("SELECT COUNT(*) FROM portal_club_refund_accounts WHERE requested_by=7 AND requested_at IS NOT NULL AND representative_id=2 AND refund_id=$id")->fetchColumn()===1);
    check('N54 代表者に依頼を表示',str_contains($rep->request('/manage/')['body'],'club-refund.php'));
    check('N55 一覧で旧口座を漏らさず本人が確認',!str_contains($rep->request($url)['body'],'0123456')&&str_contains($post($rep,'view')['body'],'0123456'));
    check('N55 他クラブ・財務委員・確認前の事務局は旧口座を読めない',$post($other,'view')['status']===403&&$post($finance,'view')['status']===403&&$post($office,'view')['status']===403);
    $version=static fn()=>$db->query("SELECT requested_at FROM portal_club_refund_accounts WHERE refund_id=$id")->fetchColumn();
    $data=['version'=>$version(),'account'=>'架空銀行　００４４４４４Ⅲ','checked'=>'1'];
    check('N54 本人以外の代理入力と確認漏れを拒否',$post($office,'confirm',$data)['status']===403&&$post($finance,'confirm',$data)['status']===403&&$post($rep,'confirm',['account'=>'架空'])['status']===422);
    check('N54 本人が一度だけ確定',$post($rep,'confirm',$data)['status']===303&&$post($rep,'confirm',$data)['status']===403);
    $sealed=$db->query("SELECT account_cipher FROM portal_club_refund_accounts WHERE refund_id=$id")->fetchColumn();
    check('N55 依頼単位の暗号と旧口座を保全',str_starts_with($sealed,'gcm1:')&&!str_contains($sealed,'0044444')&&$db->query("SELECT bank_details_cipher FROM portal_club_years WHERE id=$cyId")->fetchColumn()===$cipher);
    check('N55 事務局・代表本人だけ確認可',str_contains($post($office,'view')['body'],'架空銀行 0044444Ⅲ')&&str_contains($post($rep,'view')['body'],'0044444Ⅲ')&&$post($finance,'view')['status']===403&&$post($other,'view')['status']===403);
    $db->exec("UPDATE portal_user_role_grants SET status='revoked',revoked_at=UTC_TIMESTAMP(6) WHERE user_id=2 AND scope_club_id=3");
    check('N54 代表権を失うと旧依頼の閲覧不可',$post($rep,'view')['status']===403);
    $db->exec("UPDATE portal_user_role_grants SET status='active',revoked_at=NULL WHERE user_id=2 AND scope_club_id=3");
    $approval=['amount'=>'500','payment'=>$payment,'checked'=>'1','version'=>'1'];
    check('N60 兼任者の自己承認・財務承認を拒否',$post($office,'approve',$approval)['status']===403&&$post($finance,'approve',$approval)['status']===403);
    $db->exec("INSERT INTO portal_user_role_grants(user_id,role_id,scope_type,status,valid_from,granted_by,approved_by)
        VALUES(3,4,'global','active',UTC_TIMESTAMP()-INTERVAL 1 DAY,1,1)");
    $grant=(int)$db->lastInsertId();
    $page=$other->request($url)['body'];
    check('N60 承認者は金額を確認でき、口座を開けない',str_contains($page,'返金額を承認する')&&!str_contains($page,'0044444')&&$post($other,'view')['status']===403);
    check('N60 金額変更と古い版を拒否',$post($other,'approve',['amount'=>'510']+$approval)['status']===422&&$post($other,'approve',['version'=>'2']+$approval)['status']===409);
    check('N60 別人の承認は一度だけ、記録を保持',$post($other,'approve',$approval)['status']===303&&$post($other,'approve',$approval)['status']===409&&
        (int)$db->query("SELECT confirmed_by FROM portal_refunds WHERE id=$id AND status='approved' AND paid_at IS NULL")->fetchColumn()===3);
    $db->exec("DELETE FROM portal_user_role_grants WHERE id=$grant");
    $result=static fn()=>['checked'=>'1','version'=>$db->query("SELECT confirmed_at FROM portal_club_refund_accounts WHERE refund_id=$id")->fetchColumn()];
    $old=$result();
    check('N58 財務と代表者は振込を記録できない',$post($finance,'paid',$old)['status']===403 && $post($rep,'retry',$old)['status']===403);
    check('N58 銀行の結果確認を必須にする',$post($office,'paid')['status']===422 && str_contains($post($office,'view')['body'],'返金済みと記録する'));
    check('N58 振込失敗で再依頼、口座は非表示',$post($office,'retry',$old)['status']===303 && $post($office,'view')['status']===403 && $post($office,'paid',$old)['status']===403);
    check('N58 以前の依頼画面で確定不可',$post($rep,'confirm',$data)['status']===422);
    $data['version']=$version();
    check('N58 本人の再確認後も古い振込結果は拒否',$post($rep,'confirm',$data)['status']===303 && $post($office,'paid',$old)['status']===422);
    $new=$result();
    check('N58 振込完了を一度だけ記録',$post($office,'paid',$new)['status']===303 && $post($office,'paid',$new)['status']===403 &&
        (int)$db->query("SELECT count(*) FROM portal_club_refund_reviews WHERE refund_id=$id AND step IN ('paid','retry') AND actor_id=7")->fetchColumn()===2);
    check('N54 返金後は閲覧と再入力も停止',$post($office,'view')['status']===403&&$post($rep,'confirm',$data)['status']===403&&$rep->request($url)['status']===403);
    check('N55 監査に口座を書かない',(int)$db->query("SELECT count(*) FROM portal_audit_events WHERE entity_type='club_refund' AND changes_redacted LIKE '%0044444%'")->fetchColumn()===0);
    check('N60 返金済みの分を再申請できない',$propose($office,8501)===422);
    // N63は実際に返金が完了した明細だけ。元の請求と別に不足分を計上し、入金で保留を解く。
    $due=(new DateTimeImmutable('today',new DateTimeZone('Asia/Tokyo')))->format('Y-m-d');
    $assess=['shortage'=>'300','checked'=>'1','due_on'=>$due];
    check('N64 不足請求は期限必須・過去日拒否',$post($office,'assess',['due_on'=>'']+$assess)['status']===422&&$post($office,'assess',['due_on'=>'2020-01-01']+$assess)['status']===422);
    check('N63 事務局以外・超過は拒否',$post($finance,'assess',$assess)['status']===403&&$post($office,'assess',['shortage'=>'501']+$assess)['status']===422);
    check('N63 不足分だけを一度請求',$post($office,'assess',$assess)['status']===303&&$post($office,'assess',$assess)['status']===409);
    $charge=(int)$db->query("SELECT invoice_id FROM portal_refund_shortfalls WHERE refund_id=$id")->fetchColumn();
    $until=$db->query("SELECT due_at FROM portal_invoices WHERE id=$charge")->fetchColumn();
    $message=\Jmrc\Mail\ClubActivityMail::message('invoice',['year'=>2027,'year_id'=>$cyId,'invoice_id'=>$charge,'refund_id'=>$id,'due_at'=>$until]);
    check('N64 当日末まで請求に保存しメールに期限を表示',$until===$due.' 14:59:59.999999'&&str_contains($message[1],'支払期限は'));
    check('不足請求の発行を申請者と事務局へ通知',(int)$db->query("SELECT COUNT(*) FROM portal_audit_events
        WHERE entity_type='club_mail_year' AND request_id='club:invoice:$cyId:$charge' AND action='BOTH'")->fetchColumn()===1);
    check('N63 保留・請求額と一部入金',billState($rep,$charge)['balance_yen']===300&&clubRead($rep,$cyId)['eligibility']['refund_hold']
        &&billPost($finance,'confirm',$charge,['amount'=>100,'reference'=>'DEF-1'])['status']===200&&clubRead($rep,$cyId)['eligibility']['refund_hold']);
    check('N63 不足分の満額入金と元の請求の保持',billPost($finance,'confirm',$charge,['amount'=>200,'reference'=>'DEF-2'])['status']===200
        &&!clubRead($rep,$cyId)['eligibility']['refund_hold']&&billState($rep,$invoice)['balance_yen']===0);
    // N62で同じ入金を使う次の申請を戻し、理由と訂正前後を確認する。
    $db->exec("INSERT INTO portal_user_role_grants(user_id,role_id,scope_type,status,valid_from,granted_by,approved_by)
        VALUES(3,4,'global','active',UTC_TIMESTAMP()-INTERVAL 1 DAY,1,1)");
    $grant=(int)$db->lastInsertId();
    check('N62 新規申請',$propose($office,'800')===303);
    $first=(int)$db->query("SELECT id FROM portal_refunds WHERE payment_id=$payment AND status='requested'")->fetchColumn();
    $args=['refund'=>$first,'amount'=>'800']+$approval;
    check('N62 理由なしと本人の差し戻しを拒否',$post($other,'return',$args)['status']===422&&$post($office,'return',['reason'=>'違う']+$args)['status']===403);
    check('N62 申請を戻し再承認前の処理を禁止',$post($other,'return',['reason'=>'明細ＡⅢ']+$args)['status']===303
        &&$post($other,'approve',$args)['status']>=400&&$post($office,'paid',$args)['status']>=400&&$propose($office,700)===409);
    $correction=['amount'=>'700','version'=>'2','basis'=>'入金伝票を確認']+$args;
    check('N62 承認者の直接訂正と根拠なしを拒否',$post($other,'correct',$correction)['status']===403&&$post($office,'correct',['basis'=>'']+$correction)['status']===422);
    check('N62 事務局の再提出は一度だけ',$post($office,'correct',$correction)['status']===303&&$post($office,'correct',$correction)['status']===409);
    $next=(int)$db->query("SELECT successor_id FROM portal_refund_revisions WHERE refund_id=$first AND step='correct'")->fetchColumn();
    $page=$other->request($url)['body'];
    check('N62 訂正履歴と再承認',str_contains($page,'明細AⅢ')&&str_contains($page,'入金伝票を確認')&&str_contains($page,'訂正前 800円')
        &&$post($office,'paid',['refund'=>$next]+$args)['status']===403
        &&$post($other,'approve',['refund'=>$next,'amount'=>'700']+$approval)['status']===303);
    $db->exec("DELETE FROM portal_user_role_grants WHERE id=$grant;UPDATE portal_refunds SET status='rejected' WHERE id=$next");
    // 既存の入金に充当せずに二度目の振込を再現する。
    $db->exec("INSERT INTO portal_payments(account_id,source_type,source_key,received_at,amount_yen,payer_name_cipher,status,confirmed_by,confirmed_at)
        SELECT account_id,source_type,'fixture-duplicate',received_at,amount_yen,payer_name_cipher,status,confirmed_by,confirmed_at FROM portal_payments WHERE id=$payment");
    $second=(int)$db->lastInsertId();
    $db->exec("INSERT INTO portal_refunds(payment_id,amount_yen,requested_by,reason) VALUES($second,9000,7,'架空二重振込')");
    $refund=(int)$db->lastInsertId();
    $act=static fn($b,$action,$args=[])=>$b->request($url,$args+['action'=>$action,'refund'=>$refund,'_csrf'=>identity($b)['csrf']]);
    $club=$db->query("SELECT * FROM portal_club_years WHERE id=$cyId")->fetch(PDO::FETCH_ASSOC);
    $input=['invoice'=>$db->query("SELECT invoice_no FROM portal_invoices WHERE id=$invoice")->fetchColumn(),
        'application'=>$club['application_id'],'original'=>$payment,'basis'=>'架空の照合根拠','checked'=>'1'];
    check('N57 未照合の二重振込は依頼不可',$act($office,'request')['status']===403 && $act($finance,'match',$input)['status']===403);
    foreach(['application'=>999999,'original'=>$second,'invoice'=>'MISMATCH','basis'=>'','checked'=>'0'] as $k=>$bad){
        check('N57 照合不一致を拒否 '.$k,$act($office,'match',[$k=>$bad]+$input)['status']===422);
    }
    check('N57 事務局だけが一度指定',$act($office,'match',$input)['status']===303 && $act($office,'match',$input)['status']===403);
    $record=$db->query("SELECT * FROM portal_club_refund_reviews WHERE refund_id=$refund AND step='match'")->fetch(PDO::FETCH_ASSOC);
    $box=new \Jmrc\Card\SecretBox($fixtureConfig['data_key']);
    check('N57 担当と根拠を記録',(int)$record['actor_id']===7 && !str_contains($record['basis_cipher'],$input['basis']) &&
        json_decode($box->open($record['basis_cipher'],'jmrc:club-refund:match:'.$refund),true)['basis']===$input['basis']);
    // 本人のメールは連絡窓口や代理申請者と異なる。既存の代表権は一時失効させる。
    $db->exec("UPDATE portal_user_role_grants SET status='revoked',revoked_at=UTC_TIMESTAMP(6) WHERE user_id=2 AND scope_club_id=3");
    $db->exec("INSERT IGNORE INTO portal_club_fee_profiles(year,jaf_kind,membership_kind,annual_yen,joining_yen) VALUES({$club['year']},'official','regular',12000,0)");
    $db->exec("INSERT INTO portal_club_intakes(application_id,applicant_user_id,year,registration_kind,jaf_kind,membership_kind,annual_yen,joining_yen,category_digit,payload_cipher,payload_hmac,review_state,club_year_id,matched_by,matched_at)
        VALUES({$club['application_id']},2,{$club['year']},'new','official','regular',12000,0,'1','pending','fixture','linked',$cyId,7,UTC_TIMESTAMP(6))");
    $intake=(int)$db->lastInsertId();
    $email=$db->query('SELECT email FROM users WHERE id=3')->fetchColumn();
    $db->prepare('UPDATE portal_club_intakes SET payload_cipher=? WHERE id=?')->execute([$box->seal(json_encode(['rep_email'=>$email]),'jmrc:club-intake:v1:'.$intake),$intake]);
    $info=['rep_name'=>$club['rep_name'],'email'=>$email,'checked'=>'1'];
    check('N56 代理人への依頼と本人未確認を拒否',$act($office,'request')['status']===403 &&
        $act($office,'verify',['email'=>$db->query('SELECT email FROM users WHERE id=2')->fetchColumn()]+$info)['status']===422 &&
        $act($office,'verify',['checked'=>'0']+$info)['status']===422 && $act($finance,'verify',$info)['status']===403);
    check('N56 本人を登録後に別途依頼',$act($office,'verify',$info)['status']===303 && $act($other,'view')['status']===403 && $act($office,'request')['status']===303);
    check('N59 本人だけに旧口座を表示、一般の代表権は付与しない',str_contains($act($other,'view')['body'],'0123456') && $act($rep,'view')['status']===403 &&
        !(int)$db->query("SELECT count(*) FROM portal_user_role_grants WHERE user_id=3 AND scope_club_id=3 AND status='active'")->fetchColumn());
    $db->exec("UPDATE portal_refunds SET status='rejected' WHERE id=$refund;DELETE FROM portal_club_intakes WHERE id=$intake;
        UPDATE portal_user_role_grants SET status='active',revoked_at=NULL WHERE user_id=2 AND scope_club_id=3");
})();
