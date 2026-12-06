# Path: tests/operator_lab/test_safety.py
# 機能: 配布・配置の対象固定と既存出力の保護を、実サーバーへ接続せず検証する。
from pathlib import Path
import importlib.util,sys,tempfile,types,unittest
ROOT=Path(__file__).resolve().parents[2]
if sys.platform=='win32':sys.modules.setdefault('pwd',types.SimpleNamespace())
def module(name):
 spec=importlib.util.spec_from_file_location(name,ROOT/'scripts/operator_lab'/f'{name}.py');m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m);return m
install=module('install');build=module('build');reset=module('reset');identity=module('update_identity');duties=module('update_duties')
class Safety(unittest.TestCase):
 def test_only_dedicated_target(self):install.validate_root()
 def test_production_host_rejected(self):
  with self.assertRaises(ValueError):install.validate_root(Path('/var/www/vhosts/gymkinki.com'))
 def test_production_database_rejected(self):
  with self.assertRaises(ValueError):install.validate_root(database='jmrckinki')
 def test_other_host_rejected(self):
  with self.assertRaises(ValueError):install.validate_root(Path('/tmp/lab'))
 def test_existing_output_preserved(self):
  with tempfile.TemporaryDirectory() as p:
   out=Path(p)/'existing';out.mkdir();(out/'note').write_text('keep')
   with self.assertRaises(ValueError):build.build(out)
   self.assertEqual((out/'note').read_text(),'keep')
 def test_new_bundle_includes_club_identity_migration(self):
  with tempfile.TemporaryDirectory() as p:
   out=Path(p)/'bundle';manifest=build.build(out)
   self.assertFalse(manifest['production_data'])
   self.assertTrue((out/'schema/021_club_identity.sql').is_file())
   self.assertTrue((out/'schema/020_club_joining_charges.sql').is_file())
   self.assertTrue((out/'site/identity-practice.php').is_file())
   self.assertFalse((out/'auth.config.php').exists())
 def test_identity_update_rejects_production_host(self):
  with self.assertRaises(RuntimeError):identity.validate_target(Path('/var/www/vhosts/gymkinki.com'))
 def test_identity_update_rejects_production_database(self):
  with self.assertRaises(RuntimeError):identity.validate_target(database='jmrckinki')
 def test_reset_requires_exact_marker(self):
  reset.validate({'kind':'jmrc-operator-lab','domain':reset.DOMAIN,'database':reset.DB},reset.DOMAIN)
 def test_duties_rejects_production_host(self):
  with self.assertRaises(RuntimeError):duties.validate_target(Path('/var/www/vhosts/gymkinki.com'))
 def test_duties_rejects_production_db(self):
  with self.assertRaises(RuntimeError):duties.validate_target(database='jmrckinki')
 def test_duties_no_entry_or_credentials_in_allowlist(self):
  self.assertTrue(all('entry/' not in n and 'config' not in n and 'accounts' not in n for n in duties.FILES))
  self.assertIn('src/Club/ClubDuties.php',duties.FILES)
  self.assertIn('src/Club/ClubRenewalPayment.php',duties.FILES)
 def test_reset_rejects_production_db(self):
  with self.assertRaises(ValueError):reset.validate({'kind':'jmrc-operator-lab','domain':reset.DOMAIN,'database':'jmrckinki'},reset.DOMAIN)
 def test_reset_rejects_missing_confirmation(self):
  with self.assertRaises(ValueError):reset.validate({'kind':'jmrc-operator-lab','domain':reset.DOMAIN,'database':reset.DB},'yes')
if __name__=='__main__':unittest.main()
