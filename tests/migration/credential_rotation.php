<?php
// Path: tests/migration/credential_rotation.php
// 機能: 架空DBだけで新旧認証の並行切替・FPM確認前の失効拒否・同一権限と利用者の保存を確認する。
declare(strict_types=1);
require '/code/scripts/PortalCredentialRotation.php';
$admin=new PDO('mysql:host=db;dbname=mysql','root','fixture_root_only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$admin->exec('CREATE DATABASE rotate_fixture');$admin->exec('CREATE TABLE rotate_fixture.users (id INT PRIMARY KEY,password_hash VARCHAR(255))');
$hash=password_hash('fixture_member_only',PASSWORD_DEFAULT);$s=$admin->prepare('INSERT INTO rotate_fixture.users VALUES(1,?)');$s->execute([$hash]);
$admin->exec("CREATE USER 'rotate_old'@'%' IDENTIFIED BY 'fixture_old_only'");$admin->exec("GRANT SELECT ON rotate_fixture.users TO 'rotate_old'@'%'");
$dir='/tmp/rotate-fixture';mkdir($dir,0700);$cfg=$dir.'/auth.php';$db=['dsn'=>'mysql:host=db;dbname=rotate_fixture','user'=>'rotate_old','password'=>'fixture_old_only'];
file_put_contents($cfg,'<?php return '.var_export(['db'=>$db,'data_key'=>'fixture_key_preserve','club_intake_enabled'=>false],true).';');chmod($cfg,0600);
$rotation=new PortalCredentialRotation($admin,'rotate_fixture');$cases=0;
$check=static function(bool $ok)use(&$cases):void{if(!$ok){throw new RuntimeException('Fixture credential check failed');}$cases++;};
$before=$admin->query('CHECKSUM TABLE rotate_fixture.users')->fetchAll(PDO::FETCH_ASSOC);
$result=$rotation->switch($cfg,$dir,'rotate_new');$backup=$result['backup'];$check($result['status']==='SWITCHED_OLD_ACTIVE');
$new=require $cfg;$check($new['data_key']==='fixture_key_preserve'&&$new['club_intake_enabled']===false);
$check($rotation->connect($db)->query('SELECT id FROM users')->fetchColumn()===1);$check($rotation->connect($new['db'])->query('SELECT id FROM users')->fetchColumn()===1);
$denied=false;try{$rotation->retire($backup);}catch(RuntimeException){$denied=true;}$check($denied);
$r=json_decode(file_get_contents($backup.'/record.json'),true);$r['runtime_verified']=true;file_put_contents($backup.'/record.json',json_encode($r));
$denied=false;try{$rotation->retire($backup);}catch(RuntimeException){$denied=true;}$check($denied);
$r['dependencies_confirmed']=true;file_put_contents($backup.'/record.json',json_encode($r));
$retired=$rotation->retire($backup);$check($retired['old_authentication_rejected']===true);
$check($admin->query('CHECKSUM TABLE rotate_fixture.users')->fetchAll(PDO::FETCH_ASSOC)===$before);
$check(password_verify('fixture_member_only',$rotation->connect($new['db'])->query('SELECT password_hash FROM users')->fetchColumn()));
$forbidden=false;try{$rotation->connect($new['db'])->exec("INSERT INTO users VALUES(2,'not-allowed')");}catch(PDOException){$forbidden=true;}$check($forbidden);
$check((fileperms($cfg)&0777)===0600&&(fileperms($backup)&0777)===0700);
$shape=['host'=>'localhost','prefixes'=>['GRANT SELECT, UPDATE (`b`, `a`) ON `fixture`.`users`']];
$check(PortalCredentialRotation::samePrivileges($shape,['host'=>'localhost','prefixes'=>['GRANT UPDATE (`a`, `b`), SELECT ON `fixture`.`users`']]));
$check(!PortalCredentialRotation::samePrivileges($shape,['host'=>'localhost','prefixes'=>['GRANT SELECT, UPDATE (`a`) ON `fixture`.`users`']]));
$check(!PortalCredentialRotation::samePrivileges($shape,['host'=>'localhost','prefixes'=>['GRANT SELECT, UPDATE (`a`, `b`, `password`) ON `fixture`.`users`']]));
echo json_encode(['status'=>'PASS','cases'=>$cases,'fixture_only'=>true,'business_users_preserved'=>true,'production_connections'=>0],JSON_THROW_ON_ERROR)."\n";
