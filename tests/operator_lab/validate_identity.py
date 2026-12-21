# Path: tests/operator_lab/validate_identity.py
# 機能: 現行検証サイトのコードと架空設定だけを、ポート非公開のDockerへ隔離し、DB移行・画面・復元を検証する。
from pathlib import Path
import base64,hashlib,json,os,secrets,shutil,subprocess,sys,time
ROOT=Path(__file__).resolve().parents[2];WORK=ROOT/'tmp/operator_identity20261203';NET='jmrc-operator-identity-internal';DB='jmrc_portal_operator_lab'
NAMES=['jmrc-identity-db','jmrc-identity-app','jmrc-identity-web'];LABEL='jmrc.operator.identity=true'

def command(args,data=None,check=True):
    p=subprocess.run(args,input=data,capture_output=True,timeout=240)
    if check and p.returncode:raise RuntimeError(p.stderr.decode(errors='replace')[-1800:])
    return p
def docker(*args,data=None,check=True):return command(['wsl.exe','-d','Ubuntu','--','docker',*args],data,check)
def linux(path):return command(['wsl.exe','-d','Ubuntu','--','wslpath','-a',path.as_posix()]).stdout.decode().strip()
def sql(s):return docker('exec','-i',NAMES[0],'mariadb','-uroot','-poperator_root_only','--default-character-set=utf8mb4',data=s.encode()).stdout
def write(path,data):path.parent.mkdir(parents=True,exist_ok=True);path.write_bytes(data.encode() if isinstance(data,str) else data)
def php_config(data):return '<?php return json_decode(base64_decode('+repr(base64.b64encode(json.dumps(data).encode()).decode())+'),true);'

def main():
    sys.path.insert(0,str(ROOT/'scripts/operator_lab'))
    import update_duties as duties
    context=WORK/('isolation-'+str(time.time_ns()));site=context/'site';private=site/'private/operator-lab';public=site/'httpdocs'
    shutil.copytree(WORK/'live_source',site)
    mapping={name:site/dest for name,dest in duties.FILES.items()}
    mapping.update({'scripts/operator_lab/identity_practice.php':public/'identity-practice.php','scripts/operator_lab/lab.css':public/'lab.css'})
    source_hashes={n:hashlib.sha256((ROOT/n).read_bytes()).hexdigest() for n in [*mapping,'scripts/operator_lab/update_duties.py',*[f'design/phase2/{n}' for n in duties.SCHEMAS],'scripts/ClubIdentityDatabase.php','scripts/club_identity_database.php','tests/operator_lab/identity_browser.cjs','tests/operator_lab/workflow.cjs']}
    for name,path in mapping.items():write(path,(ROOT/name).read_bytes())
    # 共有サイトの旧4役を再現してから、実際に配置するDB移行関数を検証する。認証情報は全てこの試験用。
    legacy_seed=(ROOT/'scripts/operator_lab/seed.php').read_text(encoding='utf-8').replace(",(4,'APPROVER','練習承認者')",'').replace("(13,4,'global'","(13,3,'global'").replace("INSERT INTO portal_role_permissions(role_id,permission_code) VALUES(4,'club.registration.write'),(4,'club.registration.approve');",'')
    write(private/'seed.php',legacy_seed)
    for name in ['ClubIdentityDatabase.php','club_identity_database.php']:write(context/name,(ROOT/'scripts'/name).read_bytes())
    write(context/'021_club_identity.sql',(ROOT/'design/phase2/021_club_identity.sql').read_bytes())
    (private/'sessions').mkdir();(private/'tmp').mkdir(exist_ok=True)
    accounts={k:{'email':k+'@operator.example.invalid','password':'Fixture-'+k+'-Aa123456!'} for k in ['club','other','office','finance']}
    gate='Fixture-Gate-Aa123456!';access={'url':'https://portal-test.gymkinki.com/','gate_user':'jmrc-test','gate_password':gate,'accounts':accounts}
    write(private/'accounts.json',json.dumps(accounts))
    cfg={'club_intake_enabled':True,'data_key':base64.b64encode(b'O'*32).decode(),'db':{'dsn':'mysql:host=127.0.0.1;dbname='+DB+';charset=utf8mb4','user':'jmrc_operator_lab','password':'fixture_db_only'},'session':{'save_path':'/srv/site/private/operator-lab/sessions','name':'JMRC_OPERATOR_LAB','lifetime':28800,'secure':True,'legacy_session_until':'2000-01-01T00:00:00Z'}}
    cfg['club_renewal_open_at']={2027:'2000-01-01 00:00:00.000000'}  # 架空の更新・再加入回帰試験専用。
    write(private/'auth.config.php',php_config(cfg))
    legacy={'db':{'host':'127.0.0.1','port':3306,'name':DB,'charset':'utf8mb4','collation':'utf8mb4_general_ci','user':'jmrc_operator_lab','pass':'fixture_db_only'},'features':{'audit_log':True},'base_url':'/entry/','system_name':'架空の操作練習','storage_path':'/srv/site/private/operator-lab/storage','club_portal':{'allow_event_create':False},'password_policy':[]}
    write(public/'entry/common/config.php',php_config(legacy))
    # 現行検証サイトの値や設定をコピーせず、既知の初期DDLと架空seedだけで作る。
    ddl=(ROOT/'tests/phase2/legacy_schema.sql').read_text(encoding='utf-8');later=[]
    for p in sorted((ROOT/'design/phase2').glob('*.sql')):
        if p.name[:3] not in {f'{n:03}' for n in range(1,19)} or '.down.' in p.name:continue
        if p.name in ['013_club_fee_profiles_2027.sql','017_regular_organization_fees_2027.sql','018_supporting_organization_fees_2027.sql']:later.append(p)
        else:ddl+=p.read_text(encoding='utf-8-sig')
    later.append(ROOT/'design/phase2/031_club_organization_annual_2027.sql')
    later.append(ROOT/'design/phase2/032_registered_organization_fees_2027.sql')
    tls=max((ROOT/'tmp').glob('auth_lab_*/tls.crt'),key=lambda p:p.stat().st_mtime).parent
    write(context/'nginx.conf',r'''server {
 listen 443 ssl; server_name portal-test.gymkinki.com;
 ssl_certificate /etc/nginx/lab/tls.crt; ssl_certificate_key /etc/nginx/lab/tls.key;
 root /srv/site/httpdocs; index index.php;
 location / { try_files $uri $uri/ =404; }
 location ~ \.php$ { try_files $uri =404; include fastcgi_params;
 fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name; fastcgi_param HTTPS on;
 fastcgi_param PHP_VALUE "auto_prepend_file=/srv/site/private/operator-lab/guard.php"; fastcgi_pass db:9000; }
}''')
    made=[];network=False
    try:
        docker('network','create','--internal','--label',LABEL,NET);network=True
        docker('run','--detach','--name',NAMES[0],'--label',LABEL,'--network',NET,'--network-alias','db','--memory','512m','-e','MARIADB_ROOT_PASSWORD=operator_root_only','mariadb:10.5.29@sha256:a530aeeefd82f4fa5150f391b6c75462140904780338766f6b03acecb1cca3ce');made.append(NAMES[0])
        for _ in range(60):
            if docker('exec',NAMES[0],'mariadb','-uroot','-poperator_root_only','-e','SELECT 1',check=False).returncode==0:break
            time.sleep(.5)
        sql('CREATE DATABASE '+DB+' CHARACTER SET utf8mb4;USE '+DB+';'+ddl+"CREATE USER 'jmrc_operator_lab'@'%' IDENTIFIED BY 'fixture_db_only';GRANT ALL ON "+DB+".* TO 'jmrc_operator_lab'@'%';")
        docker('create','--name',NAMES[1],'--label',LABEL,'--network','container:'+NAMES[0],'--memory','256m','jmrc-auth-php:20261027');made.append(NAMES[1])
        docker('cp',linux(site)+'/.',NAMES[1]+':/srv/site');docker('start',NAMES[1]);docker('exec',NAMES[1],'chown','-R','www-data:www-data','/srv/site/private/operator-lab/sessions')
        hash_=docker('exec',NAMES[1],'php','-r','echo password_hash('+json.dumps(gate)+',PASSWORD_DEFAULT);').stdout.decode()
        marker={'kind':'jmrc-operator-lab','domain':'portal-test.gymkinki.com','database':DB,'gate_user':'jmrc-test','gate_hash':hash_}
        write(private/'operator-lab.json',json.dumps(marker));docker('cp',linux(private/'operator-lab.json'),NAMES[1]+':/srv/site/private/operator-lab/operator-lab.json')
        docker('exec',NAMES[1],'php','/srv/site/private/operator-lab/seed.php')
        for p in later:sql('USE '+DB+';'+p.read_text(encoding='utf-8-sig'))
        for n in ['billing_permissions.sql','club_permissions.sql','profile_permissions.sql']:sql('USE '+DB+';'+(ROOT/'design/phase2'/n).read_text(encoding='utf-8'))
        # 本番CLIと同じ-N -B相当の値を返す。テスト用SQL関数のヘッダーを付けない。
        def migration_query(s):return docker('exec','-i',NAMES[0],'mariadb','-uroot','-poperator_root_only','--default-character-set=utf8mb4','-N','-B','--database='+DB,data=s.encode()).stdout.decode().strip()
        db_before=duties.database_snapshot(migration_query)
        old_dump=docker('exec',NAMES[0],'mariadb-dump','-uroot','-poperator_root_only','--single-transaction','--skip-lock-tables',DB).stdout
        migration_sources={n:(ROOT/'design/phase2'/n).read_text(encoding='utf-8') for n in duties.SCHEMAS}
        duty_record=duties.apply_database(migration_query,migration_sources)
        assert duty_record['training_rows_preserved']
        try:duties.apply_database(migration_query,migration_sources);raise AssertionError('Repeated migration accepted')
        except RuntimeError as e:assert 'Already migrated' in str(e)
        # 復元を使い捨てDBだけで試し、同じ原本から再適用できることを確認する。
        sql('DROP DATABASE '+DB+';CREATE DATABASE '+DB+' CHARACTER SET utf8mb4;USE '+DB+';'+old_dump.decode())
        assert duties.database_snapshot(migration_query)==db_before
        duty_record=duties.apply_database(migration_query,migration_sources)
        # 実DBと同じ最小DMLへ戻す。架空ユーザーへの権限だけで、本番には接続しない。
        sql("REVOKE ALL PRIVILEGES ON "+DB+".* FROM 'jmrc_operator_lab'@'%';GRANT SELECT ON "+DB+".* TO 'jmrc_operator_lab'@'%';")
        for t in ['portal_applications','portal_club_intakes','portal_club_years','portal_club_charges','portal_invoices','portal_invoice_lines','portal_payments','portal_allocations']:sql('GRANT INSERT,UPDATE ON '+DB+'.'+t+" TO 'jmrc_operator_lab'@'%';")
        for t in ['portal_clubs','portal_club_intake_revisions','portal_club_intake_closures','portal_club_review_events','portal_club_joining_charges','portal_audit_events','portal_outbox','audit_logs']:sql('GRANT INSERT ON '+DB+'.'+t+" TO 'jmrc_operator_lab'@'%';")
        sql('USE '+DB+";INSERT INTO portal_clubs(fixed_code,name_full,name_short) VALUES('99989','既存の架空履歴Ⅰ','既存Ⅰ');")
        baseline=docker('exec',NAMES[0],'mariadb-dump','-uroot','-poperator_root_only','--single-transaction','--skip-lock-tables',DB).stdout
        old=sql('USE '+DB+';SELECT * FROM portal_clubs ORDER BY id;');migration=(ROOT/'design/phase2/021_club_identity.sql').read_text(encoding='utf-8')
        docker('exec',NAMES[1],'mkdir','/srv/migration')
        for name in ['ClubIdentityDatabase.php','club_identity_database.php','021_club_identity.sql']:docker('cp',linux(context/name),NAMES[1]+':/srv/migration/'+name)
        def migrate(action,data=None):return json.loads(docker('exec','-i','-e','JMRC_RELEASE_DATABASE='+DB,'-e','JMRC_RELEASE_DB_USER=root','-e','MYSQL_PWD=operator_root_only',NAMES[1],'php','/srv/migration/club_identity_database.php',action,data=None if data is None else json.dumps(data).encode()).stdout)
        snapshot=migrate('snapshot');record=migrate('apply',snapshot);migrate('rollback',record);assert migrate('snapshot')==snapshot
        record=migrate('apply',snapshot);new=sql('USE '+DB+';SELECT id,fixed_code,name_full,name_short,legacy_affiliated_id,status,created_at,updated_at,row_version FROM portal_clubs ORDER BY id;');assert old==new
        lint=docker('exec',NAMES[1],'sh','-c',"find /srv/site -name '*.php' -exec php -l {} \\;")
        docker('create','--name',NAMES[2],'--label',LABEL,'--network',NET,'--network-alias','portal-test.gymkinki.com','--memory','96m','jmrc-auth-nginx:20261027');made.append(NAMES[2])
        for source,target in [(site,'/srv/site'),(context/'nginx.conf','/etc/nginx/conf.d/default.conf'),(tls/'tls.crt','/etc/nginx/lab/tls.crt'),(tls/'tls.key','/etc/nginx/lab/tls.key')]:docker('cp',linux(source),NAMES[2]+':'+target)
        docker('start',NAMES[2]);reports={}
        docker('exec',NAMES[1],'touch','/srv/site/private/operator-lab/duties-updating')
        # Web経由でキャッシュ用の私有ファイルを選択できず、通常の練習は更新中に閉じる。
        result=docker('run','--rm','--init','-i','--network',NET,'--memory','512m','jmrc-license-browser:20261028','node','-e',"const {request}=require('playwright');const fs=require('fs');(async()=>{const a=JSON.parse(fs.readFileSync(0,'utf8'));const c=await request.newContext({ignoreHTTPSErrors:true,httpCredentials:{username:a.gate_user,password:a.gate_password}});if((await c.get(a.url)).status()!==503)throw Error('Maintenance not closed');if((await c.get(a.url+'private/operator-lab/identity-cache-1.php')).status()===200)throw Error('Probe public');await c.dispose();console.log('PASS');})()",data=json.dumps(access).encode())
        # 認証情報はログや引数に入れず標準入力だけで渡す。
        assert result.stdout.decode().strip()=='PASS'
        docker('exec',NAMES[1],'rm','/srv/site/private/operator-lab/duties-updating')
        for engine,number in [('chromium','99962'),('webkit','99961')]:
            print('Testing isolated operator identity: '+engine,flush=True)
            result=docker('run','--rm','--init','-i','--network',NET,'--memory','1024m','--shm-size','256m','-e','LAB_ENGINE='+engine,'-v',linux(ROOT/'tests/operator_lab/identity_browser.cjs')+':/lab/check.cjs:ro','-v',linux(ROOT/'tests/license/vendor/bootstrap-5.3.3.min.css')+':/lab/bootstrap.css:ro','-v',linux(WORK)+':/artifacts','jmrc-license-browser:20261028','node','/lab/check.cjs',data=json.dumps({**access,'number':number}).encode())
            reports[engine]=json.loads(result.stdout);assert reports[engine]['status']=='PASS'
        # 旧操作手順も、別番号99981で登録から入金・承認まで通す。既存の練習履歴は消さない。
        try:migrate('rollback',record);raise AssertionError('Subsequent distinct clubs must be preserved')
        except RuntimeError as error:assert 'must be preserved' in str(error)
        result=docker('run','--rm','--init','-i','--network',NET,'--memory','1024m','--shm-size','256m','-e','LAB_ENGINE=chromium','-e','LAB_ISOLATED=1','-v',linux(ROOT/'tests/operator_lab/workflow.cjs')+':/lab/workflow.cjs:ro','-v',linux(ROOT/'tests/license/vendor/bootstrap-5.3.3.min.css')+':/lab/bootstrap.css:ro','-v',linux(WORK)+':/artifacts','jmrc-license-browser:20261028','node','/lab/workflow.cjs',data=json.dumps(access).encode())
        reports['existing_workflow']=json.loads(result.stdout)
        assert sql('USE '+DB+';SELECT source_mode FROM portal_years WHERE year=2027;').decode().strip().splitlines()==['source_mode','shadow']
        # 初期化後にも新しい列と非一意索引が残ることを、所有する隔離DBだけで試す。
        reset_patch=old_dump.decode()+migration+'\n'+'\n'.join(migration_sources[n] for n in duties.SCHEMAS)+'\n'+duties.ROLES_SQL
        sql('DROP DATABASE '+DB+';CREATE DATABASE '+DB+' CHARACTER SET utf8mb4;USE '+DB+';'+reset_patch)
        check=sql('USE '+DB+";SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='portal_clubs' AND column_name='roster2026_code';SELECT non_unique FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='portal_clubs' AND index_name='ix_portal_clubs_jaf_number';");assert check.decode().strip().splitlines()==['COUNT(*)','1','non_unique','1']
        assert json.loads(docker('network','inspect',NET).stdout)[0]['Internal']
        assert all(not json.loads(docker('inspect',n).stdout)[0]['HostConfig']['PortBindings'] for n in made)
        assert source_hashes=={n:hashlib.sha256((ROOT/n).read_bytes()).hexdigest() for n in source_hashes},'Source changed during validation'
        assert set(duties.database_snapshot(migration_query)['tables'])>=set(duty_record['after']['tables'])
        assert duties.database_snapshot(migration_query)['grants']=='7\t1\tglobal\tactive\n13\t3\tglobal\trevoked\n13\t4\tglobal\tactive'
        report={'status':'PASS','fixture_only':True,'network_internal':True,'published_ports':[],'old_club_rows_preserved':True,'reset_schema_preserved':True,'duties_migration_roundtrip':True,'duties_training_rows_preserved':True,'php_lint_files':lint.stdout.decode().count('No syntax errors detected'),'reports':reports,'sources_sha256':{n:source_hashes[n] for n in mapping},'review_sources_sha256':source_hashes,'production_connections':0}
        write(WORK/'isolation.json',json.dumps(report,ensure_ascii=False,indent=2));print(json.dumps({'status':'PASS','cases':sum(len(v['cases']) for v in reports.values()),'php_lint_files':report['php_lint_files']}))
    finally:
        for n in reversed(made):
            assert json.loads(docker('inspect',n).stdout)[0]['Config']['Labels'].get('jmrc.operator.identity')=='true'
            docker('rm','-f',n)
        if network:docker('network','rm',NET)

if __name__=='__main__':main()
