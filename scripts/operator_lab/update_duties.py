# Path: scripts/operator_lab/update_duties.py
# 機能: 架空4アカウントの専用検証サイトだけに本番と同じ記録・承認分担を導入し、既存の練習履歴と復元原本を保持する。
from pathlib import Path
from datetime import datetime,timezone
import argparse,hashlib,importlib.util,json,os,shutil,subprocess,time

ROOT=Path('/var/www/vhosts/portal-test.gymkinki.com')
PRIVATE=ROOT/'private/operator-lab'
DB='jmrc_portal_operator_lab'
PHP='/opt/plesk/php/8.4/bin/php'
PRIVATE_SOURCES=['src/Billing/BillingService.php','src/Club/ClubDuties.php','src/Club/ClubEligibility.php','src/Club/ClubFeePolicy.php','src/Club/ClubIntakePolicy.php','src/Club/ClubIntakeService.php','src/Club/ClubOperations.php','src/Club/ClubRenewalPayment.php','src/Club/ClubReviewClosure.php','src/Club/ClubRoster.php','src/Club/ClubService.php']
FILES={n:'private/operator-lab/'+n for n in PRIVATE_SOURCES}
FILES.update({n:'httpdocs/'+n.removeprefix('public/') for n in ['public/manage/clubs.php','public/manage/club-register.php','public/manage/club-finance.php']})
FILES.update({'scripts/operator_lab/index.php':'httpdocs/index.php','scripts/operator_lab/finance_help.php':'private/operator-lab/finance_help.php','scripts/operator_lab/seed.php':'private/operator-lab/seed.php','scripts/operator_lab/guard.php':'private/operator-lab/guard.php'})
SCHEMAS=['019_club_review_events.sql','020_club_joining_charges.sql']
MIGRATIONS={f'design/phase2/{n}' for n in SCHEMAS}|{'scripts/operator_lab/update_duties.py','scripts/operator_lab/update_identity.py'}
# 既存の架空財務アカウントを承認専任へ移す。実在アカウント・旧エントリーのrole_idは変更しない。
ROLES_SQL="""START TRANSACTION;
INSERT INTO portal_roles(id,code,name) VALUES(4,'APPROVER','練習承認者');
INSERT INTO portal_role_permissions(role_id,permission_code) SELECT id,'club.registration.write' FROM portal_roles WHERE code='APPROVER';
INSERT INTO portal_role_permissions(role_id,permission_code) SELECT id,'club.registration.approve' FROM portal_roles WHERE code='APPROVER';
DELETE p FROM portal_role_permissions p JOIN portal_roles r ON r.id=p.role_id WHERE r.code='OFFICE' AND p.permission_code='club.registration.approve';
INSERT INTO portal_user_role_grants(user_id,role_id,scope_type,status,valid_from,valid_until,granted_by,approved_by)
SELECT 13,r.id,'global','active',g.valid_from,g.valid_until,7,7 FROM portal_roles r JOIN portal_user_role_grants g ON g.user_id=13 JOIN portal_roles old ON old.id=g.role_id AND old.code='FINANCE' WHERE r.code='APPROVER' AND g.status='active' AND g.revoked_at IS NULL;
UPDATE portal_user_role_grants g JOIN portal_roles r ON r.id=g.role_id SET g.status='revoked',g.revoked_at=UTC_TIMESTAMP(6),g.revoked_by=7 WHERE g.user_id=13 AND r.code='FINANCE' AND g.status='active';
COMMIT;
"""

def need(ok,message):
    if not ok:raise RuntimeError(message)

def sha(path):return hashlib.sha256(path.read_bytes()).hexdigest() if path.is_file() else None

def validate_target(root=ROOT,database=DB):
    """引数・symlinkによる本番への転用を拒否する。CLIのrootだけが配置できる。"""
    need(root==Path('/var/www/vhosts/portal-test.gymkinki.com') and database=='jmrc_portal_operator_lab','Dedicated lab only')
    need(not root.is_symlink() and root.resolve()==root,'Invalid lab path')

def database_snapshot(q):
    """値そのものを返さず、表定義・行チェックサム・架空役割だけを照合する。"""
    tables=q("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE' ORDER BY table_name").splitlines()
    need(all(n.replace('_','').isalnum() for n in tables),'Invalid table name')
    lines=q('CHECKSUM TABLE '+','.join('`'+n+'`' for n in tables)).splitlines()
    rows={line.split('\t')[0].split('.')[-1]:line for line in lines}
    need(set(rows)==set(tables),'Incomplete checksum result')
    definitions=q("SELECT table_name,column_name,column_type,is_nullable,COALESCE(column_default,'NULL'),extra,COALESCE(collation_name,'') FROM information_schema.columns WHERE table_schema=DATABASE() ORDER BY table_name,ordinal_position")
    views=q('SELECT table_name,view_definition FROM information_schema.views WHERE table_schema=DATABASE() ORDER BY table_name')
    indexes=q('SELECT table_name,index_name,non_unique,seq_in_index,column_name FROM information_schema.statistics WHERE table_schema=DATABASE() ORDER BY table_name,index_name,seq_in_index')
    return {'tables':tables,'rows':rows,'definitions_sha256':hashlib.sha256((definitions+'\n'+views+'\n'+indexes).encode()).hexdigest(),
            'roles':q('SELECT id,code FROM portal_roles ORDER BY id'),
            'grants':q('SELECT user_id,role_id,scope_type,status FROM portal_user_role_grants ORDER BY id')}

def apply_database(q,sources):
    """2表と確認用ビューだけを追加。架空役以外の行は変更せず、再適用も拒否する。"""
    before=database_snapshot(q)
    need(not {'portal_club_review_events','portal_club_joining_charges'}&set(before['tables']),'Already migrated; inspect instead of reapplying')
    need(before['roles']=='1\tOFFICE\n2\tCLUB_REP\n3\tFINANCE','Unexpected lab roles')
    need(before['grants']=='7\t1\tglobal\tactive\n13\t3\tglobal\tactive','Unexpected lab grants')
    need(q("SELECT COUNT(*) FROM users WHERE (id=2 AND email='club@operator.example.invalid') OR (id=3 AND email='other@operator.example.invalid') OR (id=7 AND email='office@operator.example.invalid') OR (id=13 AND email='finance@operator.example.invalid')")=='4' and q('SELECT COUNT(*) FROM users')=='4','Synthetic accounts only')
    for n in SCHEMAS:q(sources[n])
    q(ROLES_SQL)
    after=database_snapshot(q)
    ignored={'portal_roles','portal_role_permissions','portal_user_role_grants'}
    need(all(before['rows'][n]==after['rows'][n] for n in before['tables'] if n not in ignored),'Concurrent training records changed; preserve all work and inspect')
    need(after['roles']=='1\tOFFICE\n2\tCLUB_REP\n3\tFINANCE\n4\tAPPROVER','Unexpected resulting roles')
    need(after['grants']=='7\t1\tglobal\tactive\n13\t3\tglobal\trevoked\n13\t4\tglobal\tactive','Unexpected resulting grants')
    return {'before':before,'after':after,'training_rows_preserved':True}

def query():
    env=os.environ.copy();env['MYSQL_PWD']=Path('/etc/psa/.psa.shadow').read_text().strip()
    def q(sql):
        p=subprocess.run(['mariadb','-uadmin','--default-character-set=utf8mb4','-N','-B','--database='+DB],env=env,input=sql.encode(),capture_output=True,check=True)
        return p.stdout.decode().strip()
    return q,env

def identity_helper(stage):
    spec=importlib.util.spec_from_file_location('operator_identity',stage/'scripts/operator_lab/update_identity.py')
    m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m);return m

def save(path,data):
    path.write_text(json.dumps(data,ensure_ascii=False,indent=2));path.chmod(0o600)

def apply(stage):
    validate_target();need(os.geteuid()==0,'Root CLI only')
    need(stage.parent==Path('/home/alma') and stage.name.startswith('jmrc_operator_duties_') and stage.resolve()==stage and not stage.is_symlink(),'Invalid stage')
    payload=json.loads((stage/'payload.json').read_text())
    need(set(payload['sources'])==set(FILES) and set(payload['migration_sources'])==MIGRATIONS,'Fixed file list required')
    for name,h in {**payload['sources'],**payload['migration_sources']}.items():need(sha(stage/name)==h,'Stage hash mismatch')
    helper=identity_helper(stage);need(helper.snapshot_files()==payload['before_files'],'Lab source changed')
    marker=json.loads((PRIVATE/'operator-lab.json').read_text())
    need(marker.get('domain')=='portal-test.gymkinki.com' and marker.get('database')==DB and marker.get('kind')=='jmrc-operator-lab','Wrong marker')
    need(sha(PRIVATE/'baseline.sql')==marker['baseline_sha256'],'Reset baseline changed')
    q,env=query();before=database_snapshot(q);need(before==payload['database'],'Lab data changed before update')
    backup=ROOT/'private/operator-lab-backups'/('duties-'+datetime.now(timezone.utc).strftime('%Y%m%dT%H%M%S%fZ'));backup.mkdir(mode=0o700)
    targets=list(FILES.values())+['private/operator-lab/schema/'+n for n in SCHEMAS]+['private/operator-lab/baseline.sql','private/operator-lab/operator-lab.json','private/operator-lab/manifest.json']
    manifest={'phase':'backed_up','files':{},'sources':payload['sources'],'migration_sources':payload['migration_sources'],'before_database':before}
    for n in targets:
        p=ROOT/n;need(not p.is_symlink(),'Target symlink');st=(p if p.exists() else PRIVATE/'guard.php').stat();manifest['files'][n]={'old':sha(p),'mode':st.st_mode&0o777,'uid':st.st_uid,'gid':st.st_gid}
        if p.exists():
            dest=backup/'original'/n;dest.parent.mkdir(parents=True,exist_ok=True,mode=0o700);shutil.copyfile(p,dest);dest.chmod(0o600);need(sha(dest)==sha(p),'Backup mismatch')
    dump=subprocess.run(['mariadb-dump','-uadmin','--single-transaction','--skip-lock-tables',DB],env=env,capture_output=True,check=True).stdout
    (backup/'database-before.sql').write_bytes(dump);(backup/'database-before.sql').chmod(0o600)
    for n in MIGRATIONS:
        p=backup/n;p.parent.mkdir(parents=True,exist_ok=True,mode=0o700);shutil.copyfile(stage/n,p);p.chmod(0o600)
    manifest['dump_sha256']=sha(backup/'database-before.sql');save(backup/'manifest.json',manifest)
    def replace(n,data):
        p=ROOT/n;p.parent.mkdir(parents=True,exist_ok=True);st=manifest['files'][n];tmp=p.with_name('.duties-new-'+str(os.getpid())+p.suffix);need(not tmp.exists(),'Candidate exists');tmp.write_bytes(data);os.chown(tmp,st['uid'],st['gid']);tmp.chmod(st['mode'])
        if p.suffix=='.php':subprocess.run([PHP,'-l',str(tmp)],capture_output=True,check=True)
        os.replace(tmp,p);manifest['files'][n]['new']=sha(p);save(backup/'manifest.json',manifest)
    # 専用ホストのガードだけ先に更新し、最大30秒の既存PHP処理が終わるまで待つ。本番のFPMは触らない。
    maintenance=PRIVATE/'duties-updating';need(not maintenance.exists(),'Lab is being updated')
    replace(FILES['scripts/operator_lab/guard.php'],(stage/'scripts/operator_lab/guard.php').read_bytes())
    maintenance.write_text('operator-lab-duties');maintenance.chmod(0o644)
    try:
        helper.invalidate([PRIVATE/'guard.php']);time.sleep(31)
        need(database_snapshot(q)==before,'A training request completed; preserve it and retry from a new snapshot')
        manifest['phase']='database_migrating';save(backup/'manifest.json',manifest)
        record=apply_database(q,{n:(stage/'design/phase2'/n).read_text(encoding='utf-8') for n in SCHEMAS});save(backup/'database-migration.json',record)
        for host in ['localhost','127.0.0.1']:
            for table in ['portal_club_review_events','portal_club_joining_charges']:q("GRANT INSERT ON `"+DB+"`."+table+" TO 'jmrc_operator_lab'@'"+host+"'")
        reset=(PRIVATE/'baseline.sql').read_bytes()+b'\n'+b'\n'.join((stage/'design/phase2'/n).read_bytes() for n in SCHEMAS)+b'\n'+ROLES_SQL.encode()
        marker['baseline_sha256']=hashlib.sha256(reset).hexdigest();marker['duties_version']='20261206'
        bundle=json.loads((PRIVATE/'manifest.json').read_text());bundle['sources'].update(payload['sources']);bundle['duties_version']='20261206'
        content={dest:(stage/name).read_bytes() for name,dest in FILES.items()}
        content.update({'private/operator-lab/schema/'+n:(stage/'design/phase2'/n).read_bytes() for n in SCHEMAS})
        content.update({'private/operator-lab/baseline.sql':reset,'private/operator-lab/operator-lab.json':json.dumps(marker).encode(),'private/operator-lab/manifest.json':json.dumps(bundle,ensure_ascii=False,indent=2).encode()})
        for n,data in content.items():replace(n,data)
        helper.invalidate([ROOT/n for n in FILES.values()])
        need(database_snapshot(q)==record['after'],'Training data changed during placement; do not overwrite it')
        after=helper.snapshot_files();changed={n for n in set(after)|set(payload['before_files']) if after.get(n)!=payload['before_files'].get(n)}
        need(changed<=set(targets)|{'private/operator-lab/duties-updating'},'Unexpected file changes')
        manifest.update(phase='applied',after_database=record['after'],database_rows_preserved=True,reset_schema_preserved=True)
        save(backup/'manifest.json',manifest);return {'status':'PASS','backup':str(backup),'files':manifest['files'],'database_rows_preserved':True,'production_modified':False}
    except Exception:
        if manifest['phase']=='backed_up':
            s=manifest['files'][FILES['scripts/operator_lab/guard.php']];guard=PRIVATE/'guard.php'
            shutil.copyfile(backup/'original'/FILES['scripts/operator_lab/guard.php'],guard);os.chown(guard,s['uid'],s['gid']);guard.chmod(s['mode']);maintenance.unlink(missing_ok=True);helper.invalidate([guard])
            manifest['phase']='aborted_before_database';save(backup/'manifest.json',manifest);raise
        # 失敗時は受付を閉じたまま残す。新しい練習記録を巻き戻す自動復元はしない。
        manifest['phase']='inspect_required';save(backup/'manifest.json',manifest);raise
    finally:
        if manifest['phase']=='applied':maintenance.unlink(missing_ok=True)

def rollback(backup,check_only=False):
    """配置後の操作・変更があれば復元を止める。復元は固定した架空DBと同じファイルだけ。"""
    validate_target();need(os.geteuid()==0 and backup.parent==ROOT/'private/operator-lab-backups' and backup.name.startswith('duties-') and backup.resolve()==backup and not backup.is_symlink(),'Invalid restore target')
    m=json.loads((backup/'manifest.json').read_text());need(m['phase']=='applied','Inspect incomplete placement separately')
    need(set(m['migration_sources'])==MIGRATIONS,'Restore helper list mismatch')
    expected=set(FILES.values())|{'private/operator-lab/schema/'+n for n in SCHEMAS}|{'private/operator-lab/baseline.sql','private/operator-lab/operator-lab.json','private/operator-lab/manifest.json'}
    need(set(m['files'])==expected,'Restore file list mismatch')
    for n,s in m['files'].items():
        need(not (ROOT/n).is_symlink() and sha(ROOT/n)==s['new'],'Later source changes must be preserved')
        if s['old'] is not None:need(sha(backup/'original'/n)==s['old'],'Original changed')
    for n,h in m['migration_sources'].items():need(sha(backup/n)==h,'Restore helper changed')
    need(sha(backup/'database-before.sql')==m['dump_sha256'],'Original DB dump changed')
    q,env=query();need(database_snapshot(q)==m['after_database'],'Later training operations must be preserved')
    if check_only:return {'status':'PASS','restore_ready':True,'production_modified':False}
    maintenance=PRIVATE/'duties-updating';need(not maintenance.exists(),'Lab update in progress');maintenance.write_text('operator-lab-restore')
    helper=identity_helper(backup);helper.invalidate([PRIVATE/'guard.php']);time.sleep(31)
    need(database_snapshot(q)==m['after_database'],'Training changed; inspect without resetting it')
    # 名前を引数から作らず、固定DBだけを復元する。上の一致検査で後続の練習履歴を保護する。
    subprocess.run(['mariadb','-uadmin'],env=env,input=(f'DROP DATABASE `{DB}`;CREATE DATABASE `{DB}` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;USE `{DB}`;\n').encode()+(backup/'database-before.sql').read_bytes(),capture_output=True,check=True)
    for host in ['localhost','127.0.0.1']:
        for table in ['portal_club_review_events','portal_club_joining_charges']:q("REVOKE INSERT ON `"+DB+"`."+table+" FROM 'jmrc_operator_lab'@'"+host+"'")
    restored=list(reversed(list(m['files'].items())))
    restored.sort(key=lambda x:x[0]==FILES['scripts/operator_lab/guard.php'])
    for n,s in restored:
        p=ROOT/n
        if s['old'] is None:p.unlink(missing_ok=True)
        else:shutil.copyfile(backup/'original'/n,p);os.chown(p,s['uid'],s['gid']);p.chmod(s['mode'])
    helper.invalidate([ROOT/n for n in FILES.values()]);need(database_snapshot(q)==m['before_database'],'Restored DB differs')
    maintenance.unlink(missing_ok=True);m['phase']='rolled_back';save(backup/'manifest.json',m)
    return {'status':'PASS','restored':True,'production_modified':False}

if __name__=='__main__':
    parser=argparse.ArgumentParser();group=parser.add_mutually_exclusive_group(required=True)
    group.add_argument('--apply',type=Path);group.add_argument('--rollback',type=Path);group.add_argument('--check-rollback',type=Path);a=parser.parse_args()
    print(json.dumps(apply(a.apply) if a.apply else rollback(a.rollback or a.check_rollback,bool(a.check_rollback)),ensure_ascii=False))
