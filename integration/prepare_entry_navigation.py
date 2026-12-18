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


# スマートフォン専用欄には練習会とフォーラムだけを残す。登録はサインインの下の共通リンクを使う。
MOBILE_REGISTRATION = '''          <?php if (!$loggedIn): ?>
            <!-- エントラント登録（未ログイン時） -->
            <a href="<?=h($BASE)?>regist.php" class="btn btn-warning fw-bold text-start shadow-sm py-2">
              <i class="bi bi-person-plus-fill me-1"></i> エントラント登録
            </a>
          <?php endif; ?>

'''.encode()
REGISTRATION_LINK = b'href="<?=h($BASE)?>regist.php"'


# 元のブランドリンクを残し、スマートフォンでも行き先が読めるボタンをメニューに置く。
MENU = b'<div class="collapse navbar-collapse" id="mainNav">'
PORTAL_BUTTON = '<a class="btn btn-outline-light my-2 me-xl-2 text-nowrap" href="/manage/">ポータルへ戻る</a>'.encode()
HOME = '<p class="text-center mt-4"><a href="http://jmrc-kinki.net/">JMRC近畿ホームページ</a></p>'.encode()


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
    # 未知のメニュー構造や共通リンクの欠落は、重複解消に見せかけて配信しない。
    if result.count(MOBILE_REGISTRATION) > 1:
        raise RuntimeError('Unexpected mobile registration block')
    result=result.replace(MOBILE_REGISTRATION,b'')
    if result.count(REGISTRATION_LINK)!=1 or b"nav_active(['regist.php','/regist.php'])" not in result:
        raise RuntimeError('Expected a single shared registration link')
    if result.count(MENU)!=1 or result.count(PORTAL_BUTTON)>1:
        raise RuntimeError('Unexpected portal button placement')
    if PORTAL_BUTTON not in result:
        result=result.replace(MENU,MENU+PORTAL_BUTTON)
    return result.replace(OLD_BRAND, BRAND)


def transform_index(content):
    """従来の一覧処理の前にだけ入口の振り分けを挿入する。"""
    if content.count(ENTRY_START) != 1:
        raise RuntimeError('Unexpected public event index')
    if PORTAL_REDIRECT + ENTRY_START in content:
        return content
    return content.replace(ENTRY_START, PORTAL_REDIRECT + ENTRY_START)


def transform_club_registration(content):
    """クラブ用アカウントの見出しと公式サイトの案内を変更し、登録区分と送信処理を保持する。"""
    old = '<h1 class="h4 mb-3">主催クラブ登録</h1>'.encode()
    new = '<h1 class="h4 mb-3">クラブ登録</h1>'.encode()
    if content.count(old) + content.count(new) != 1:
        raise RuntimeError('Unexpected club registration heading')
    footer=b"<?php require __DIR__.'/common/footer.php'; ?>"
    if content.count(footer)!=1 or content.count(HOME)>1:
        raise RuntimeError('Unexpected club registration footer')
    if HOME not in content:
        content=content.replace(footer,HOME+footer)
    return content.replace(old, new)


HELP_ASSETS = b'''<link rel="stylesheet" href="/manage/assets/operation-help.css">
<script src="/manage/assets/operation-help.js?v=entry-20261215" defer></script>
'''


def registration_help(content):
    """登録画面の見出しの前にだけ説明の読み込みを追加し、フォームと送信先を保持する。"""
    marker = b'<h1 class="h4 mb-3">'
    if content.count(marker) != 1 or content.count(b'form class="needs-validate" action="register_handler.php"') != 1:
        raise RuntimeError('Unexpected registration form')
    if HELP_ASSETS + marker in content:
        return content
    if b'operation-help.' in content:
        raise RuntimeError('Unexpected registration help')
    return content.replace(marker, HELP_ASSETS + marker)


def prepare(entry):
    header = Path(entry)/'common/header.php'
    index = Path(entry)/'index.php'
    club = Path(entry)/'clubregist.php'
    changes = {header:transform(header.read_bytes()), index:transform_index(index.read_bytes()),
               club:registration_help(transform_club_registration(club.read_bytes()))}
    # 一覧とクラブ登録だけを検査する旧来の隔離コピーにも対応する。
    entrant = Path(entry)/'regist.php'
    if entrant.exists():
        changes[entrant] = registration_help(entrant.read_bytes())
    changed = False
    for path, content in changes.items():
        if path.read_bytes() != content:
            path.write_bytes(content)
            changed = True
    return changed
