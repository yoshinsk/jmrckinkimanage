# Path: tests/migration/test_domain_services.py
# 機能: 隣接ソースを変更せず限定変換を確認し、想定外の構造の上書きを拒否する。
from pathlib import Path
import runpy,unittest
ROOT=Path(__file__).resolve().parents[2]
M=runpy.run_path(str(ROOT/'integration/prepare_domain_services.py'))


class DomainServicesTest(unittest.TestCase):
    def test_current_source_only_expected_fragments_change(self):
        for name in ['announce.php','entry/forum_new/api.php','entry/forum_new/index.php']:
            with self.subTest(name=name):
                p=ROOT.parent/'jmrckinki/httpdocs'/name;before=p.read_bytes();after=M['transform'](name,before)
                self.assertNotEqual(before,after);self.assertEqual(M['transform'](name,after),after);self.assertEqual(p.read_bytes(),before)
                if name=='announce.php':self.assertEqual(after.replace(M['BRIDGE'].encode(),b''),before)
                elif name.endswith('api.php'):self.assertEqual(after.replace(b'$url = "https://jmrc-kinki.com/entry/forum_new/";',b'$url = "https://gymkinki.com/entry/forum_new/";'),before)
                else:self.assertEqual(after.replace(b'<body>\n'+M['NOTICE'].encode(),b'<body>'),before)
    def test_structure_conflict_refused(self):
        for name in ['announce.php','entry/forum_new/api.php','entry/forum_new/index.php','unexpected.php']:
            with self.subTest(name=name),self.assertRaises(RuntimeError):M['transform'](name,b'<?php // parallel edit')


if __name__=='__main__':unittest.main()
