<?php
// Path: tests/club/concurrent_joining.php
// 機能: 合成年度だけで追加請求の同時実行を別接続から検証する。
declare(strict_types=1);
if(PHP_SAPI!=='cli'){exit(1);}require '/srv/auth/src/bootstrap.php';
while(microtime(true)<(float)$argv[1]){usleep(1000);}
try{$r=(new \Jmrc\Billing\BillingService(jmrc_db()))->issueClubJoining(7,(int)$argv[2],new DateTimeImmutable('2027-04-01T00:00:00+09:00'));echo json_encode(['status'=>200,'id'=>$r['id']]);}
catch(\Jmrc\Auth\HttpFailure $e){echo json_encode(['status'=>$e->status]);}
