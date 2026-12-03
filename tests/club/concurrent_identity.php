<?php
// Path: tests/club/concurrent_identity.php
// 機能: 架空の2申請を別接続から同時に照合し、年度6桁の競合時に部分台帳を残さないことを試す。
declare(strict_types=1);
if(PHP_SAPI!=='cli'){exit(1);}
require '/srv/auth/src/bootstrap.php';
while(microtime(true)<(float)$argv[1]){usleep(1000);}
try{
    (new \Jmrc\Club\ClubIntakeService(jmrc_db(),jmrc_auth_config()))->link(7,(int)$argv[2],1,0,'99966',true);
    echo json_encode(['status'=>200]);
}catch(\Jmrc\Auth\HttpFailure $e){echo json_encode(['status'=>$e->status]);}
