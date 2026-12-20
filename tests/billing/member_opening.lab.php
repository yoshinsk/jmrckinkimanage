<?php
// Path: tests/billing/member_opening.lab.php
// 機能: 隔離DBの接続内だけで受付日時・正本・料金・既存明細の境界を検証する。
declare(strict_types=1);
if(PHP_SAPI!=='cli'){exit(1);}
require '/srv/auth/src/bootstrap.php';
restore_exception_handler();
$db=new PDO('mysql:host=db;dbname=jmrckinki_auth_lab;charset=utf8mb4','lab_fixture','lab_fixture_only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='jmrckinki_auth_lab'){exit(1);}
// テーブルをこのセッションだけに限定。既存の検証用申請やサーバー時計は変えない。
$db->exec("CREATE TEMPORARY TABLE portal_years AS SELECT * FROM jmrckinki_auth_lab.portal_years WHERE 0;
    CREATE TEMPORARY TABLE portal_fee_rules AS SELECT * FROM jmrckinki_auth_lab.portal_fee_rules WHERE 0;
    CREATE TEMPORARY TABLE jmrc_entry_fees(entry_id INT,item_name VARCHAR(100),amount INT);
    CREATE TEMPORARY TABLE jmrc_entries(id INT,event_id INT);
    CREATE TEMPORARY TABLE jmrc_events(id INT,event_date DATE);
    INSERT INTO portal_years(year,valid_from,valid_until,club_open_at,club_close_at,staff_open_at,member_self_open_at,source_mode,policy_version)
    VALUES(2027,'2026-12-31 15:00:00','2027-12-31 15:00:00','2026-12-01','2027-03-31','2026-12-01','2026-12-31 15:00:00','shadow','fixture');
    INSERT INTO portal_fee_rules(year,purpose_code,member_type,amount_yen,charge_unit,valid_from,valid_until,enabled)
    SELECT year,'membership_fee','general',2000,'year',valid_from,valid_until,1 FROM portal_years;");
$service=new \Jmrc\Operations\PreparationService($db,jmrc_auth_config());
$plan=static fn(string $date)=>$service->memberOpening(7,new DateTimeImmutable($date,new DateTimeZone('Asia/Tokyo')));
$check=static function(string $name,bool $valid):void{
    if(!$valid){throw new RuntimeException($name);}
    echo $name." PASS\n";
};
$start='2027-01-01 00:00:00';
$held=$plan($start);
$check('M6 正本切替前は開始時刻でも保留',$held['dates_match']&&$held['fee_ready']&&!$held['form_open']&&!$held['portal_source']);
$db->exec("UPDATE portal_years SET source_mode='portal' WHERE policy_version='fixture'");
$check('M6 開始直前は閉じる',!$plan('2026-12-31 23:59:59.999999')['form_open']);
$check('M6 日本時間の開始時刻から有効',$plan($start)['form_open']);
$check('M6 年度最終の瞬間まで有効',$plan('2027-12-31 23:59:59.999999')['form_open']);
$end=$plan('2028-01-01 00:00:00');
$check('M6 年度終了時に受付と料金が失効',!$end['form_open']&&!$end['fee_ready']);
$db->exec("INSERT INTO jmrc_events VALUES(1,'2027-01-05'),(2,'2026-12-31');
    INSERT INTO jmrc_entries VALUES(1,1),(2,2);
    INSERT INTO jmrc_entry_fees VALUES(1,'JMRC共済',1000),(2,'JMRC個人入会金',2000),(1,'JMRC個人入会金',0),(1,'JMRC個人会員費 2027',2000);
    UPDATE portal_fee_rules SET amount_yen=2500 WHERE year=2027");
$wrong=$plan($start);
$check('M5 共済・前年・0円を除き誤った年額を検出',$wrong['legacy_fee_count']===1&&!$wrong['fee_ready']);
