# Path: scripts/domain_gateway.py
# 機能: 新ドメインのPlesk追加nginx設定だけを限定配置・復元する。既存アプリ・DB・メール・旧公開設定は変更しない。
import argparse,hashlib,json,os,re,subprocess,time
from datetime import datetime,timezone
from pathlib import Path

DOMAIN='jmrc-kinki.com'
SYSTEM=Path('/var/www/vhosts/system')
BACKUPS=Path('/var/www/vhosts/gymkinki.com/private/jmrc-portal-backups')


def need(ok,message):
    if not ok:raise RuntimeError(message)


def sha(path):return hashlib.sha256(path.read_bytes()).hexdigest() if path.is_file() else None


class Gateway:
    """追加ファイルを今回新設する場合に限定し、既存設定や並行作業を上書きしない。"""
    def __init__(self,system=SYSTEM,backups=BACKUPS,runner=None):
        self.system=system;self.backups=backups;self.target=system/DOMAIN/'conf/vhost_nginx.conf'
        self.runner=runner or subprocess.run

    def command(self,args):
        p=self.runner(args,capture_output=True,timeout=90)
        need(p.returncode==0,'Command failed: '+args[0])
        return p.stdout

    def query(self,sql,database='psa'):
        # 管理用資格情報を引数や成果物に出さず、読取専用SQLだけを子プロセスへ渡す。
        need(sql.lstrip().upper().startswith(('SELECT','SHOW','CHECKSUM')),'Read-only query required')
        env=os.environ.copy();env['MYSQL_PWD']=Path('/etc/psa/.psa.shadow').read_text().strip()
        p=subprocess.run(['mariadb','-uadmin','-N','-B','--database='+database],input=sql.encode(),env=env,capture_output=True,timeout=30)
        need(p.returncode==0,'Read-only database check failed')
        return p.stdout

    def snapshot(self):
        """秘密本文・業務行を保存せず、コード・接続設定・口座/受付/役職等の不変性だけを比較する。"""
        paths=[self.system/'gymkinki.com/conf'/n for n in ['nginx.conf','httpd.conf','vhost.conf','vhost_ssl.conf']]
        site=Path('/var/www/vhosts/gymkinki.com');private=site/'private/jmrc-portal'
        paths+=[private/'auth.config.php']
        paths+=[site/'httpdocs'/n for n in ['announce.php','firebase-messaging-sw.js','index.php']]
        for folder in [site/'httpdocs/manage',site/'httpdocs/entry',site/'httpdocs/practice',(private/'current').resolve()/'src']:
            for base,dirs,files in os.walk(folder):
                dirs[:]=[d for d in dirs if d not in ['uploads','storage','sessions','logs','node_modules','.git'] and not (Path(base)/d).is_symlink()]
                paths.extend(Path(base)/n for n in files if Path(n).suffix in ['.php','.js','.css'] or n in ['.htaccess','.user.ini'])
        protected={str(p):sha(p) for p in sorted(set(paths))}
        sqls={
            'domains':"SELECT name,webspace_id,htype,dns_zone_id,cert_rep_id FROM domains WHERE name IN ('gymkinki.com','jmrc-kinki.com') ORDER BY name",
            'mail':"SELECT m.id,m.mail_name,m.postbox,m.mbox_quota,m.account_id FROM mail m JOIN domains d ON d.id=m.dom_id WHERE d.name IN ('gymkinki.com','jmrc-kinki.com') ORDER BY d.name,m.id",
            'dns':"SELECT r.type,r.host,r.val FROM dns_recs r JOIN domains d ON d.dns_zone_id=r.dns_zone_id WHERE d.name IN ('gymkinki.com','jmrc-kinki.com') ORDER BY d.name,r.id",
        }
        metadata={k:hashlib.sha256(self.query(q)).hexdigest() for k,q in sqls.items()}
        metadata['account_roles_and_events']=hashlib.sha256(self.query('CHECKSUM TABLE users,portal_user_role_grants,jmrc_events,portal_years,portal_bank_accounts','jmrckinki')).hexdigest()
        services={s:self.command(['systemctl','show',s,'-p','MainPID','-p','ActiveState']).decode().strip() for s in ['nginx','httpd','plesk-php84-fpm','plesk-php85-fpm','postfix']}
        return {'protected_files':protected,'metadata':metadata,'services':services}

    def record(self,path,data):
        path.write_text(json.dumps(data,indent=2)+'\n',encoding='utf-8');path.chmod(0o600)

    def regenerate(self):
        self.command(['/usr/local/psa/admin/sbin/httpdmng','--reconfigure-domain',DOMAIN,'-no-restart'])
        self.command(['nginx','-t']);self.command(['httpd','-t'])

    def reload(self):
        # 再起動せず、既存リクエストを処理中のworkerを残して新設定へ切り替える。
        self.command(['systemctl','reload','nginx'])

    def validate_paths(self):
        need(self.target.parent.is_dir(),'Target directory missing')
        need(not self.target.is_symlink(),'Target is a symlink')
        need(not self.system.is_symlink() and self.system.resolve()==self.system,'Unexpected system path')
        self.backups.mkdir(parents=True,exist_ok=True)
        need(not self.backups.is_symlink() and self.backups.resolve()==self.backups,'Unexpected backup path')

    def apply(self,candidate):
        self.validate_paths();need(not self.target.exists(),'Existing custom configuration must not be overwritten')
        need('proxy_pass https://127.0.0.1:7081;' in candidate and 'proxy_ssl_verify on;' in candidate,'Verified local TLS upstream required')
        need('proxy_set_header X-Forwarded-For $remote_addr;' in candidate and 'proxy_next_upstream off;' in candidate,'Client identity and no-retry policy required')
        before=self.snapshot();stamp=datetime.now(timezone.utc).strftime('%Y%m%dT%H%M%S%fZ')
        backup=self.backups/('domain-gateway-'+stamp);backup.mkdir(mode=0o700)
        record=backup/'record.json';digest=hashlib.sha256(candidate.encode()).hexdigest()
        data={'domain':DOMAIN,'target':str(self.target),'before_exists':False,'candidate_sha256':digest,'before':before,'state':'prepared'}
        (backup/'candidate.conf').write_bytes(candidate.encode('utf-8'));(backup/'candidate.conf').chmod(0o600)
        # 生成設定は復元で直接戻さず、比較用の非公開原本として保存する。
        for name in ['nginx.conf','httpd.conf']:
            p=self.target.parent/name
            if p.is_file():(backup/name).write_bytes(p.read_bytes());(backup/name).chmod(0o600)
        self.record(record,data)
        need(self.snapshot()==before,'Protected state changed during preparation')
        fd=os.open(str(self.target),os.O_WRONLY|os.O_CREAT|os.O_EXCL,0o644)
        with os.fdopen(fd,'w',encoding='utf-8',newline='\n') as handle:handle.write(candidate)
        try:
            self.regenerate();need(self.snapshot()==before,'Protected state changed during generation')
            self.reload();need(self.snapshot()==before,'Protected state changed during reload')
            data['state']='active';data['after']=self.snapshot();self.record(record,data)
        except Exception:
            # 自分のファイルだけを撤去する。業務DBや旧アプリへ復元コピーしない。
            if sha(self.target)==digest:
                self.target.unlink();self.regenerate();self.reload();data['state']='rolled_back_after_failure';self.record(record,data)
            raise
        return {'status':'ACTIVE','record':str(record),'candidate_sha256':digest,'protected_state_unchanged':True}

    def rollback(self,record):
        self.validate_paths();need(record.parent.parent==self.backups and not record.is_symlink(),'Invalid backup record')
        data=json.loads(record.read_text(encoding='utf-8'))
        need(data['domain']==DOMAIN and data['target']==str(self.target),'Backup target mismatch')
        need(sha(self.target)==data['candidate_sha256'],'Custom configuration changed; refuse to remove it')
        # 保存後の利用者・申請等が変化してもデータは戻さない。復元中のコードと設定の不変性を確認する。
        before=self.snapshot()
        if data['before_exists']:
            previous=record.parent/'previous.conf';need(sha(previous)==data['previous_sha256'],'Previous configuration mismatch')
            self.target.write_bytes(previous.read_bytes())
        else:self.target.unlink()
        self.regenerate();self.reload()
        need(self.snapshot()==before,'Protected state changed during rollback')
        data['state']='rolled_back';self.record(record,data)
        return {'status':'ROLLED_BACK','record':str(record),'protected_state_unchanged':True}

    def replace(self,candidate,expected):
        """既存の自分の設定だけを更新する。並行変更を検出し、生成・reload失敗時は直前設定へ戻す。"""
        self.validate_paths();need(sha(self.target)==expected,'Current custom configuration changed')
        need('proxy_ssl_verify on;' in candidate and 'proxy_ssl_session_reuse off;' in candidate and 'proxy_next_upstream off;' in candidate,'TLS and no-retry policy required')
        before=self.snapshot();previous=self.target.read_bytes();digest=hashlib.sha256(candidate.encode()).hexdigest()
        backup=self.backups/('domain-gateway-update-'+datetime.now(timezone.utc).strftime('%Y%m%dT%H%M%S%fZ'));backup.mkdir(mode=0o700)
        saved=backup/'previous.conf';saved.write_bytes(previous);saved.chmod(0o600);record=backup/'record.json'
        data={'domain':DOMAIN,'target':str(self.target),'before_exists':True,'previous_sha256':expected,'candidate_sha256':digest,'before':before,'state':'prepared'};self.record(record,data)
        need(self.snapshot()==before and sha(self.target)==expected,'Concurrent configuration change')
        self.target.write_bytes(candidate.encode())
        try:
            self.regenerate();self.reload();need(self.snapshot()==before,'Protected state changed')
            data['state']='active';self.record(record,data)
        except Exception:
            if sha(self.target)==digest:self.target.write_bytes(previous);self.regenerate();self.reload();data['state']='rolled_back_after_failure';self.record(record,data)
            raise
        return {'status':'ACTIVE','record':str(record),'candidate_sha256':digest,'protected_state_unchanged':True}


def main():
    parser=argparse.ArgumentParser();parser.add_argument('action',choices=['audit','apply','replace','rollback']);parser.add_argument('--config');parser.add_argument('--record');parser.add_argument('--expected')
    args=parser.parse_args();need(os.geteuid()==0,'Root execution on the verified Plesk host required')
    gateway=Gateway()
    if args.action=='audit':result=gateway.snapshot()
    elif args.action in ['apply','replace']:
        need(args.config is not None,'Config required');candidate=Path(args.config).read_text(encoding='utf-8')
        result=gateway.apply(candidate) if args.action=='apply' else gateway.replace(candidate,args.expected)
    else:need(args.record is not None,'Record required');result=gateway.rollback(Path(args.record))
    print(json.dumps(result))


if __name__=='__main__':main()
