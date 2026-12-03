<?php
// Path: tests/club/identity_database.php
// 機能: 架空DBで索引移行・無変更復元・重複番号と後続名簿対応の保護を確認する。
declare(strict_types=1);
require '/srv/tests/ClubIdentityDatabase.php';
$db=new PDO('mysql:host=db;dbname=jmrckinki_auth_lab;charset=utf8mb4','root','lab_root_only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("INSERT INTO portal_clubs(fixed_code,name_full,name_short) VALUES('99969','架空移行Ⅰ','架空Ⅰ')");$id=(int)$db->lastInsertId();
$service=new \Jmrc\Deployment\ClubIdentityDatabase($db,'jmrckinki_auth_lab');$before=$service->snapshot();$ddl=file_get_contents('/srv/tests/021_club_identity.sql');$cases=[];
$check=static function(string $label,bool $ok)use(&$cases):void{if(!$ok){throw new RuntimeException($label);}$cases[]=['case'=>$label,'result'=>'PASS'];};
$record=$service->apply($before,$ddl);
$check('既存行と旧台帳・年度コード・権限を変えず移行',$record['after']['club_rows_sha256']===$before['club_rows_sha256']);
$service->rollback($record);$check('適用前のDB定義と全保護状態に復元',$service->snapshot()===$before);
$record=$service->apply($before,$ddl);
try{$service->apply($before,$ddl);$check('移行済みの再適用を拒否',false);}catch(RuntimeException $e){$check('移行済みの再適用を拒否',true);}
$db->beginTransaction();
try{
    $db->exec("INSERT INTO portal_clubs(fixed_code,name_full,name_short) VALUES('99969','別の架空クラブⅢ','架空Ⅲ')");
    $check('同じ5桁でも別の内部IDを保存',(int)$db->lastInsertId()!==$id);
    try{$service->rollback($record);$check('重複番号の登録後は旧DBへの復元を拒否',false);}catch(RuntimeException $e){$check('重複番号の登録後は旧DBへの復元を拒否',str_contains($e->getMessage(),'must be preserved'));}
    $check('復元拒否でも2クラブを削除しない',(int)$db->query("SELECT COUNT(*) FROM portal_clubs WHERE fixed_code='99969'")->fetchColumn()===2);
}finally{$db->rollBack();}
$db->beginTransaction();
try{
    $db->exec("UPDATE portal_clubs SET roster2026_code='199969' WHERE id=".$id);
    try{$service->rollback($record);$check('名簿の明示対応後も復元を拒否',false);}catch(RuntimeException $e){$check('名簿の明示対応後も復元を拒否',str_contains($e->getMessage(),'must be preserved'));}
}finally{$db->rollBack();}
$db->exec('DELETE FROM portal_clubs WHERE id='.$id);
echo json_encode(['status'=>'PASS','cases'=>$cases],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
