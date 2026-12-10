# Path: integration/prepare_entry_navigation.py
# 機能: 既存ナビの4つのhrefだけを同一ホスト相対URLへ変更する。隣接リポジトリ・認証・業務処理を変更しない。
from pathlib import Path

LINKS={'https://gymkinki.com/practice/':'/practice/','https://gymkinki.com/entry/forum_new/':'/entry/forum_new/'}


def transform(content):
    """想定したPC/スマートフォン2箇所以外の変更や、不完全な先行編集を受け入れない。"""
    result=content
    for old,new in LINKS.items():
        old=b'href="'+old.encode()+b'"';new=b'href="'+new.encode()+b'"'
        if result.count(old)==0 and result.count(new)>=2:continue
        if result.count(old)!=2:raise RuntimeError('Navigation structure changed; review before deployment')
        result=result.replace(old,new)
    return result


def prepare(entry):
    path=Path(entry)/'common/header.php';before=path.read_bytes();after=transform(before)
    if before!=after:path.write_bytes(after)
    return before!=after
