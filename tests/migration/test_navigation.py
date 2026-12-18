# Path: tests/migration/test_navigation.py
# 機能: 共通の入口とヘッダーの限定変更、再適用、隣接ソースの保持を確認する。
import importlib.util,unittest
from pathlib import Path
ROOT=Path(__file__).resolve().parents[2]
spec=importlib.util.spec_from_file_location('navigation',ROOT/'integration/prepare_entry_navigation.py');nav=importlib.util.module_from_spec(spec);spec.loader.exec_module(nav)


class NavigationTest(unittest.TestCase):
    def test_actual_header_links_and_brand(self):
        source=ROOT.parent/'jmrckinki/httpdocs/entry/common/header.php';before=source.read_bytes();after=nav.transform(before)
        self.assertEqual(after.count(nav.BRAND),1)
        self.assertEqual(after.count(nav.PORTAL_BUTTON),1)
        restored=after.replace(nav.BRAND,nav.OLD_BRAND).replace(nav.PORTAL_BUTTON,b'')
        for old,new in nav.LINKS.items():restored=restored.replace(b'href="'+new.encode()+b'"',b'href="'+old.encode()+b'"')
        self.assertEqual(after.count(nav.REGISTRATION_LINK),1)
        self.assertEqual(restored,before.replace(nav.MOBILE_REGISTRATION,b''));self.assertEqual(nav.transform(after),after);self.assertEqual(source.read_bytes(),before)
        self.assertNotEqual(after,before)
    def test_unknown_header_structure_is_rejected(self):
        with self.assertRaises(RuntimeError):nav.transform(b'<?php // changed navigation')

    def test_club_registration_heading_and_home(self):
        before=(ROOT.parent/'jmrckinki/httpdocs/entry/clubregist.php').read_bytes()
        after=nav.transform_club_registration(before)
        self.assertEqual(after.count(nav.HOME),1)
        self.assertEqual(after.replace(nav.HOME,b''),before.replace('主催クラブ登録</h1>'.encode(),'クラブ登録</h1>'.encode()))
        self.assertIn('>クラブ登録</h1>'.encode(),after)
        self.assertEqual(nav.transform_club_registration(after),after)
        with self.assertRaises(RuntimeError):nav.transform_club_registration(b'<h1>unknown</h1>')

    def test_registration_help_preserves_form_and_handlers(self):
        # 登録区分やAPIを含む既存フォーム全体をバイト単位で比較する。
        for name in ['clubregist.php','regist.php']:
            before=(ROOT.parent/'jmrckinki/httpdocs/entry'/name).read_bytes()
            after=nav.registration_help(before)
            self.assertEqual(after.count(nav.HELP_ASSETS),1)
            self.assertEqual(after.replace(nav.HELP_ASSETS,b''),before)
            self.assertEqual(nav.registration_help(after),after)
            with self.assertRaises(RuntimeError):
                nav.registration_help(after.replace(b'register_handler.php',b'changed.php'))
        self.assertIn(nav.HELP_ASSETS,(ROOT/'integration/jmrckinki/login.php').read_bytes().replace(b'\r\n',b'\n'))

    def test_public_list_is_preserved(self):
        before=(ROOT.parent/'jmrckinki/httpdocs/entry/index.php').read_bytes()
        after=nav.transform_index(before)
        self.assertEqual(after.count(nav.PORTAL_REDIRECT),1)
        self.assertEqual(after.replace(nav.PORTAL_REDIRECT,b''),before)
        self.assertEqual(nav.transform_index(after),after)
        with self.assertRaises(RuntimeError):nav.transform_index(b'<?php // unknown')


if __name__=='__main__':unittest.main()
