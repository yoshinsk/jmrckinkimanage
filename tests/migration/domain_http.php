<?php
// Path: tests/migration/domain_http.php
// 機能: 外部通信できない隔離環境で、新ホストの既存ログイン・権限・同じ保存ファイルと旧URL転送・復元を検証する。
declare(strict_types=1);
if(PHP_SAPI!=='cli'){exit(1);}
define('JMRC_HTTP_HELPERS_ONLY',true);require '/srv/tests/run_http.php';$results=[];
set_exception_handler(static function(Throwable $e):void{global $results;fwrite(STDERR,'Domain test failed: '.$e->getMessage().' / last: '.($results?end($results)['case']:'none')."\n");exit(1);});
$phase=$argv[1]??'new';$new=new Browser('https://jmrc-kinki.com');$old=new Browser('https://gymkinki.com');
if($phase==='new'){
    check('新ホスト 未認証の個人情報参照は拒否',$new->request('/manage/identity.php')['status']===401);
    foreach([1,2,3,7] as $id){
        $new=new Browser('https://jmrc-kinki.com');$r=$new->login($id,['app'=>'manage','return_key'=>'dashboard']);
        check('新ホスト 既存ID・パスワードでサインイン '.$id,$r['status']===303&&$r['location']==='/manage/');
        $entry=identity($new,'entry');$manage=identity($new);
        check('新ホスト entryとmanageで同じID・権限 '.$id,$entry===$manage&&$manage['uid']===$id);
        check('新ホスト マイページ '.$id,$new->request('/manage/')['status']===200);
        if($id===3){check('新ホスト エントラントの事務局参照拒否',$new->request('/manage/preparation.php?format=json')['status']===403);}
        $logout=$new->request('/manage/logout.php',['_csrf'=>$manage['csrf']]);
        check('新ホスト 両アプリのログアウト '.$id,in_array($logout['status'],[302,303],true)&&$new->request('/entry/identity.php')['status']===401);
    }
    $old->login(3);$fresh=new Browser('https://jmrc-kinki.com');
    check('旧Cookieを新ホストへ引き継がず再サインイン',$fresh->request('/manage/identity.php')['status']===401);
    $storage=null;
    foreach(['https://web','https://jmrc-kinki.com','https://gymkinki.com'] as $host){
        $b=new Browser($host);check('共通保存領域の架空ファイル '.$host,$b->request('/migration-storage.txt')['body']==='fixture-storage-preserved');
        $probe=json_decode($b->request('/migration-storage.php')['body'],true,512,JSON_THROW_ON_ERROR);
        check('同じ保存ファイルのハッシュとinode '.$host,$probe['sha256']===hash('sha256','fixture-storage-preserved')&&($storage===null||$storage===$probe));$storage=$probe;
    }
    check('秘密設定を新ホストで公開しない',$fresh->request('/private/auth.config.php')['status']===404);
}elseif($phase==='redirect'){
    foreach(['/entry/login.php?app=manage&return_key=dashboard','/manage/card-check.php','/practice/','/entry/forum/','/announce.php','/entry/forum_new/','/migration-storage.txt'] as $path){
        $r=$old->request($path);check('旧URLのパス・クエリー保持 '.$path,$r['status']===302&&$r['location']==='https://jmrc-kinki.com'.$path);
    }
    $r=$old->request('/manage/club-register.php',['action'=>'submit','unsubmitted'=>'fixture']);
    check('旧フォームをPOST再送・登録しない',$r['status']===409&&$r['location']===null);
    check('旧通知ファイルを転送から除外',$old->request('/firebase-messaging-sw.js')['status']===200);
    check('新ホストを自己転送しない',$new->request('/manage/identity.php')['status']===401);
}elseif($phase==='rollback'){
    check('経路復元後に旧ホストで既存ログイン',$old->login(3)['status']===303&&identity($old)['uid']===3);
    check('経路復元後も保存領域を維持',$old->request('/migration-storage.txt')['body']==='fixture-storage-preserved');
}else{throw new RuntimeException('Unknown test phase');}
echo json_encode(['status'=>'PASS','cases'=>$results,'phase'=>$phase],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
