# Path: integration/prepare_entry_navigation.py
# 機能: 配置用コピーの共通ヘッダーと入口を変更する。隣接リポジトリの原本は保持する。
from pathlib import Path

LINKS={'https://gymkinki.com/practice/':'/practice/','https://gymkinki.com/entry/forum_new/':'/entry/forum_new/'}
OLD_BRAND = b"""<a class="navbar-brand" href="<?=h($BASE)?>index.php"><?=h($config['system_name'] ?? 'JMRC Admin')?></a>"""
BRAND = '<a class="navbar-brand" href="/manage/">JMRC近畿WEB</a>'.encode()
ENTRY_START = b"require_once __DIR__ . '/common/functions.php';"
PORTAL_REDIRECT = """// /entry/ からはポータルへ。公開一覧の index.php と絞り込み条件は維持する。
if (in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)
    && parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/entry/'
    && !isset($_GET['y']) && !isset($_GET['types']) && !isset($_GET['fmt'])) {
    header('Location: /manage/', true, 302);
    exit;
}

""".encode()


def transform(content):
    """想定したPC/スマートフォン2箇所以外の変更や、不完全な先行編集を受け入れない。"""
    result=content
    for old,new in LINKS.items():
        old=b'href="'+old.encode()+b'"';new=b'href="'+new.encode()+b'"'
        if result.count(old)==0 and result.count(new)>=2:continue
        if result.count(old)!=2:raise RuntimeError('Navigation structure changed; review before deployment')
        result=result.replace(old,new)
    if result.count(OLD_BRAND) + result.count(BRAND) != 1:
        raise RuntimeError('Unexpected entry brand')
    return result.replace(OLD_BRAND, BRAND)


def transform_index(content):
    """従来の一覧処理の前にだけ入口の振り分けを挿入する。"""
    if content.count(ENTRY_START) != 1:
        raise RuntimeError('Unexpected public event index')
    if PORTAL_REDIRECT + ENTRY_START in content:
        return content
    return content.replace(ENTRY_START, PORTAL_REDIRECT + ENTRY_START)


def transform_club_registration(content):
    """クラブ用アカウントの見出しだけを変更し、登録区分と送信処理を保持する。"""
    old = '<h1 class="h4 mb-3">主催クラブ登録</h1>'.encode()
    new = '<h1 class="h4 mb-3">クラブ登録</h1>'.encode()
    if content.count(old) + content.count(new) != 1:
        raise RuntimeError('Unexpected club registration heading')
    return content.replace(old, new)


def prepare(entry):
    header = Path(entry)/'common/header.php'
    index = Path(entry)/'index.php'
    club = Path(entry)/'clubregist.php'
    changes = {header:transform(header.read_bytes()), index:transform_index(index.read_bytes()),
               club:transform_club_registration(club.read_bytes())}
    changed = False
    for path, content in changes.items():
        if path.read_bytes() != content:
            path.write_bytes(content)
            changed = True
    return changed
