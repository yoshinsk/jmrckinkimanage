# Path: tests/migration/validate_redirect.py
# 機能: 最終転送案を内部TLS環境で確認する。旧端末の印・通知用経路・新上流・復元を保持。本番へは適用しない。
import ast,json,runpy,time
from pathlib import Path
ROOT=Path(__file__).resolve().parents[2];fixture=runpy.run_path(str(ROOT/'tests/migration/validate_gateway.py'));lab=fixture['lab']
NET='jmrc-redirect-fixture-20261210';NAMES=[NET+'-php',NET+'-web'];work=ROOT/('tmp/domain_followup_20261210/redirect_fixture_'+str(time.time_ns()));work.mkdir()
config=next(n.value.value for n in ast.walk(ast.parse((ROOT/'tests/migration/validate_gateway.py').read_text(encoding='utf-8'))) if isinstance(n,ast.Assign) and any(isinstance(t,ast.Name) and t.id=='config' for t in n.targets) and isinstance(n.value,ast.Constant))
old_block='location / { proxy_pass https://127.0.0.1:7081; proxy_set_header Host gymkinki.com; }'
assert config.count(old_block)==1;config=config.replace(old_block,old_block+'\n include /srv/gateway/old.conf;')
client=fixture['CLIENT'].split('$phase=$argv[1]')[0]+r'''
$old='gymkinki.com';$new='jmrc-kinki.com';$phase=$argv[1];
if($phase==='active'){
 foreach(['/entry/login.php?app=manage','/manage/card-check.php','/practice/','/entry/forum_new/'] as $path){$r=request($old,$path);need('パスとクエリ保持 '.$path,$r['status']===302&&$r['headers']['location']==='https://jmrc-kinki.com'.$path);}
 $r=request($old,'/manage/club-register.php','POST','unsubmitted=1');need('旧フォームを自動再送しない',$r['status']===409&&!isset($r['headers']['location']));
 foreach(['/announce.php','/firebase-messaging-sw.js'] as $path){need('引継ぎと通知用ファイルを維持 '.$path,request($old,$path)['status']===200);}
 $r=request($old,'/unknown-provider-notify','POST','fixture=1');need('対象外の未知経路を転送しない',$r['status']===200&&$r['data']['method']==='POST');
 need('新ドメインは旧nginx転送を経由しない',request($new,'/entry/')['status']===200);
}else{need('転送解除後の旧エントリーを復元',request($old,'/entry/')['status']===200);$r=request($new,'/entry/');need('復元後も新ドメイン稼働 status='.$r['status'],$r['status']===200);}
echo json_encode(['status'=>'PASS','cases'=>$cases],JSON_THROW_ON_ERROR);
'''
for name,text in [('nginx.conf',config),('probe.php',fixture['PROBE']),('client.php',client)]: (work/name).write_text(text,encoding='utf-8')
(work/'fixture.bin').write_bytes(b'fictional')
linux=lab.linux_path(work);lab.command(['wsl.exe','-d','Ubuntu','--','openssl','req','-x509','-newkey','rsa:2048','-nodes','-keyout',linux+'/tls.key','-out',linux+'/tls.crt','-days','1','-subj','/CN=gymkinki.com','-addext','subjectAltName=DNS:gymkinki.com,DNS:jmrc-kinki.com,DNS:www.jmrc-kinki.com'])
for source,target in [('jmrc-kinki-vhost-nginx.conf','active.conf'),('gymkinki-redirect-nginx.conf','old.conf')]:
 (work/target).write_text((ROOT/'design/phase2'/source).read_text(encoding='utf-8').replace('/etc/pki/tls/certs/ca-bundle.crt','/srv/gateway/tls.crt'),encoding='utf-8')
made=[];cases=[];lab.docker('network','create','--internal','--label','jmrc.redirect=true',NET)
try:
 mount=['-v',linux+':/srv/gateway:ro']
 lab.docker('run','-d','--name',NAMES[0],'--label','jmrc.redirect=true','--network',NET,'--network-alias','app',*mount,'jmrc-auth-php:20261027');made.append(NAMES[0])
 lab.docker('run','-d','--name',NAMES[1],'--label','jmrc.redirect=true','--network',NET,'--network-alias','gymkinki.com','--network-alias','jmrc-kinki.com',*mount,'nginx:1.28-alpine','nginx','-c','/srv/gateway/nginx.conf','-g','daemon off;');made.append(NAMES[1])
 time.sleep(.5);lab.docker('exec',NAMES[1],'nginx','-t','-c','/srv/gateway/nginx.conf')
 cases+=json.loads(lab.docker('exec',NAMES[0],'php','/srv/gateway/client.php','active').stdout)['cases']
 (work/'old.conf').write_text('',encoding='utf-8');lab.docker('exec',NAMES[1],'nginx','-s','reload','-c','/srv/gateway/nginx.conf');time.sleep(.5)
 cases+=json.loads(lab.docker('exec',NAMES[0],'php','/srv/gateway/client.php','rollback').stdout)['cases']
 result={'status':'PASS','cases':cases,'fixture_only':True,'production_connections':0,'applied_to_production':False}
 (ROOT/'tmp/domain_followup_20261210/redirect_isolation.json').write_text(json.dumps(result,ensure_ascii=False,indent=2)+'\n',encoding='utf-8');print(json.dumps({'status':'PASS','cases':len(cases)}))
except Exception:
 if NAMES[1] in made:
  log=lab.docker('logs',NAMES[1]).stderr.decode(errors='replace');(ROOT/'tmp/domain_followup_20261210/redirect_fixture_errors.txt').write_text(log,encoding='utf-8');print(log[-2500:])
 raise
finally:
 for name in reversed(made):
  assert json.loads(lab.docker('inspect',name).stdout)[0]['Config']['Labels']['jmrc.redirect']=='true';lab.docker('rm','-f',name)
 lab.docker('network','rm',NET)
