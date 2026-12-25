<?php
// Path: tests/auth/review_members_xlsx.php
// 機能: 架空会員のExcel出力で12列・文字列型・秘密項目の除外・CSRF・版・非更新性を検証する。
declare(strict_types=1);
(function()use($db,$rPost):void{
    if($db->query('SELECT DATABASE()')->fetchColumn()!=='jmrckinki_auth_lab'){throw new RuntimeException('隔離DB以外では実行できません');}
    $inspect=static function(string $bytes):array{
        $path=tempnam(sys_get_temp_dir(),'lab-members-');$zip=new ZipArchive();$open=false;
        try{
            if($path===false||!chmod($path,0600)||file_put_contents($path,$bytes)!==strlen($bytes)||$zip->open($path)!==true){throw new RuntimeException('架空Excelを読み込めません');}$open=true;
            $sheet=$zip->getFromName('xl/worksheets/sheet1.xml');$doc=new DOMDocument();
            if(!is_string($sheet)||!$doc->loadXML($sheet,LIBXML_NONET)){throw new RuntimeException('架空ExcelのXMLを読み込めません');}
            $xp=new DOMXPath($doc);$xp->registerNamespace('s','http://schemas.openxmlformats.org/spreadsheetml/2006/main');$rows=[];
            foreach($xp->query('//s:sheetData/s:row') as $row){$cells=[];foreach($xp->query('s:c',$row) as $cell){$cells[]=$xp->evaluate('string(s:is/s:t)',$cell);} $rows[]=$cells;}
            check('N42 Excelの全セルは数式ではなく文字列',$xp->query('//s:c[not(@t="inlineStr")]')->length===0&&$xp->query('//s:f')->length===0);
            $names=[];for($i=0;$i<$zip->numFiles;$i++){$names[]=$zip->getNameIndex($i);}
            check('N42 Excelにマクロ・外部リンク・添付データを含めない',!preg_grep('/vbaProject|externalLinks|embeddings|customXml/i',$names));
            return $rows;
        }finally{if($open){$zip->close();}if(is_string($path)&&is_file($path)){unlink($path);}}
    };
    $trial=new Browser();$trial->login(7);
    $rPost($trial,'operations','save',['status'=>'pending']);$rPost($trial,'overview','role',['role'=>'club']);
    $pending=$trial->request('/manage/review.php?screen=affiliations')['body'];
    check('N75 架空名簿も承認前は非表示・出力不可',!str_contains($pending,'確認 太郎')&&!str_contains($pending,'export_members')&&$rPost($trial,'affiliations','export_members')['status']===409&&$rPost($trial,'affiliations','export_members_excel')['status']===409);
    $rPost($trial,'overview','role',['role'=>'office']);$rPost($trial,'operations','save',['status'=>'unpaid']);
    $rPost($trial,'overview','role',['role'=>'club']);
    check('N75 架空の所属承認後は未入金でも名簿に表示',str_contains($trial->request('/manage/review.php?screen=affiliations')['body'],'確認 太郎')&&$rPost($trial,'affiliations','export_members')['status']===200);
    $office=new Browser();$office->login(7);$rPost($office,'operations','save',['status'=>'active']);$rPost($office,'overview','role',['role'=>'club']);
    $html=$office->request('/manage/review.php?screen=affiliations')['body'];
    check('N42 CSVとExcelを区別した保存ボタンを表示',str_contains($html,'架空CSVを保存')&&str_contains($html,'架空Excelを保存')&&str_contains($html,'aria-labelledby="members-excel-title"'));
    $response=$rPost($office,'affiliations','export_members_excel',['profile'=>['name'=>'CLIENT-SECRET']]);
    $rows=$inspect($response['body']);
    check('N42 架空Excelは10項目12欄・ヘッダーと1名だけ',$response['status']===200&&count($rows)===2&&$rows[0]===array_values(\Jmrc\Profile\ClubMemberView::FIELDS)&&count($rows[1])===12&&$rows[1][0]==='確認 太郎');
    check('N42 Excelの添付名とMIMEを固定',in_array('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',$office->lastHeaders,true)&&in_array('Content-Disposition: attachment; filename="jmrc-demo-members-not-for-submission.xlsx"',$office->lastHeaders,true));
    check('N42 Excelは生年月日・メール・POSTの任意値を含めない',!str_contains(json_encode($rows),'1990-04-01')&&!str_contains(json_encode($rows),'member@example.invalid')&&!str_contains(json_encode($rows),'CLIENT-SECRET'));
    file_put_contents('/tmp/review-members.xlsx',$response['body']);
    check('N42 架空ExcelもCSRF必須',$office->request('/manage/review.php?screen=affiliations',['action'=>'export_members_excel'])['status']===400);
    check('N42 ExcelのGET出力を拒否',$office->request('/manage/review.php?screen=affiliations&download=club-members-excel')['status']===403);
    check('N42 他画面からのExcel出力を拒否',$rPost($office,'clubs','export_members_excel')['status']===403);
    $none=new Browser();check('N42 未認証のExcel出力を拒否',$none->request('/manage/review.php?screen=affiliations',['action'=>'export_members_excel'])['status']===401);
    $entrant=new Browser();$entrant->login(1);check('N42 実権限のない利用者のExcel出力を拒否',$entrant->request('/manage/review.php?screen=affiliations',['action'=>'export_members_excel'])['status']===403);
    $rPost($office,'overview','role',['role'=>'public']);check('N42 公開立場での架空Excel出力を拒否',$rPost($office,'affiliations','export_members_excel')['status']===403);
    $state=JmrcReviewWorkspace::initial(7);$state['role']='club';$state['member']['submitted']=true;$state['member']['approved']=true;$state['license']=['number'=>'000123456789'];
    $state['profile']=['name'=>" =1+1",'postcode'=>'0000123','address'=>'<架空>&住所','entry_name'=>'走行ⅠⅢ','birthday'=>'SECRET-BIRTH','email'=>'SECRET-EMAIL','beneficiary'=>['SECRET-NESTED'],'beneficiary_phone'=>'+81-00-0000'];
    $model=new JmrcReviewWorkspace($state);$input=['instance'=>$state['instance'],'revision'=>(string)$state['revision']];$before=$model->state;$rows=$inspect($model->membersExcel($input));
    check('N42 Excelは先頭0とローマ数字とXML記号を保持',$rows[1][1]==='0000123'&&$rows[1][2]==='<架空>&住所'&&$rows[1][4]==='走行ⅠⅢ'&&$rows[1][5]==='000123456789');
    check('N42 Excelは数式風文字列を実行せず内容を保持',$rows[1][0]===" =1+1"&&$rows[1][11]==='+81-00-0000');
    check('N42 未許可項目・配列をExcelへ出さず状態も不変',$rows[1][7]===''&&!str_contains(json_encode($rows),'SECRET')&&$model->state===$before);
    $csv=$model->membersCsv($input);check('N42 共通化後もCSVの式対策・先頭0を維持',str_contains($csv,"' =1+1")&&str_contains($csv,'0000123')&&str_contains($csv,'000123456789'));
    $reject=static function(string $name,callable $fn,int $status):void{try{$fn();check($name,false);}catch(\Jmrc\Auth\HttpFailure $e){check($name,$e->status===$status);}};
    $model->state['revision']++;
    $reject('N42 古い版のExcelを拒否',fn()=>$model->membersExcel($input),409);
    $reject('N42 共通化後も古い版のCSVを拒否',fn()=>$model->membersCsv($input),409);
    $input['revision']=(string)$model->state['revision'];$input['instance']=str_repeat('0',32);
    $reject('N42 別操作のExcelを拒否',fn()=>$model->membersExcel($input),409);
    $input['instance']=$model->state['instance'];$model->state['member']['submitted']=false;
    $reject('N42 会員申請前のExcelを拒否',fn()=>$model->membersExcel($input),422);
})();
