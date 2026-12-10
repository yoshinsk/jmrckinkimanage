# Path: tests/migration/domain_checks.py
# 機能: 内部Dockerの固定対象だけで新旧ホスト・経路復元と架空DBバックアップ復元を検証。本番Plesk統合の成功とは区別する。
import json


def validate(docker, names, db_sql):
    web, app, database = names
    assert names == ['jmrc-auth-web-20261027', 'jmrc-auth-app-20261027', 'jmrc-auth-db-20261027']
    network=json.loads(docker('network','inspect','jmrc-auth-internal-20261027').stdout)[0]
    assert network['Internal'] is True
    for name in names:
        state=json.loads(docker('inspect',name).stdout)[0]
        assert state['Config']['Labels'].get('jmrc.auth.lab')=='true' and not state['HostConfig']['PortBindings']
    original=docker('exec',web,'cat','/etc/nginx/conf.d/default.conf').stdout
    shared=original.replace(b'server_name web;',b'server_name jmrc-kinki.com;')
    redirect=b'''server {
    listen 443 ssl;
    server_name gymkinki.com;
    ssl_certificate /etc/nginx/lab/tls.crt;
    ssl_certificate_key /etc/nginx/lab/tls.key;
    root /srv/web;
    if ($request_method !~ ^(GET|HEAD)$) { return 409; }
    location = /firebase-messaging-sw.js { try_files $uri =404; }
    location / { return 302 https://jmrc-kinki.com$request_uri; }
}
'''
    protected='users,entrants,clubs,jmrc_entries,jmrc_entry_fees,jmrc_events,jmrc_annual_memberships'
    before=db_sql('CHECKSUM TABLE '+protected).stdout
    cases=[]
    browser_cases=[]
    def browsers(phase):
        return json.loads(docker('run','--rm','--init','--label','jmrc.auth.lab=true','--network','jmrc-auth-internal-20261027','--memory','768m','--shm-size','256m','jmrc-license-browser:20261028','node','domain_migration_browser.cjs',phase,timeout=90).stdout)['cases']
    try:
        # 同一FPMの非公開ファイルを各ホストから参照し、内容だけでなく同じ実体であることも確認する。
        storage_probe='''<?php
// 隔離コンテナ専用。実データや実設定は参照しない。
$p='/srv/private/migration-storage-fixture.txt';$s=stat($p);
header('Content-Type: application/json');echo json_encode(['sha256'=>hash_file('sha256',$p),'device'=>$s['dev'],'inode'=>$s['ino']]);
'''.encode('utf-8')
        docker('exec','-i',app,'tee','/srv/private/migration-storage-fixture.txt',data=b'fixture-storage-preserved')
        for container in [web,app]:
            docker('exec','-i',container,'tee','/srv/web/migration-storage.txt',data=b'fixture-storage-preserved')
            docker('exec','-i',container,'tee','/srv/web/firebase-messaging-sw.js',data=b'/* fixture worker */')
            docker('exec','-i',container,'tee','/srv/web/migration-storage.php',data=storage_probe)
        docker('exec','-i',web,'tee','/etc/nginx/conf.d/migration.conf',data=shared)
        docker('exec',web,'nginx','-t');docker('exec',web,'nginx','-s','reload')
        cases.extend(json.loads(docker('exec',app,'php','/srv/tests/domain_http.php','new').stdout)['cases'])
        browser_cases.extend(browsers('new'))
        docker('exec','-i',web,'tee','/etc/nginx/conf.d/migration.conf',data=shared+redirect)
        docker('exec',web,'nginx','-t');docker('exec',web,'nginx','-s','reload')
        cases.extend(json.loads(docker('exec',app,'php','/srv/tests/domain_http.php','redirect').stdout)['cases'])
        browser_cases.extend(browsers('redirect'))
    finally:
        docker('exec',web,'rm','-f','/etc/nginx/conf.d/migration.conf')
        docker('exec',web,'nginx','-t');docker('exec',web,'nginx','-s','reload')
    cases.extend(json.loads(docker('exec',app,'php','/srv/tests/domain_http.php','rollback').stdout)['cases'])
    assert before==db_sql('CHECKSUM TABLE '+protected).stdout
    # 全表を架空の別DBへ復元する。実データを持ち込まず、元のDBへの復元も行わない。
    dump=docker('exec',database,'mariadb-dump','-uroot','-plab_root_only','--single-transaction','--skip-comments','--skip-dump-date','--hex-blob','jmrckinki_auth_lab').stdout
    db_sql('CREATE DATABASE jmrc_domain_restore_lab CHARACTER SET utf8mb4')
    try:
        restored=dump.replace(b'`jmrckinki_auth_lab`',b'`jmrc_domain_restore_lab`')
        docker('exec','-i',database,'mariadb','-uroot','-plab_root_only','--default-character-set=utf8mb4','jmrc_domain_restore_lab',data=restored)
        tables=db_sql("SELECT table_name FROM information_schema.tables WHERE table_schema='jmrckinki_auth_lab' AND table_type='BASE TABLE' ORDER BY table_name").stdout.decode().splitlines()[1:]
        assert tables and all(t.replace('_','').isalnum() for t in tables)
        # InnoDBの物理的CHECKSUMは復元後の表形式に依存するため、NULL・バイナリも含む論理値を全表で照合する。
        for table in tables:
            columns=db_sql("SELECT column_name FROM information_schema.columns WHERE table_schema='jmrckinki_auth_lab' AND table_name='"+table+"' ORDER BY ordinal_position").stdout.decode().splitlines()[1:]
            assert columns and all(c.replace('_','').isalnum() for c in columns)
            values=','.join('IF(`'+c+'` IS NULL,NULL,HEX(CAST(`'+c+'` AS BINARY)))' for c in columns)
            select='SELECT SHA2(JSON_ARRAY('+values+'),256) AS row_digest FROM '
            left=db_sql(select+'`'+table+'` ORDER BY row_digest').stdout
            right=db_sql(select+'jmrc_domain_restore_lab.`'+table+'` ORDER BY row_digest').stdout
            assert left==right,'Restored logical rows differ: '+table
        cases.append({'case':'架空DBの全表を別DBへ復元してNULL・暗号文を含む全行の論理値一致','result':'PASS'})
    finally:
        db_sql('DROP DATABASE jmrc_domain_restore_lab')
    return {'status':'PASS','cases':cases,'browser_cases':browser_cases,'fixture_only':True,'network_internal':True,'published_ports':[],
            'restored_base_tables':len(tables),'restore_comparison':'all_column_logical_row_digests',
            'production_changed':False,'plesk_subscription_merge_tested':False,'smtp_delivery_tested':False,
            'practice_forum_announce_application_tests':False}
