# Path: tests/migration/test_domain_gateway.py
# 機能: 一時フォルダーで限定配置・復元・競合拒否・失敗時撤去を検証。本番コマンド・DB・サービスへ接続しない。
import importlib.util,json,subprocess,tempfile,unittest
from pathlib import Path
ROOT=Path(__file__).resolve().parents[2]
spec=importlib.util.spec_from_file_location('gateway',ROOT/'scripts/domain_gateway.py');module=importlib.util.module_from_spec(spec);spec.loader.exec_module(module)
CANDIDATE=(ROOT/'design/phase2/jmrc-kinki-vhost-nginx.conf').read_text(encoding='utf-8')


class LabGateway(module.Gateway):
    def __init__(self,root):
        self.commands=[];self.fail=None;self.state={'protected':'fixture'}
        super().__init__(root/'system',root/'private/backups',self.run)
        self.target.parent.mkdir(parents=True);(self.target.parent/'nginx.conf').write_text('fixture generated')
    def snapshot(self):return dict(self.state)
    def run(self,args,**kwargs):
        self.commands.append(args)
        if self.fail and self.fail(args):return subprocess.CompletedProcess(args,1,b'',b'fixture failure')
        return subprocess.CompletedProcess(args,0,b'',b'')


class GatewayTest(unittest.TestCase):
    def setUp(self):
        self.tmp=tempfile.TemporaryDirectory();self.root=Path(self.tmp.name);self.g=LabGateway(self.root)
    def tearDown(self):self.tmp.cleanup()
    def test_existing_configuration_update_and_restore(self):
        initial=CANDIDATE.replace('proxy_ssl_session_reuse off;','proxy_ssl_session_reuse on;');self.g.target.write_text(initial,encoding='utf-8',newline='\n');old=module.sha(self.g.target)
        result=self.g.replace(CANDIDATE,old);self.assertEqual(result['status'],'ACTIVE');self.g.rollback(Path(result['record']));self.assertEqual(module.sha(self.g.target),old)
    def test_existing_configuration_update_refuses_concurrent_edit(self):
        self.g.target.write_text('changed by another operator',encoding='utf-8')
        with self.assertRaises(RuntimeError):self.g.replace(CANDIDATE,'0'*64)
    def test_roundtrip_retains_old_data(self):
        old=self.root/'old-data';old.write_text('preserve');inode=old.stat().st_ino
        result=self.g.apply(CANDIDATE);self.assertEqual(result['status'],'ACTIVE')
        self.assertEqual(self.g.target.read_text(encoding='utf-8'),CANDIDATE)
        self.assertEqual(self.g.rollback(Path(result['record']))['status'],'ROLLED_BACK')
        self.assertFalse(self.g.target.exists());self.assertEqual(old.read_text(),'preserve');self.assertEqual(old.stat().st_ino,inode)
        self.assertTrue(all('restart' not in cmd for cmd in self.g.commands));self.assertFalse(any('--reconfigure-all' in cmd for cmd in self.g.commands))
        self.assertTrue(all(cmd[2]=='jmrc-kinki.com' and cmd[-1]=='-no-restart' for cmd in self.g.commands if '--reconfigure-domain' in cmd))
    def test_existing_custom_is_not_overwritten(self):
        self.g.target.write_text('operator configuration')
        with self.assertRaises(RuntimeError):self.g.apply(CANDIDATE)
        self.assertEqual(self.g.target.read_text(),'operator configuration');self.assertEqual(self.g.commands,[])
    def test_target_symlink_rejected(self):
        other=self.root/'keep';other.write_text('keep');self.g.target.symlink_to(other)
        with self.assertRaises(RuntimeError):self.g.apply(CANDIDATE)
        self.assertEqual(other.read_text(),'keep')
    def test_required_security_settings(self):
        for value in ['proxy_ssl_verify on;','proxy_next_upstream off;','proxy_set_header X-Forwarded-For $remote_addr;']:
            with self.subTest(value=value),self.assertRaises(RuntimeError):self.g.apply(CANDIDATE.replace(value,''))
        self.assertFalse(self.g.target.exists())
    def test_changed_custom_not_removed(self):
        r=self.g.apply(CANDIDATE);self.g.target.write_text('parallel change')
        with self.assertRaises(RuntimeError):self.g.rollback(Path(r['record']))
        self.assertEqual(self.g.target.read_text(),'parallel change')
    def test_unrelated_record_rejected(self):
        r=self.g.apply(CANDIDATE);other=self.root/'record.json';other.write_text(Path(r['record']).read_text())
        with self.assertRaises(RuntimeError):self.g.rollback(other)
        self.assertTrue(self.g.target.exists())
    def test_generation_failure_restores_only_custom(self):
        failures=[]
        def fail(args):
            if '--reconfigure-domain' in args and not failures:failures.append(1);return True
            return False
        self.g.fail=fail
        with self.assertRaises(RuntimeError):self.g.apply(CANDIDATE)
        self.assertFalse(self.g.target.exists());self.assertEqual(len(failures),1)
        record=next(self.g.backups.glob('*/record.json'));self.assertEqual(json.loads(record.read_text())['state'],'rolled_back_after_failure')
    def test_reload_failure_restores(self):
        failed=[]
        def fail(args):
            if args[:2]==['systemctl','reload'] and not failed:failed.append(1);return True
            return False
        self.g.fail=fail
        with self.assertRaises(RuntimeError):self.g.apply(CANDIDATE)
        self.assertFalse(self.g.target.exists())
    def test_record_cannot_select_other_domain(self):
        r=self.g.apply(CANDIDATE);p=Path(r['record']);data=json.loads(p.read_text());data['domain']='other.invalid';p.write_text(json.dumps(data))
        with self.assertRaises(RuntimeError):self.g.rollback(p)
        self.assertTrue(self.g.target.exists())


if __name__=='__main__':unittest.main()
