<?php
// Path: tests/club/club_identity_http.php
// 機能: 同一JAF番号の新規・旧台帳・名簿クラブを架空データで分離し、6桁競合・権限混同・履歴改変を拒否する。
declare(strict_types=1);
(function()use($db):void{
    $cfg=require '/srv/private/auth.config.php';$s=new \Jmrc\Club\ClubIntakeService($db,$cfg);
    $saved=$db->query('SELECT club_open_at,club_close_at,source_mode FROM portal_years WHERE year=2027')->fetch(PDO::FETCH_ASSOC);
    $db->exec("UPDATE portal_years SET club_open_at=UTC_TIMESTAMP()-INTERVAL 1 DAY,club_close_at=UTC_TIMESTAMP()+INTERVAL 1 DAY,source_mode='shadow' WHERE year=2027");
    $protected=$db->query('CHECKSUM TABLE users,entrants,jmrc_entries,jmrc_entry_fees,jmrc_events,jmrc_annual_memberships')->fetchAll(PDO::FETCH_ASSOC);
    $oldRows=$db->query('SELECT * FROM jmrc_affiliated_clubs ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $input=array_fill_keys(array_keys(\Jmrc\Club\ClubRegistrationData::LABELS),'架空');
    $input=array_replace($input,['club_name'=>'架空同番号Ⅰ','club_short'=>'同番号Ⅰ','region'=>'27','jaf_kind'=>'official','membership_kind'=>'regular','registration_kind'=>'new','same_contact'=>'1','company'=>'','club_postcode'=>'000-0000','rep_postcode'=>'0000000','rep_email'=>'club@example.invalid','rep_phone'=>'0000000000','rep_mobile'=>'','contact_postcode'=>'','contact_email'=>'','candidate_ref'=>'','jaf_number'=>'99968']);
    $made=[];$clubs=[];$legacy=[];$office=new Browser();$office->login(7);
    $submit=static function(int $user,array $extra=[])use($s,$input,&$made):array{$r=$s->submit($user,2027,array_replace($input,$extra),bin2hex(random_bytes(24)));$made[]=$r;return $r;};
    $link=static function(array $r,int $club=0,int $old=0,string $roster='')use($s,$db,&$clubs):array{
        $out=$s->link(7,(int)$r['id'],1,$club,$r['data']['jaf_number'],true,$old,$roster);
        $cy=(int)$out['club_year_id'];$internal=(int)$db->query('SELECT club_id FROM portal_club_years WHERE id='.$cy)->fetchColumn();$clubs[$internal]=true;
        return [$out,$internal];
    };
    $reject=static function(callable $operation,string $label,int $status=409):void{
        try{$operation();check($label,false);}catch(\Jmrc\Auth\HttpFailure $e){check($label,$e->status===$status);}
    };
    try{
        $a=$submit(1);[$a,$aid]=$link($a);
        $reject(static fn()=>$submit(2,['club_name'=>'架空　同番号Ⅰ','rep_address'=>'変更後']),'別アカウント・住所変更・空白差でも同じクラブの二重申請を拒否');
        $b=$submit(2,['jaf_kind'=>'affiliated','club_name'=>'別の架空同番号Ⅲ']);[$b,$bid]=$link($b);
        check('同じ5桁の新規クラブを異なる内部IDで年度登録',$aid!==$bid&&(int)$db->query("SELECT COUNT(*) FROM portal_clubs WHERE fixed_code='99968'")->fetchColumn()===2);
        check('異なる6桁コードを維持',$db->query('SELECT display_code FROM portal_club_years WHERE id='.(int)$a['club_year_id'])->fetchColumn()==='199968'&&$db->query('SELECT display_code FROM portal_club_years WHERE id='.(int)$b['club_year_id'])->fetchColumn()==='299968');
        $access=new \Jmrc\Club\ClubService($db,$cfg['data_key']);$access->requireAccess(1,$aid);$access->requireAccess(2,$bid);
        $reject(static fn()=>$access->requireAccess(1,$bid),'5桁が同じでも別クラブの申請者権限を流用しない',403);
        $reject(static fn()=>$access->requireAccess(2,$aid),'反対方向の権限混同も拒否',403);
        check('同番号クラブへ代表権限を自動付与しない',(int)$db->query('SELECT COUNT(*) FROM portal_user_role_grants WHERE scope_club_id IN ('.$aid.','.$bid.')')->fetchColumn()===0);
        $c=$submit(2,['club_name'=>'6桁衝突の架空クラブ']);$count=(int)$db->query('SELECT COUNT(*) FROM portal_clubs')->fetchColumn();
        $reject(static fn()=>$s->update(2,(int)$c['id'],1,$input),'別申請の訂正を使った二重申請も拒否');
        $response=$office->request('/manage/club-register.php?format=json',['action'=>'link','id'=>$c['id'],'row_version'=>1,'fixed_code'=>'99968','checked'=>'1','_csrf'=>identity($office)['csrf']]);
        check('年度6桁重複はHTTP409で確認待ち',$response['status']===409&&str_contains($response['body'],'6桁'));
        check('6桁衝突でも半端な台帳・年度行・履歴を作らない',(int)$db->query('SELECT COUNT(*) FROM portal_clubs')->fetchColumn()===$count&&$s->read(7,(int)$c['id'])['review_state']==='submitted'&&(int)$db->query('SELECT COUNT(*) FROM portal_club_intake_revisions WHERE intake_id='.(int)$c['id'])->fetchColumn()===0);
        // N39: 新規申請の重複をJAFが訂正した場合だけ、既存の差し戻し・訂正・照合で接続する。
        $original=$db->query('SELECT * FROM portal_clubs WHERE id='.$aid)->fetch(PDO::FETCH_ASSOC);$originalYear=$db->query('SELECT * FROM portal_club_years WHERE id='.(int)$a['club_year_id'])->fetch(PDO::FETCH_ASSOC);
        check('N39 6桁競合の応答はJAF確認と訂正再申請を案内',str_contains($response['body'],'JAFの訂正後の番号')&&str_contains($response['body'],'差し戻し'));
        $returned=$s->returnForCorrection(7,(int)$c['id'],1,'架空試験：JAFの訂正通知を事務局が確認。99969へ訂正して再申請してください');
        $reject(static fn()=>$s->link(7,(int)$c['id'],2,0,'99969',true),'N39 差し戻し中は番号だけ変えて接続できない');
        $corrected=$s->update(2,(int)$c['id'],2,array_replace($c['data'],['jaf_number'=>'９９９６９']));
        check('N39 同じ申請番号のまま半角の訂正番号を保存',(int)$corrected['id']===(int)$c['id']&&$corrected['data']['jaf_number']==='99969'&&$corrected['review_state']==='submitted');
        $reject(static fn()=>$s->link(7,(int)$c['id'],3,0,'99968',true),'N39 事務局が旧番号を送っても接続しない');
        $reject(static fn()=>$s->link(7,(int)$c['id'],3,0,'99969',false),'N39 訂正番号の照合チェックなしでは接続しない');
        $reject(static fn()=>$s->link(2,(int)$c['id'],3,0,'99969',true),'N39 申請者本人は訂正後も事務局照合できない',403);
        $corrected=$s->link(7,(int)$c['id'],3,0,'99969',true);$newClub=(int)$db->query('SELECT club_id FROM portal_club_years WHERE id='.(int)$corrected['club_year_id'])->fetchColumn();$clubs[$newClub]=true;
        check('N39 訂正番号を事務局が照合し別クラブとして接続',$newClub!==$aid&&$newClub!==$bid&&$db->query('SELECT display_code FROM portal_club_years WHERE id='.(int)$corrected['club_year_id'])->fetchColumn()==='199969'&&(int)$corrected['matched_by']===7);
        check('N39 差し戻し・本人訂正・事務局接続の履歴を保持',array_map('intval',$db->query('SELECT actor_user_id FROM portal_club_intake_revisions WHERE intake_id='.(int)$c['id'].' ORDER BY row_version')->fetchAll(PDO::FETCH_COLUMN))===[7,2,7]);
        check('N39 先に登録したクラブのコードと年度履歴を変更しない',$original===$db->query('SELECT * FROM portal_clubs WHERE id='.$aid)->fetch(PDO::FETCH_ASSOC)&&$originalYear===$db->query('SELECT * FROM portal_club_years WHERE id='.(int)$a['club_year_id'])->fetch(PDO::FETCH_ASSOC));
        $reject(static fn()=>$s->link(7,(int)$c['id'],3,0,'99969',true),'N39 訂正後も接続の再送で二重登録しない');
        $choices=$s->candidates(1,'99968');$refs=array_column($choices,'ref');
        check('5桁検索は双方の明示内部IDを返す',in_array('portal:'.$aid,$refs,true)&&in_array('portal:'.$bid,$refs,true));
        // 同一番号の旧クラブは、番号ではなく選択された旧行IDをそれぞれ引き継ぐ。
        foreach(['199967','299967'] as $code){$p=$db->prepare("INSERT INTO jmrc_affiliated_clubs(club_code,name,short_name,branch_name,format_status,join_date) VALUES(?,?,'架空','架空','架空','2020-01-01')");$p->execute([$code,'架空旧台帳'.$code]);$legacy[]=(int)$db->lastInsertId();}
        $l1=$submit(1,['jaf_number'=>'99967','registration_kind'=>'renewal','candidate_ref'=>'legacy:'.$legacy[0]]);[, $lid1]=$link($l1,0,$legacy[0]);
        $l2=$submit(2,['jaf_number'=>'99967','club_name'=>'別の旧台帳クラブ','jaf_kind'=>'affiliated','registration_kind'=>'renewal','candidate_ref'=>'legacy:'.$legacy[1]]);[, $lid2]=$link($l2,0,$legacy[1]);
        check('同一JAF番号でも旧台帳IDごとの明示対応を維持',$lid1!==$lid2&&(int)$db->query('SELECT legacy_affiliated_id FROM portal_clubs WHERE id='.$lid1)->fetchColumn()===$legacy[0]&&(int)$db->query('SELECT legacy_affiliated_id FROM portal_clubs WHERE id='.$lid2)->fetchColumn()===$legacy[1]);
        $wrong=$submit(2,['jaf_number'=>'99968','club_name'=>'番号確認用','registration_kind'=>'renewal']);
        $reject(static fn()=>$s->link(7,(int)$wrong['id'],1,$lid1,'99968',true),'別の5桁の内部IDへは接続しない');
        // 同時提出の勝者だけが申請を保存し、もう一方は409となる。
        $when=microtime(true)+0.5;$workers=[];$statuses=[];
        foreach([1,2] as $actor){
            $proc=proc_open([PHP_BINARY,'/srv/tests/concurrent_identity.php',(string)$when,(string)$actor,'submit'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
            fwrite($pipes[0],json_encode(array_replace($input,['jaf_number'=>'95876','rep_address'=>'架空住所'.$actor]),JSON_THROW_ON_ERROR));
            fclose($pipes[0]);$workers[]=[$proc,$pipes];
        }
        foreach($workers as [$proc,$pipes]){
            $result=json_decode(stream_get_contents($pipes[1]),true,512,JSON_THROW_ON_ERROR);
            $err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
            check('同時提出ワーカーの正常終了 '.count($statuses),proc_close($proc)===0&&$err==='');
            if(isset($result['id'])){$made[]=$result;}
            $statuses[]=$result['status'];
        }
        sort($statuses);check('同じ年度の同じクラブを別の申請者が同時提出しても1件だけ保存',$statuses===[200,409]);
        $race=[$submit(1,['jaf_number'=>'99966']),$submit(2,['jaf_number'=>'99966','club_name'=>'同番号の別クラブ'])];$workers=[];$statuses=[];$when=microtime(true)+0.5;
        foreach($race as $r){$pipes=[];$p=proc_open([PHP_BINARY,'/srv/tests/concurrent_identity.php',(string)$when,(string)$r['id']],[1=>['pipe','w'],2=>['pipe','w']],$pipes);$workers[]=[$p,$pipes];}
        foreach($workers as [$p,$pipes]){$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);check('6桁競合同時接続のワーカー正常終了 '.count($statuses),proc_close($p)===0&&$err==='');$statuses[]=json_decode($out,true,512,JSON_THROW_ON_ERROR)['status'];}
        sort($statuses);$raceIds=$db->query("SELECT id FROM portal_clubs WHERE fixed_code='99966'")->fetchAll(PDO::FETCH_COLUMN);foreach($raceIds as $internal){$clubs[(int)$internal]=true;}
        check('同じ6桁の同時接続は片方だけ成功し台帳は1件',$statuses===[200,409]&&count($raceIds)===1);
        // 公開名簿のコードのみ利用し、連絡先は全て架空。名簿の2クラブを同じ5桁で結合しない。
        $r1=$submit(1,['jaf_number'=>'27089','jaf_kind'=>'affiliated','registration_kind'=>'renewal','candidate_ref'=>'roster2026:227089']);[, $rid1]=$link($r1,0,0,'227089');
        $r2=$submit(2,['jaf_number'=>'27089','club_name'=>'名簿の別クラブ','jaf_kind'=>'associate','registration_kind'=>'renewal','candidate_ref'=>'roster2026:327089']);[, $rid2]=$link($r2,0,0,'327089');
        check('同じ5桁の名簿2件は別内部ID',$rid1!==$rid2);
        check('名簿の明示対応を永続化',$db->query('SELECT roster2026_code FROM portal_clubs WHERE id='.$rid1)->fetchColumn()==='227089'&&$db->query('SELECT roster2026_code FROM portal_clubs WHERE id='.$rid2)->fetchColumn()==='327089');
        $refs=array_column($s->candidates(1,'27089'),'ref');
        check('照合後の更新候補は既存内部IDへ置き換わる',in_array('portal:'.$rid1,$refs,true)&&in_array('portal:'.$rid2,$refs,true)&&!in_array('roster2026:227089',$refs,true)&&!in_array('roster2026:327089',$refs,true));
        $count=(int)$db->query('SELECT COUNT(*) FROM portal_clubs')->fetchColumn();
        $reject(static fn()=>$submit(1,['jaf_number'=>'27089','club_name'=>'改称後','jaf_kind'=>'official','registration_kind'=>'renewal','candidate_ref'=>'roster2026:227089']),'同じ名簿候補と番号の再申請は照合前に拒否');
        check('名簿再選択でも内部IDは増えない',(int)$db->query('SELECT COUNT(*) FROM portal_clubs')->fetchColumn()===$count);
        check('shadow年度の資格を有効化しない',!(new \Jmrc\Club\ClubEligibility($db))->evaluate((int)$a['club_year_id'])['active']);
    }finally{
        foreach($made as $m){$id=(int)$m['id'];$cy=$db->query('SELECT club_year_id FROM portal_club_intakes WHERE id='.$id)->fetchColumn();$db->exec('DELETE FROM portal_club_intake_revisions WHERE intake_id='.$id);$db->exec('DELETE FROM portal_club_intakes WHERE id='.$id);if($cy){$db->exec('DELETE FROM portal_club_years WHERE id='.(int)$cy);}$db->exec('DELETE FROM portal_applications WHERE id='.(int)$m['application_id']);}
        foreach(array_keys($clubs) as $id){$db->exec('DELETE FROM portal_clubs WHERE id='.$id);}foreach($legacy as $id){$db->exec('DELETE FROM jmrc_affiliated_clubs WHERE id='.$id);}
        $p=$db->prepare('UPDATE portal_years SET club_open_at=?,club_close_at=?,source_mode=? WHERE year=2027');$p->execute(array_values($saved));
    }
    check('既存エントリー・会費・受付設定・アカウントを変更しない',$protected===$db->query('CHECKSUM TABLE users,entrants,jmrc_entries,jmrc_entry_fees,jmrc_events,jmrc_annual_memberships')->fetchAll(PDO::FETCH_ASSOC));
    check('元の旧クラブコード・履歴を保持',$oldRows===$db->query('SELECT * FROM jmrc_affiliated_clubs ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
})();
