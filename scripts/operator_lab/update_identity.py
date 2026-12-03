# Path: scripts/operator_lab/update_identity.py
# 機能: 専用検証サイトの固定5ファイルと021だけを更新し、練習履歴・認証・最小権限と本番の分離を保持する。
from pathlib import Path
from datetime import datetime,timezone
import argparse,base64,hashlib,json,os,pwd,shutil,socket,struct,subprocess

ROOT=Path('/var/www/vhosts/portal-test.gymkinki.com');PRIVATE=ROOT/'private/operator-lab';DB='jmrc_portal_operator_lab';PHP='/opt/plesk/php/8.4/bin/php'
FILES={'src/Club/ClubIntakeService.php':'private/operator-lab/src/Club/ClubIntakeService.php','scripts/operator_lab/guard.php':'private/operator-lab/guard.php','scripts/operator_lab/index.php':'httpdocs/index.php','scripts/operator_lab/identity_practice.php':'httpdocs/identity-practice.php','scripts/operator_lab/lab.css':'httpdocs/lab.css'}
MIGRATION_FILES={'scripts/ClubIdentityDatabase.php','scripts/club_identity_database.php','design/phase2/021_club_identity.sql','scripts/021_club_identity.sql','scripts/operator_lab/update_identity.py'}
def need(ok,message):
    if not ok:raise RuntimeError(message)
def sha(p):return hashlib.sha256(p.read_bytes()).hexdigest() if p.is_file() else None
def validate_target(root=ROOT,database=DB):
    need(root==Path('/var/www/vhosts/portal-test.gymkinki.com') and database=='jmrc_portal_operator_lab','Dedicated lab only')
    need(not root.is_symlink() and root.resolve()==root,'Invalid lab path')
def snapshot_files():
    return {str(p.relative_to(ROOT)):sha(p) for base in [ROOT/'httpdocs',PRIVATE] for p in base.rglob('*') if p.is_file() and not p.is_symlink() and not any(x in p.parts for x in ['sessions','tmp','storage','__pycache__'])}

def invalidate(paths):
    """検証ホストのFPMだけで、配置したPHPのキャッシュを失効させる。全体サービスは再起動しない。"""
    access=json.loads((PRIVATE/'access.json').read_text());probe=PRIVATE/('identity-cache-'+str(os.getpid())+'.php');need(not probe.exists(),'Probe exists')
    text="<?php $ok=true;foreach(json_decode('"+json.dumps([str(p) for p in paths if p.suffix=='.php'])+"') as $p)$ok=(!function_exists('opcache_invalidate')||!opcache_is_script_cached($p)||opcache_invalidate($p,true))&&$ok;if($ok)echo 'OPERATOR_IDENTITY_CACHE_OK';"
    # 配置済みソースの所有者がrootでも、0600のプローブは専用FPMユーザーが読める所有者にする。
    account=pwd.getpwnam('jmrc_operator_lab')
    def packet(kind,body):
        pad=(-len(body))%8;return struct.pack('!BBHHBB',1,kind,1,len(body),pad,0)+body+b'\0'*pad
    def size(n):return bytes([n]) if n<128 else struct.pack('!I',n|0x80000000)
    try:
        probe.write_text(text);os.chown(probe,account.pw_uid,account.pw_gid);os.chmod(probe,0o600)
        auth=base64.b64encode((access['gate_user']+':'+access['gate_password']).encode()).decode()
        params={'SCRIPT_FILENAME':str(probe),'SCRIPT_NAME':'/index.php','REQUEST_URI':'/','REQUEST_METHOD':'GET','SERVER_PROTOCOL':'HTTP/1.1','SERVER_NAME':'portal-test.gymkinki.com','HTTP_HOST':'portal-test.gymkinki.com','HTTP_AUTHORIZATION':'Basic '+auth,'REMOTE_ADDR':'127.0.0.1','HTTPS':'on'}
        body=b''.join(size(len(k.encode()))+size(len(v.encode()))+k.encode()+v.encode() for k,v in params.items())
        with socket.socket(socket.AF_UNIX,socket.SOCK_STREAM) as c:
            c.settimeout(20);c.connect('/var/www/vhosts/system/portal-test.gymkinki.com/php-fpm.sock');c.sendall(packet(1,struct.pack('!HB5x',1,0))+packet(4,body)+packet(4,b'')+packet(5,b''));result=b''
            while part:=c.recv(65536):result+=part
        need(b'OPERATOR_IDENTITY_CACHE_OK' in result,'Cache invalidation failed')
    finally:probe.unlink(missing_ok=True)

def apply(stage):
    validate_target();need(os.geteuid()==0 and PRIVATE.resolve()==PRIVATE,'Root and dedicated private path required')
    need(stage.parent==Path('/home/alma') and stage.name.startswith('jmrc_operator_identity_') and stage.resolve()==stage and not stage.is_symlink(),'Invalid stage')
    expected=json.loads((stage/'payload.json').read_text());need(set(expected['sources'])==set(FILES),'Source allowlist mismatch')
    need(set(expected['migration_sources'])==MIGRATION_FILES,'Migration allowlist mismatch')
    marker=json.loads((PRIVATE/'operator-lab.json').read_text());need(marker.get('kind')=='jmrc-operator-lab' and marker.get('database')==DB and marker.get('domain')=='portal-test.gymkinki.com','Wrong marker')
    need(snapshot_files()==expected['before_files'],'Lab changed; preserve concurrent work')
    for name,h in expected['sources'].items():need(sha(stage/name)==h,'Source hash mismatch')
    for name,h in expected['migration_sources'].items():need(sha(stage/name)==h,'Migration hash mismatch')
    need(sha(PRIVATE/'baseline.sql')==marker['baseline_sha256'],'Baseline changed')
    env=os.environ.copy();env['MYSQL_PWD']=Path('/etc/psa/.psa.shadow').read_text().strip();env['JMRC_RELEASE_DATABASE']=DB;env['JMRC_RELEASE_DB_USER']='admin'
    def cli(action,data=None):
        p=subprocess.run([PHP,str(stage/'scripts/club_identity_database.php'),action],input=None if data is None else json.dumps(data).encode(),env=env,capture_output=True)
        need(p.returncode==0,'Migration '+action+' failed: '+p.stderr.decode()[-500:]);return json.loads(p.stdout)
    before=cli('snapshot');need(not before['has_roster'],'Already migrated; do not overwrite')
    baseline=(PRIVATE/'baseline.sql').read_bytes();need(b'ix_portal_clubs_jaf_number' not in baseline,'Reset schema differs')
    parent=ROOT/'private/operator-lab-backups';parent.mkdir(mode=0o700,exist_ok=True);backup=parent/('identity-'+datetime.now(timezone.utc).strftime('%Y%m%dT%H%M%SZ'));backup.mkdir(mode=0o700)
    targets=list(FILES.values())+['private/operator-lab/baseline.sql','private/operator-lab/operator-lab.json','private/operator-lab/manifest.json','private/operator-lab/schema/021_club_identity.sql'];manifest={'backup':str(backup),'files':{},'migration_sources':expected['migration_sources']}
    for name in targets:
        p=ROOT/name;need(not p.is_symlink(),'Target symlink');st=(p if p.exists() else PRIVATE/'guard.php').stat();manifest['files'][name]={'old':sha(p),'uid':st.st_uid,'gid':st.st_gid,'mode':st.st_mode&0o777}
        if p.exists():
            q=backup/'original'/name;q.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(p,q);os.chmod(q,0o600);need(sha(q)==sha(p),'Backup mismatch')
    for n in expected['migration_sources']:
        q=backup/n;q.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(stage/n,q);os.chmod(q,0o600)
    dump=subprocess.run(['mariadb-dump','-uadmin','--single-transaction','--skip-lock-tables',DB],env=env,capture_output=True,check=True).stdout
    (backup/'database-before.sql').write_bytes(dump);os.chmod(backup/'database-before.sql',0o600)
    def save(name,data):
        (backup/name).write_text(json.dumps(data,indent=2));os.chmod(backup/name,0o600)
    save('before.json',before);save('manifest.json',manifest)
    record=cli('apply',before);save('migration.json',record)
    # reset.pyを実行せず、既知の初期データへ021を追記する。現在の練習履歴は全て維持する。
    reset=baseline+b'\n'+(stage/'design/phase2/021_club_identity.sql').read_bytes();marker['baseline_sha256']=hashlib.sha256(reset).hexdigest()
    bundle=json.loads((PRIVATE/'manifest.json').read_text());bundle['sources'].update(expected['sources']);bundle['identity_schema']='021';bundle['sources'].update(expected['migration_sources'])
    content={dest:(stage/name).read_bytes() for name,dest in FILES.items()}
    content.update({'private/operator-lab/baseline.sql':reset,'private/operator-lab/operator-lab.json':json.dumps(marker).encode(),'private/operator-lab/manifest.json':json.dumps(bundle,ensure_ascii=False,indent=2).encode(),'private/operator-lab/schema/021_club_identity.sql':(stage/'design/phase2/021_club_identity.sql').read_bytes()})
    for name,data in content.items():
        target=ROOT/name;tmp=target.with_name('.identity-new-'+str(os.getpid())+target.suffix);need(not tmp.exists(),'Candidate exists');st=manifest['files'][name]
        tmp.write_bytes(data);os.chown(tmp,st['uid'],st['gid']);os.chmod(tmp,st['mode'])
        if target.suffix=='.php':subprocess.run([PHP,'-l',str(tmp)],capture_output=True,check=True)
        os.replace(tmp,target);manifest['files'][name]['new']=sha(target);save('manifest.json',manifest)
    invalidate([ROOT/n for n in FILES.values()])
    need(cli('snapshot')==record['after'],'Training data changed during apply; never restore old data automatically')
    now=snapshot_files();allowed=set(targets);need({n for n in set(now)|set(expected['before_files']) if now.get(n)!=expected['before_files'].get(n)}==allowed,'Unexpected file change')
    manifest['status']='PASS';manifest['database_rows_preserved']=True;manifest['reset_schema_preserved']=True;save('manifest.json',manifest)
    return manifest

def rollback(backup,check_only=False):
    """新たな練習記録がない場合だけ復元する。重複クラブや後続操作があれば読取段階で止める。"""
    validate_target();need(os.geteuid()==0 and backup.parent==ROOT/'private/operator-lab-backups' and backup.name.startswith('identity-') and backup.resolve()==backup and not backup.is_symlink(),'Invalid backup')
    manifest=json.loads((backup/'manifest.json').read_text());record=json.loads((backup/'migration.json').read_text())
    need(set(manifest['migration_sources'])==MIGRATION_FILES,'Restore helper allowlist mismatch')
    allowed=set(FILES.values())|{'private/operator-lab/baseline.sql','private/operator-lab/operator-lab.json','private/operator-lab/manifest.json','private/operator-lab/schema/021_club_identity.sql'}
    need(set(manifest['files'])==allowed,'Restore allowlist mismatch')
    for n,s in manifest['files'].items():
        need(not (ROOT/n).is_symlink() and sha(ROOT/n)==s.get('new'),'Later file changes must be preserved')
        if s['old'] is not None:need(sha(backup/'original'/n)==s['old'],'Original changed')
    for n,h in manifest['migration_sources'].items():need(sha(backup/n)==h,'Migration helper changed')
    env=os.environ.copy();env['MYSQL_PWD']=Path('/etc/psa/.psa.shadow').read_text().strip();env['JMRC_RELEASE_DATABASE']=DB;env['JMRC_RELEASE_DB_USER']='admin'
    def cli(action,data=None):
        p=subprocess.run([PHP,str(backup/'scripts/club_identity_database.php'),action],input=None if data is None else json.dumps(data).encode(),env=env,capture_output=True)
        need(p.returncode==0,'Restore validation failed');return json.loads(p.stdout)
    now=cli('snapshot');need(now==record['after'] and now['duplicate_numbers']==0 and now['roster_rows']==0,'Later training records must be preserved')
    if check_only:return {'status':'PASS','rollback_ready':True,'database_writes':0,'file_writes':0}
    cli('rollback',record)
    for n,s in reversed(list(manifest['files'].items())):
        target=ROOT/n
        if s['old'] is None:target.unlink()
        else:
            tmp=target.with_name('.identity-restore-'+str(os.getpid())+target.suffix);need(not tmp.exists(),'Restore candidate exists');tmp.write_bytes((backup/'original'/n).read_bytes());os.chmod(tmp,s['mode']);os.chown(tmp,s['uid'],s['gid']);os.replace(tmp,target)
    invalidate([ROOT/n for n in FILES.values() if (ROOT/n).exists()])
    return {'status':'PASS','restored_files':len(allowed),'database_rows_deleted':0}

def resume(backup):
    """配置済みの固定ファイルとDB定義を検査し、キャッシュの確認だけを再開する。DDLは再実行しない。"""
    validate_target();need(os.geteuid()==0 and backup.parent==ROOT/'private/operator-lab-backups' and backup.name.startswith('identity-') and backup.resolve()==backup and not backup.is_symlink(),'Invalid resume backup')
    manifest=json.loads((backup/'manifest.json').read_text());record=json.loads((backup/'migration.json').read_text())
    allowed=set(FILES.values())|{'private/operator-lab/baseline.sql','private/operator-lab/operator-lab.json','private/operator-lab/manifest.json','private/operator-lab/schema/021_club_identity.sql'}
    need(set(manifest['files'])==allowed and set(manifest['migration_sources'])==MIGRATION_FILES,'Resume allowlist mismatch')
    for n,s in manifest['files'].items():need(not (ROOT/n).is_symlink() and sha(ROOT/n)==s.get('new'),'Changed deployed file')
    for n,h in manifest['migration_sources'].items():need(sha(backup/n)==h,'Changed migration helper')
    env=os.environ.copy();env['MYSQL_PWD']=Path('/etc/psa/.psa.shadow').read_text().strip();env['JMRC_RELEASE_DATABASE']=DB;env['JMRC_RELEASE_DB_USER']='admin'
    p=subprocess.run([PHP,str(backup/'scripts/club_identity_database.php'),'snapshot'],env=env,capture_output=True,check=True);now=json.loads(p.stdout)
    for key in ['schema','indexes','columns','protected_schemas','triggers_sha256','permissions_sha256']:need(now[key]==record['after'][key],'Database definition changed')
    invalidate([ROOT/n for n in FILES.values()])
    helper=backup/'update_identity_verified.py';need(not helper.exists(),'Verified helper already recorded');shutil.copyfile(__file__,helper);os.chmod(helper,0o600)
    manifest.update({'status':'PASS','database_rows_preserved':True,'reset_schema_preserved':True,'cache_verified':True,'cache_helper':str(helper),'cache_helper_sha256':sha(helper)})
    (backup/'manifest.json').write_text(json.dumps(manifest,indent=2));os.chmod(backup/'manifest.json',0o600)
    return manifest

if __name__=='__main__':
    parser=argparse.ArgumentParser();parser.add_argument('path',type=Path);parser.add_argument('--rollback',action='store_true');parser.add_argument('--check-rollback',action='store_true');parser.add_argument('--resume',action='store_true');args=parser.parse_args()
    print(json.dumps(resume(args.path) if args.resume else rollback(args.path,args.check_rollback) if args.rollback or args.check_rollback else apply(args.path),ensure_ascii=False))
