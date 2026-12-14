# Path: tests/migration/validate_gateway.py
# 機能: 外部へ公開しないHTTPS/nginx/PHP8.4で、新ドメインの中継・保護・復元を架空データだけで検証する。
import importlib.util,json,os,time
from pathlib import Path
ROOT=Path(__file__).resolve().parents[2]
spec=importlib.util.spec_from_file_location('lab',ROOT/'tests/auth/validate_auth.py');lab=importlib.util.module_from_spec(spec);spec.loader.exec_module(lab)
NETWORK='jmrc-domain-gateway-internal-20261210';NAMES=['jmrc-domain-gateway-web-20261210','jmrc-domain-gateway-php-20261210'];LABEL='jmrc.domain.gateway.lab'

PROBE='''<?php
// 隔離用の通信fixture。実アカウント・DB・実設定は読み込まない。
session_name('GATEWAY_FIXTURE');session_save_path('/srv/sessions');session_set_cookie_params(['path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);session_start();
if($_SERVER['REQUEST_URI']==='/binary'){header('Content-Type: application/octet-stream');header('Content-Disposition: attachment; filename="fixture.bin"');echo "fixture\\x00\\xff";exit;}
if(str_starts_with($_SERVER['REQUEST_URI'],'/legacy-redirect')){header('Location: https://gymkinki.com/practice/?fixture=1',true,303);exit;}
if($_SERVER['REQUEST_URI']==='/login'&&($_POST['password']??'')==='fixture-password'){$_SESSION['uid']=123;}
header('Content-Type: application/json');header('Cache-Control: no-store');$p='/srv/gateway/fixture.bin';$s=stat($p);
echo json_encode(['method'=>$_SERVER['REQUEST_METHOD'],'uri'=>$_SERVER['REQUEST_URI'],'host'=>$_SERVER['HTTP_HOST'],'xff'=>$_SERVER['HTTP_X_FORWARDED_FOR']??'','xreal'=>$_SERVER['HTTP_X_REAL_IP']??'','forwarded'=>$_SERVER['HTTP_FORWARDED']??'','body_sha256'=>hash('sha256',file_get_contents('php://input')),'upload_sha256'=>isset($_FILES['file'])?hash_file('sha256',$_FILES['file']['tmp_name']):null,'uid'=>$_SESSION['uid']??null,'inode'=>$s['ino'],'storage_sha256'=>hash_file('sha256',$p),'php'=>PHP_VERSION]);
'''

CLIENT=r'''<?php
// CA・ホスト名を検証する内部HTTPSクライアント。Cookie値を結果へ出さない。
$cases=[];
function need($name,$ok){global $cases;if(!$ok){throw new RuntimeException($name);}$cases[]=['case'=>$name,'result'=>'PASS'];}
function request($host,$path,$method='GET',$body='',&$cookies=[],$extra=[]){
 $headers=['Connection: close',...$extra];if($cookies){$headers[]='Cookie: '.implode('; ',array_map(fn($k,$v)=>$k.'='.$v,array_keys($cookies),$cookies));}
 $ctx=stream_context_create(['http'=>['method'=>$method,'header'=>implode("\r\n",$headers),'content'=>$body,'follow_location'=>0,'ignore_errors'=>true,'timeout'=>10],'ssl'=>['cafile'=>'/srv/gateway/tls.crt','verify_peer'=>true,'verify_peer_name'=>true]]);
 $text=file_get_contents('https://'.$host.$path,false,$ctx);$all=$http_response_header;$h=[];$status=(int)explode(' ',$all[0])[1];
 foreach($all as $line){$pair=explode(': ',$line,2);if(count($pair)===2){$h[strtolower($pair[0])]=$pair[1];}if(preg_match('/^Set-Cookie: ([^=]+)=([^;]+)/i',$line,$m)){$cookies[$m[1]]=$m[2];}}
 return ['status'=>$status,'headers'=>$h,'body'=>$text,'data'=>json_decode($text,true)];
}
$phase=$argv[1];$new='jmrc-kinki.com';$old='gymkinki.com';$jar=[];$other=[];
if($phase==='active'){
 foreach(['/','/?source=test'] as $path){
  $r=request($new,$path);need('トップだけを案内サイトへ302',$r['status']===302&&$r['headers']['location']==='http://jmrc-kinki.net/'&&$r['headers']['referrer-policy']==='no-referrer');
 }
 foreach(['/manage/','/entry/','/entry/login.php','/practice/'] as $path){need('アプリを転送しない '.$path,request($new,$path)['status']===200);}
 $r=request($new,'/','POST','unsubmitted=1');need('トップPOSTは再送・登録しない',$r['status']===405&&!isset($r['headers']['location']));
 $uri='/capture?name=%E2%85%A0+x&code=%EF%BC%A1';$r=request($new,$uri,'GET','',$jar,['X-Forwarded-For: 198.51.100.77','Forwarded: for=198.51.100.88']);
 need('URI・クエリーをそのまま保持',$r['status']===200&&$r['data']['uri']===$uri);
 need('旧HostとPHP8.4を使う',$r['data']['host']==='gymkinki.com'&&str_starts_with($r['data']['php'],'8.4.'));
 need('接続元の偽装ヘッダーを除去',$r['data']['xff']===getenv('FIXTURE_CLIENT_IP')&&$r['data']['xreal']===$r['data']['xff']&&$r['data']['forwarded']==='');
 need('no-storeとSecure・HttpOnly Cookieを保持',$r['headers']['cache-control']==='no-store'&&str_contains($r['headers']['set-cookie'],'secure')&&str_contains($r['headers']['set-cookie'],'HttpOnly')&&!str_contains(strtolower($r['headers']['set-cookie']),'domain='));
 $body='{"fixture":"Ⅰ Ａ"}';$r=request($new,'/capture?post=1','POST',$body,$jar,['Content-Type: application/json']);need('POST本文・メソッドを変更しない',$r['data']['method']==='POST'&&$r['data']['body_sha256']===hash('sha256',$body));
 $r=request($new,'/login','POST','password=fixture-password',$jar,['Content-Type: application/x-www-form-urlencoded']);need('中継後も同じCookieでセッション継続',request($new,'/capture','GET','',$jar)['data']['uid']===123);
 $a=request($old,'/capture','GET','',$other);$b=request($new,'/capture','GET','',$jar);need('オリジンごとのCookieを維持',$a['data']['uid']===null&&$b['data']['uid']===123);need('同じ保存ファイルを参照',$a['data']['inode']===$b['data']['inode']&&$a['data']['storage_sha256']===$b['data']['storage_sha256']);
 $a=request($old,'/binary');$b=request($new,'/binary');need('バイナリ・添付ヘッダーを保持',$a['body']===$b['body']&&$a['headers']['content-disposition']===$b['headers']['content-disposition']);
 $upload='--fixture-boundary' . "\r\nContent-Disposition: form-data; name=\"file\"; filename=\"fixture.bin\"\r\nContent-Type: application/octet-stream\r\n\r\n" . 'fixture-file' . "\r\n--fixture-boundary--\r\n";
 $r=request($new,'/capture','POST',$upload,$jar,['Content-Type: multipart/form-data; boundary=fixture-boundary']);need('multipart添付の内容を保持',$r['data']['upload_sha256']===hash('sha256','fixture-file'));
 $r=request($new,'/legacy-redirect');need('旧絶対Locationだけを新URLへ変更',$r['status']===303&&$r['headers']['location']==='https://jmrc-kinki.com/practice/?fixture=1');
 foreach(['/deny'=>403,'/.well-known/acme-challenge/fixture'=>200,'/autodiscover/autodiscover.xml'=>204,'/plesk-stat/'=>403,'/internal-nginx-static-location/fixture'=>404] as $path=>$status){need('既存保護・Plesk経路を保持 '.$path,request($new,$path)['status']===$status);}
 $r=request('www.jmrc-kinki.com','/capture?a=1');need('wwwは新正規ホストへメソッド保持の307',$r['status']===307&&$r['headers']['location']==='https://jmrc-kinki.com/capture?a=1');
}elseif($phase==='bad_tls'){need('上流TLS不一致では502で閉じる',request($new,'/capture')['status']===502);need('上流障害試験でも旧ホストを維持',request($old,'/capture')['status']===200);
}elseif($phase==='rollback'){need('設定復元で新公開だけを戻す',request($new,'/capture')['status']===404);need('復元後も旧アプリ・保存領域を維持',request($old,'/capture')['status']===200);
}else{throw new RuntimeException('Unknown phase');}
echo json_encode(['status'=>'PASS','phase'=>$phase,'cases'=>$cases],JSON_THROW_ON_ERROR)."\n";
'''


def main():
    work=ROOT/'tmp'/('domain_gateway_lab_'+str(time.time_ns()));work.mkdir(parents=True)
    for name,text in [('probe.php',PROBE),('client.php',CLIENT)]: (work/name).write_text(text,encoding='utf-8')
    (work/'fixture.bin').write_bytes(b'fixture\x00\xff')
    linux=lab.linux_path(work)
    lab.command(['wsl.exe','-d','Ubuntu','--','openssl','req','-x509','-newkey','rsa:2048','-nodes','-keyout',linux+'/tls.key','-out',linux+'/tls.crt','-days','1','-subj','/CN=gymkinki.com','-addext','subjectAltName=DNS:gymkinki.com,DNS:jmrc-kinki.com,DNS:www.jmrc-kinki.com'])
    candidate=(ROOT/'design/phase2/jmrc-kinki-vhost-nginx.conf').read_text(encoding='utf-8').replace('/etc/pki/tls/certs/ca-bundle.crt','/srv/gateway/tls.crt')
    (work/'active.conf').write_text(candidate,encoding='utf-8')
    config='''worker_processes 1;
events { worker_connections 128; }
http {
 access_log off;
 server { listen 7081 ssl; server_name gymkinki.com;
 ssl_certificate /srv/gateway/tls.crt; ssl_certificate_key /srv/gateway/tls.key;
 location = /deny { return 403; }
 location / { include /etc/nginx/fastcgi_params; fastcgi_param SCRIPT_FILENAME /srv/gateway/probe.php; fastcgi_param HTTPS on; fastcgi_pass app:9000; }
 }
 server { listen 443 ssl; server_name gymkinki.com;
 ssl_certificate /srv/gateway/tls.crt; ssl_certificate_key /srv/gateway/tls.key;
 location / { proxy_pass https://127.0.0.1:7081; proxy_set_header Host gymkinki.com; }
 }
 server { listen 443 ssl; server_name jmrc-kinki.com www.jmrc-kinki.com;
 ssl_certificate /srv/gateway/tls.crt; ssl_certificate_key /srv/gateway/tls.key;
 location ~* ^/autodiscover/ { return 204; }
 location ^~ /.well-known/acme-challenge/ { return 200 fixture; }
 location ^~ /internal-nginx-static-location/ { internal; return 404; }
 location ~ ^/plesk-stat/ { return 403; }
 location / { return 404; }
 include /srv/gateway/active.conf;
 }
}
'''
    (work/'nginx.conf').write_text(config,encoding='utf-8');made=[];network=False;cases=[]
    try:
        lab.docker('network','create','--internal','--label',LABEL+'=true',NETWORK);network=True
        mount=['-v',linux+':/srv/gateway:ro']
        lab.docker('run','--detach','--name',NAMES[1],'--label',LABEL+'=true','--network',NETWORK,'--network-alias','app','--memory','256m',*mount,'jmrc-auth-php:20261027');made.append(NAMES[1])
        lab.docker('run','--detach','--name',NAMES[0],'--label',LABEL+'=true','--network',NETWORK,'--network-alias','gymkinki.com','--network-alias','jmrc-kinki.com','--network-alias','www.jmrc-kinki.com','--memory','128m',*mount,'nginx:1.28-alpine','nginx','-c','/srv/gateway/nginx.conf','-g','daemon off;');made.append(NAMES[0])
        ip=json.loads(lab.docker('inspect',NAMES[1]).stdout)[0]['NetworkSettings']['Networks'][NETWORK]['IPAddress']
        def check(phase):return json.loads(lab.docker('exec','-e','FIXTURE_CLIENT_IP='+ip,NAMES[1],'php','/srv/gateway/client.php',phase).stdout)['cases']
        lab.docker('exec',NAMES[0],'nginx','-t','-c','/srv/gateway/nginx.conf');cases+=check('active')
        (work/'active.conf').write_text(candidate.replace('proxy_ssl_name gymkinki.com;','proxy_ssl_name wrong.example.invalid;'),encoding='utf-8');lab.docker('exec',NAMES[0],'nginx','-s','reload','-c','/srv/gateway/nginx.conf');time.sleep(.3);cases+=check('bad_tls')
        (work/'active.conf').write_text('',encoding='utf-8');lab.docker('exec',NAMES[0],'nginx','-s','reload','-c','/srv/gateway/nginx.conf');time.sleep(.3);cases+=check('rollback')
        (work/'active.conf').write_text(candidate,encoding='utf-8');lab.docker('exec',NAMES[0],'nginx','-t','-c','/srv/gateway/nginx.conf');lab.docker('exec',NAMES[0],'nginx','-s','reload','-c','/srv/gateway/nginx.conf');time.sleep(.3);cases+=check('active')
        assert json.loads(lab.docker('network','inspect',NETWORK).stdout)[0]['Internal']
        assert all(not json.loads(lab.docker('inspect',n).stdout)[0]['HostConfig']['PortBindings'] for n in made)
        result={'status':'PASS','cases':cases,'fixture_only':True,'network_internal':True,'published_ports':[],'production_connections':0,'upstream_ca_hostname_verified':True}
        (ROOT/'tmp/new_domain_live_20261210/proxy_isolation.json').write_text(json.dumps(result,ensure_ascii=False,indent=2)+'\n',encoding='utf-8');print(json.dumps({'status':'PASS','cases':len(cases)}))
    finally:
        for name in reversed(made):
            state=json.loads(lab.docker('inspect',name).stdout)[0];assert state['Config']['Labels'][LABEL]=='true';lab.docker('rm','-f',name)
        if network:lab.docker('network','rm',NETWORK)


if __name__=='__main__':main()
