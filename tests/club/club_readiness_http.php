<?php
// Path: tests/club/club_readiness_http.php
// 機能: 架空データだけで開始準備の担当人数、実操作との一致、失効境界、自己承認禁止と非更新性を確認する。
declare(strict_types=1);
(function()use($db):void{
    if($db->query('SELECT DATABASE()')->fetchColumn()!=='jmrckinki_auth_lab'){throw new RuntimeException('隔離DB以外では実行できません');}
    $tables=$db->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
    $fingerprint=static fn()=>$db->query('CHECKSUM TABLE '.implode(',',array_map(static fn($t)=>'`'.$t.'`',$tables)))->fetchAll(PDO::FETCH_ASSOC);
    $before=$fingerprint();$db->beginTransaction();
    try{
        // 既存fixtureの職務権限を一時的に除外し、誰が数えられたかを明確にする。必ずrollbackする。
        $db->exec("UPDATE portal_user_role_grants SET status='revoked'; DELETE FROM portal_role_permissions");
        $roles=$db->query('SELECT code,id FROM portal_roles')->fetchAll(PDO::FETCH_KEY_PAIR);
        $perm=$db->prepare('INSERT INTO portal_role_permissions(role_id,permission_code) VALUES(?,?)');
        foreach(['FINANCE'=>['profiles.correct'],'OFFICE'=>['club.registration.write','billing.confirm','billing.correct'],
            'COMMITTEE'=>['club.registration.write','billing.confirm','billing.correct'],'APPROVER'=>['club.registration.approve']] as $role=>$permissions){
            foreach($permissions as $permission){$perm->execute([$roles[$role],$permission]);}
        }
        foreach([95001,95002,95003,95004,95005] as $id){
            $s=$db->prepare('INSERT INTO users(id,role_id,email,email_verified,password_hash) VALUES(?,3,?,1,?)');
            $s->execute([$id,'ready'.$id.'@example.invalid','not-a-login-password']);$db->exec('INSERT INTO portal_account_controls(user_id) VALUES('.$id.')');
        }
        $now=new DateTimeImmutable($db->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn(),new DateTimeZone('UTC'));
        $stamp=static fn(DateTimeImmutable $t)=>$t->format('Y-m-d H:i:s.u');
        $from=$stamp($now->modify('-1 day'));$end=$stamp($now->modify('+2 days'));$opening=$stamp($now->modify('+1 day'));
        $grant=static function(int $user,string $role)use($db,$roles,$from):int{
            $s=$db->prepare("INSERT INTO portal_user_role_grants(user_id,role_id,scope_type,status,valid_from,granted_by,approved_by) VALUES(?,?,'global','active',?,7,7)");
            $s->execute([$user,$roles[$role],$from]);return (int)$db->lastInsertId();
        };
        $grant(95001,'FINANCE');$office=$grant(95002,'OFFICE');$approve=$grant(95003,'APPROVER');
        $s=$db->prepare("UPDATE portal_years SET source_mode='shadow',club_open_at=?,club_close_at=?,valid_until=? WHERE year=2027");
        $s->execute([$opening,$stamp($now->modify('+30 days')),$stamp($now->modify('+365 days'))]);
        $service=new \Jmrc\Operations\PreparationService($db,[]);$duties=new \Jmrc\Club\ClubDuties($db);
        $read=static fn()=>$service->clubOpening(95001,2027,$now);
        $counts=static fn($data)=>array_column($data['staff_readiness']['items'],'current_count');
        $data=$read();
        check('開始準備は実際に4操作を行える人数を表示',$counts($data)===[1,1,1,1]&&$data['staff_readiness']['all_duties_available']);
        check('準備人数と実操作の役職・権限条件が一致',$duties->allowed(95002,'review')&&$duties->allowed(95002,'record')&&!$duties->allowed(95003,'record')&&$duties->allowed(95003,'approve'));
        $encoded=json_encode($data['staff_readiness']);
        check('担当者の個人情報・内部IDを返さない',!str_contains($encoded,'9500')&&!str_contains($encoded,'example.invalid')&&!str_contains($encoded,'password'));
        check('担当者が揃っても開始・書込・正本を切替えない',!$data['opening_authorized']&&!$data['writes_enabled']&&!$data['intake_enabled']&&$data['source_mode']==='shadow');
        $db->exec("DELETE FROM portal_role_permissions WHERE role_id=".(int)$roles['OFFICE']." AND permission_code='billing.correct'");
        check('入金記録はできても訂正権限の欠落を別に検出',$counts($read())===[1,1,0,1]&&!$read()['staff_readiness']['all_duties_available']);
        $perm->execute([$roles['OFFICE'],'billing.correct']);
        $grant(95002,'COMMITTEE');
        check('同じ人の複数の記録役職を重複人数にしない',$counts($read())===[1,1,1,1]);
        $perm->execute([$roles['FINANCE'],'club.registration.approve']);
        check('役職が違えば承認権限コードだけで人数を増やさない',$duties->actors('approve',$now)===[95003]);
        $db->exec('UPDATE users SET email_verified=0 WHERE id=95003');
        check('メール未確認の承認者を除外',$counts($read())[3]===0&&!$duties->allowed(95003,'approve'));
        $db->exec("UPDATE users SET email_verified=1 WHERE id=95003; UPDATE portal_account_controls SET status='blocked' WHERE user_id=95003");
        check('停止中のアカウントを除外',$counts($read())[3]===0&&!$duties->allowed(95003,'approve'));
        $db->exec("UPDATE portal_account_controls SET status='active' WHERE user_id=95003");
        foreach(["status='pending'","status='revoked'","revoked_at=UTC_TIMESTAMP(6)","approved_by=NULL,bootstrap_approval_ref=NULL","scope_type='club',scope_club_id=1"] as $change){
            $db->exec('UPDATE portal_user_role_grants SET '.$change.' WHERE id='.$approve);
            check('未承認・取消・クラブ限定の権限を準備人数から除外 '.$change,$counts($read())[3]===0&&!$duties->allowed(95003,'approve'));
            $db->exec("UPDATE portal_user_role_grants SET status='active',revoked_at=NULL,approved_by=7,scope_type='global',scope_club_id=NULL WHERE id=".$approve);
        }
        $db->exec("UPDATE portal_user_role_grants SET approved_by=NULL,bootstrap_approval_ref='LAB-readiness' WHERE id=".$approve);
        check('明示的な初期承認参照を持つ権限は実操作と同様に有効',$counts($read())[3]===1&&$duties->allowed(95003,'approve'));
        $s=$db->prepare('UPDATE portal_user_role_grants SET valid_from=?,valid_until=? WHERE id=?');
        $s->execute([$stamp($now),$end,$approve]);
        check('権限開始の時刻を含む',$counts($read())[3]===1);
        $s->execute([$stamp($now->modify('+1 microsecond')),$end,$approve]);
        check('権限開始の1マイクロ秒前は含めない',$counts($read())[3]===0);
        $s->execute([$from,$stamp($now),$approve]);
        check('権限終了の時刻を含めない',$counts($read())[3]===0&&!$duties->allowed(95003,'approve'));
        $s->execute([$from,$stamp($now->modify('+1 microsecond')),$approve]);
        $data=$read();
        check('現在有効でも設定開始日時に失効する担当者を検出',$counts($data)[3]===1&&$data['staff_readiness']['items'][3]['at_opening_count']===0&&!$data['staff_readiness']['all_duties_available_at_opening']);
        $s->execute([$from,null,$approve]);$grant(95003,'OFFICE');
        check('承認者の記録担当兼任は妨げない',$counts($read())===[2,2,2,1]&&$duties->allowed(95003,'record'));
        $s=$db->prepare("INSERT INTO portal_applications(kind,applicant_user_id,year,status,request_key) VALUES('club',95003,2027,?,?)");
        foreach(['submitted','draft','returned','approved','cancelled'] as $status){$s->execute([$status,'lab-ready-'.bin2hex(random_bytes(16))]);}
        check('唯一の承認者本人の提出済み申請だけ別承認者を求める',$read()['staff_readiness']['submitted_without_other_approver']===1);
        $grant(95004,'APPROVER');
        check('別の承認者がいれば自己承認による行き止まりはない',$read()['staff_readiness']['submitted_without_other_approver']===0);
        $db->exec('DELETE FROM portal_role_permissions WHERE role_id='.(int)$roles['APPROVER']);
        $all=(int)$db->query("SELECT COUNT(*) FROM portal_applications WHERE kind='club' AND year=2027 AND status='submitted'")->fetchColumn();
        check('役職があっても操作権限のない承認者は数えない',$counts($read())[3]===0&&$read()['staff_readiness']['submitted_without_other_approver']===$all);
        $db->exec('UPDATE portal_user_role_grants SET status=\'revoked\' WHERE user_id<>95001');$data=$read();
        check('担当者が全員不在でも準備完了としない',$counts($data)===[0,0,0,0]&&!$data['staff_readiness']['all_duties_available']&&!$data['staff_readiness']['all_duties_available_at_opening']);
        $stable=$fingerprint();$read();check('担当人数の確認は業務表・権限表を更新しない',$stable===$fingerprint());
    }finally{$db->rollBack();}
    check('担当人数の境界試験後は全表を元に戻す',$before===$fingerprint());
})();
