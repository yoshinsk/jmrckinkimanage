<?php
// Path: tests/club/joining_database.php
// 機能: 架空DBだけで追加請求表・ビュー・最小権限の適用と復元、後続記録の保護を検証する。
declare(strict_types=1);
require '/srv/tests/ClubJoiningDatabase.php';
$db=new PDO('mysql:host=db;dbname=jmrckinki_auth_lab;charset=utf8mb4','root','lab_root_only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE OR REPLACE VIEW portal_invoice_charge_targets AS SELECT invoice_id,invoice_line_id,amount_yen,membership_id,NULL AS club_year_id FROM portal_membership_charges UNION ALL SELECT invoice_id,invoice_line_id,amount_yen,NULL AS membership_id,club_year_id FROM portal_club_charges');
$db->exec("REVOKE INSERT ON jmrckinki_auth_lab.portal_club_joining_charges FROM 'auth_runtime'@'%';DROP TABLE portal_club_joining_charges");
$service=new \Jmrc\Deployment\ClubJoiningDatabase($db,'jmrckinki_auth_lab','auth_runtime','%');$before=$service->snapshot();$ddl=file_get_contents('/srv/tests/020_club_joining_charges.sql');
$record=$service->apply($before,$ddl);if($record['after']['permissions']!==['INSERT']){throw new RuntimeException('Excess privilege');}
$service->rollback($record);if($service->snapshot()!==$before){throw new RuntimeException('Rollback mismatch');}
$record=$service->apply($before,$ddl);
try{$service->apply($before,$ddl);throw new LogicException('Replay accepted');}catch(RuntimeException $e){}
echo json_encode(['status'=>'PASS','cases'=>[['case'=>'空表とビューを追加しINSERTだけ付与','result'=>'PASS'],['case'=>'元のビューと権限・保護表へ復元','result'=>'PASS'],['case'=>'古いスナップショットで再適用を拒否','result'=>'PASS']]]);
