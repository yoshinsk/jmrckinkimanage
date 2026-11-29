<?php
// Path: tests/operator_lab/login_context.php
// 機能: 検証サイト固有の戻り先補完と、明示した値・不正入力・他画面の不変をCLIだけで検証する。
declare(strict_types=1);
require __DIR__.'/../../scripts/operator_lab/guard.php';
$cases=0;
foreach([[],['email'=>'synthetic@example.invalid','password'=>'lab-only']] as $post){
    $get=[];operator_lab_login_context('/entry/login.php',$get,$post);
    if($get!==['app'=>'manage','return_key'=>'dashboard']){throw new RuntimeException('Missing default context');}$cases++;
}
foreach(['app','return_key','next'] as $key)foreach(['','unknown',[],null] as $value)foreach(['get','post'] as $source){
    $get=$source==='get'?[$key=>$value]:[];$post=$source==='post'?[$key=>$value]:[];$before=$get;
    operator_lab_login_context('/entry/login.php',$get,$post);
    if($get!==$before){throw new RuntimeException('Explicit input changed');}$cases++;
}
foreach(['/manage/','/manage/logout.php','/entry/entrant/events.php'] as $path){
    $get=[];operator_lab_login_context($path,$get,[]);
    if($get!==[]){throw new RuntimeException('Other route changed');}$cases++;
}
echo json_encode(['status'=>'PASS','cases'=>$cases]);
