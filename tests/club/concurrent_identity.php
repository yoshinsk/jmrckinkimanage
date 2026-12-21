<?php
// Path: tests/club/concurrent_identity.php
// 機能: 隔離環境で別接続から同時に提出・照合し、同一クラブの重複申請と6桁競合を検証する。
declare(strict_types=1);
if(PHP_SAPI!=='cli'){exit(1);}
require '/srv/auth/src/bootstrap.php';
while(microtime(true)<(float)$argv[1]){usleep(1000);}
try{
    // 同じ年度とクラブの申請を、別アカウント・別キーで並行して提出する。
    if(($argv[3]??'')==='submit'){
        $data=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
        $row=(new \Jmrc\Club\ClubIntakeService(jmrc_db(),jmrc_auth_config()))->submit((int)$argv[2],2027,$data,bin2hex(random_bytes(24)));
        echo json_encode(['status'=>200,'id'=>$row['id']]);exit;
    }
    (new \Jmrc\Club\ClubIntakeService(jmrc_db(),jmrc_auth_config()))->link(7,(int)$argv[2],1,0,'99966',true);
    echo json_encode(['status'=>200]);
}catch(\Jmrc\Auth\HttpFailure $e){echo json_encode(['status'=>$e->status]);}
