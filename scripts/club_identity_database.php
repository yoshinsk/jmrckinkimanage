<?php
// Path: scripts/club_identity_database.php
// 機能: 非公開CLIから明示したDBだけを検査・移行・復元する。資格情報や個人データは出力しない。
declare(strict_types=1);
require_once __DIR__.'/ClubIdentityDatabase.php';
ini_set('zend.exception_ignore_args','1');
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
try{
    $action=$argv[1]??'';$database=getenv('JMRC_RELEASE_DATABASE');$user=getenv('JMRC_RELEASE_DB_USER');$password=getenv('MYSQL_PWD');
    if(!in_array($action,['snapshot','apply','rollback'],true)||!in_array($database,['jmrckinki','jmrckinki_auth_lab','jmrc_portal_operator_lab'],true)||!$user||!$password){throw new RuntimeException('Explicit CLI action and deployment credentials required');}
    $host=match($database){'jmrckinki_auth_lab'=>'db','jmrc_portal_operator_lab'=>'127.0.0.1',default=>'localhost'};
    $db=new PDO('mysql:host='.$host.';dbname='.$database.';charset=utf8mb4',$user,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec("SET time_zone='+00:00'");$service=new \Jmrc\Deployment\ClubIdentityDatabase($db,$database);
    if($action==='snapshot'){$result=$service->snapshot();}
    else{
        $input=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
        if($action==='apply'){$result=$service->apply($input,file_get_contents(__DIR__.'/021_club_identity.sql'));}
        else{$service->rollback($input);$result=['status'=>'PASS','rolled_back'=>true];}
    }
    echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
}catch(Throwable $error){fwrite(STDERR,$error instanceof PDOException?'Database operation failed':$error->getMessage());exit(1);}
