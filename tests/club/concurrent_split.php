<?php
// Path: tests/club/concurrent_split.php
// 機能: 架空入金の未充当額を、別接続から同時使用しても二重充当しないことを検証する。
declare(strict_types=1);
if(PHP_SAPI!=='cli'){exit(1);}require '/srv/auth/src/bootstrap.php';
while(microtime(true)<(float)$argv[1]){usleep(1000);}
try{(new \Jmrc\Billing\BillingService(jmrc_db()))->splitClubPayment(7,(int)$argv[2],(int)$argv[3],6000,bin2hex(random_bytes(24)));echo json_encode(['status'=>200]);}
catch(\Jmrc\Auth\HttpFailure $e){echo json_encode(['status'=>$e->status]);}
