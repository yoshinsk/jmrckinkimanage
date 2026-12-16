<?php
// Path: tests/club/club_refund_http.php
// 機能: 架空の入金に紐づく返金だけを使用し、口座の依頼・旧口座・確認・完了と他役職への非開示を検証。
declare(strict_types=1);
(function()use($db,$office,$finance,$rep,$payment,$cyId,$cipher){
    $url='/manage/club-refund.php';
    $other=new Browser();$other->login(3);
    $db->exec("INSERT INTO portal_refunds(payment_id,amount_yen,requested_by,reason) VALUES($payment,500,7,'架空返金')");
    $id=(int)$db->lastInsertId();
    $post=static fn($b,$action,$args=[])=>$b->request($url,$args+['action'=>$action,'refund'=>$id,'_csrf'=>identity($b)['csrf']]);
    check('N54 事務局だけに依頼画面',str_contains($office->request($url)['body'],'代表者に口座の確認を依頼する')&&$rep->request($url)['status']===403);
    check('N54 未認証・CSRF・財務委員・本人による依頼を拒否',(new Browser())->request($url)['status']===401&&$office->request($url,['action'=>'request','refund'=>$id])['status']===400&&$post($finance,'request')['status']===403&&$post($rep,'request')['status']===403);
    check('N54 事務局の依頼と二重依頼拒否',$post($office,'request')['status']===303&&$post($office,'request')['status']===403);
    check('N54 依頼者と日時を記録',(int)$db->query("SELECT COUNT(*) FROM portal_club_refund_accounts WHERE requested_by=7 AND requested_at IS NOT NULL AND representative_id=2 AND refund_id=$id")->fetchColumn()===1);
    check('N54 代表者に依頼を表示',str_contains($rep->request('/manage/')['body'],'club-refund.php'));
    check('N55 一覧で旧口座を漏らさず本人が確認',!str_contains($rep->request($url)['body'],'0123456')&&str_contains($post($rep,'view')['body'],'0123456'));
    check('N55 他クラブ・財務委員・確認前の事務局は旧口座を読めない',$post($other,'view')['status']===403&&$post($finance,'view')['status']===403&&$post($office,'view')['status']===403);
    $data=['account'=>'架空銀行　００４４４４４Ⅲ','checked'=>'1'];
    check('N54 本人以外の代理入力と確認漏れを拒否',$post($office,'confirm',$data)['status']===403&&$post($finance,'confirm',$data)['status']===403&&$post($rep,'confirm',['account'=>'架空'])['status']===422);
    check('N54 本人が一度だけ確定',$post($rep,'confirm',$data)['status']===303&&$post($rep,'confirm',$data)['status']===403);
    $sealed=$db->query("SELECT account_cipher FROM portal_club_refund_accounts WHERE refund_id=$id")->fetchColumn();
    check('N55 依頼単位の暗号と旧口座を保全',str_starts_with($sealed,'gcm1:')&&!str_contains($sealed,'0044444')&&$db->query("SELECT bank_details_cipher FROM portal_club_years WHERE id=$cyId")->fetchColumn()===$cipher);
    check('N55 事務局・代表本人だけ確認可',str_contains($post($office,'view')['body'],'架空銀行 0044444Ⅲ')&&str_contains($post($rep,'view')['body'],'0044444Ⅲ')&&$post($finance,'view')['status']===403&&$post($other,'view')['status']===403);
    $db->exec("UPDATE portal_user_role_grants SET status='revoked',revoked_at=UTC_TIMESTAMP(6) WHERE user_id=2 AND scope_club_id=3");
    check('N54 代表権を失うと旧依頼の閲覧不可',$post($rep,'view')['status']===403);
    $db->exec("UPDATE portal_user_role_grants SET status='active',revoked_at=NULL WHERE user_id=2 AND scope_club_id=3");
    $db->exec("UPDATE portal_refunds SET status='paid',paid_at=UTC_TIMESTAMP(6),confirmed_by=7 WHERE id=$id");
    check('N54 返金後は閲覧と再入力も停止',$post($office,'view')['status']===403&&$post($rep,'confirm',$data)['status']===403&&$rep->request($url)['status']===403);
    check('N55 監査に口座を書かない',(int)$db->query("SELECT count(*) FROM portal_audit_events WHERE entity_type='club_refund' AND changes_redacted LIKE '%0044444%'")->fetchColumn()===0);
})();
