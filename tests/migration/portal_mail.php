<?php
// Path: tests/migration/portal_mail.php
// 機能: 外部送信しない架空transportで新メールの差出人、URL、停止・不正入力・再送禁止を確認する。
declare(strict_types=1);
require __DIR__.'/../../src/Mail/PortalMailer.php';
use Jmrc\Mail\PortalMailer;
$calls=[];$transport=static function(...$args)use(&$calls):bool{$calls[]=$args;return true;};$cases=0;
$test=static function(bool $ok)use(&$cases):void{if(!$ok){throw new RuntimeException('Mail contract failed');}$cases++;};
$reject=static function(callable $fn)use($test):void{try{$fn();}catch(Throwable){$test(true);return;}$test(false);};
$reject(static fn()=>(new PortalMailer($transport))->send('fixture@example.test','確認','本文'));$test(count($calls)===0);
$mail=new PortalMailer($transport,true);$mail->send('fixture@example.test','確認','次に '.PortalMailer::link('club'));
$test(count($calls)===1);$test($calls[0][3]['from_email']==='portal@jmrc-kinki.com');$test($calls[0][3]['reply_to_email']==='portal@jmrc-kinki.com');$test(str_contains($calls[0][2],'https://jmrc-kinki.com/manage/club-register.php'));
$reject(static fn()=>PortalMailer::link('https://invalid.example/'));
$reject(static fn()=>$mail->send("fixture@example.test\r\nBcc:bad@example.test",'確認','本文'));
$reject(static fn()=>$mail->send('fixture@example.test',"確認\r\nBcc:bad@example.test",'本文'));
$test(count($calls)===1);
// 招待だけを専用アドレスにし、送信停止中の扱いと通常通知の設定を維持する。
$reject(static fn()=>(new PortalMailer($transport))->sendStaffInvitation('fixture@example.test','招待'));
$mail->sendStaffInvitation('fixture@example.test','招待');
$test(count($calls)===2);
$test($calls[1][1]==='JMRC近畿ポータルの担当者登録');
$test($calls[1][3]['from_email']==='system@jmrc-kinki.com');
$test($calls[1][3]['reply_to_email']==='system@jmrc-kinki.com');
$failedCalls=0;$failed=new PortalMailer(static function()use(&$failedCalls):bool{$failedCalls++;return false;},true);$reject(static fn()=>$failed->send('fixture@example.test','確認','本文'));
$test($failedCalls===1);
echo json_encode(['status'=>'PASS','cases'=>$cases,'emails_sent'=>0],JSON_THROW_ON_ERROR)."\n";
