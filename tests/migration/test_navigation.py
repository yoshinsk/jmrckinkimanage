# Path: tests/migration/test_navigation.py
# 機能: 既存ナビの4リンクだけを変更し、構造が変わった場合の上書き拒否と隣接ソースの保持を確認する。
import importlib.util,unittest
from pathlib import Path
ROOT=Path(__file__).resolve().parents[2]
spec=importlib.util.spec_from_file_location('navigation',ROOT/'integration/prepare_entry_navigation.py');nav=importlib.util.module_from_spec(spec);spec.loader.exec_module(nav)


class NavigationTest(unittest.TestCase):
    def test_actual_header_only_four_hrefs_change(self):
        source=ROOT.parent/'jmrckinki/httpdocs/entry/common/header.php';before=source.read_bytes();after=nav.transform(before)
        restored=after
        for old,new in nav.LINKS.items():restored=restored.replace(b'href="'+new.encode()+b'"',b'href="'+old.encode()+b'"')
        self.assertEqual(restored,before);self.assertEqual(nav.transform(after),after);self.assertEqual(source.read_bytes(),before)
        self.assertNotEqual(after,before)
    def test_unknown_header_structure_is_rejected(self):
        with self.assertRaises(RuntimeError):nav.transform(b'<?php // changed navigation')


if __name__=='__main__':unittest.main()
