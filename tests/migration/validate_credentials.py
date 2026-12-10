# Path: tests/migration/validate_credentials.py
# 機能: 内部ネットワークと架空DBだけで専用DB認証の段階更新を検証する。本番データ・資格情報・公開ポートを使わない。
from pathlib import Path
import subprocess,json,time
ROOT=Path(__file__).resolve().parents[2];PREFIX='jmrc-credential-fixture-20261210'
def docker(*args):
 p=subprocess.run(['docker',*args],capture_output=True)
 if p.returncode:raise RuntimeError('Fixture command failed: '+p.stdout.decode(errors='replace')+p.stderr.decode(errors='replace'))
 return p
for name in [PREFIX+'-db',PREFIX+'-php']:assert subprocess.run(['docker','inspect',name],capture_output=True).returncode!=0
docker('network','create','--internal','--label','jmrc.credential=true',PREFIX);made=[]
try:
 docker('run','-d','--name',PREFIX+'-db','--label','jmrc.credential=true','--network',PREFIX,'--network-alias','db','-e','MARIADB_ROOT_PASSWORD=fixture_root_only','mariadb:10.5.29');made.append(PREFIX+'-db')
 for _ in range(60):
  if subprocess.run(['docker','exec',PREFIX+'-db','mariadb-admin','-h127.0.0.1','-uroot','-pfixture_root_only','ping'],capture_output=True).returncode==0:break
  time.sleep(.5)
 else:raise RuntimeError('Fixture DB unavailable')
 docker('run','-d','--name',PREFIX+'-php','--label','jmrc.credential=true','--network',PREFIX,'-v',ROOT.as_posix()+':/code:ro','jmrc-auth-php:20261027');made.append(PREFIX+'-php')
 result=json.loads(docker('exec',PREFIX+'-php','php','/code/tests/migration/credential_rotation.php').stdout)
 assert result['status']=='PASS';result['network_internal']=True;result['published_ports']=[]
 (ROOT/'tmp/domain_followup_20261210/credential_isolation.json').write_text(json.dumps(result,indent=2)+'\n',encoding='utf-8');print(json.dumps(result))
finally:
 for name in reversed(made):
  state=json.loads(docker('inspect',name).stdout)[0];assert state['Config']['Labels'].get('jmrc.credential')=='true';docker('rm','-f',name)
 docker('network','rm',PREFIX)
