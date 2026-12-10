# Path: integration/prepare_domain_services.py
# 機能: 既存アナウンスの認証と業務処理を保持し、印の引継ぎ・通知の新URL・再設定案内だけを追加する。
from pathlib import Path

BRIDGE='''<!-- JMRC domain migration: marks only, no server upload -->
<script src="/manage/assets/announce-transfer.js"></script>
<script>
JmrcAnnounceTransfer.mount(Number(eventId), entries.map(e => Number(e.id)), function () {
    reRunList = JSON.parse(localStorage.getItem('rerun_' + eventId) || '[]');
    absentList = JSON.parse(localStorage.getItem('absent_' + eventId) || '[]');
    populateSelects(); render();
});
</script>
'''
NOTICE='''<aside style="padding:12px;font-size:1rem" role="note">新URLへ移った方は、この端末でベルの「通知」を設定し直してください。iPhoneは新URLをホーム画面へ追加し、そのアイコンから開きます。旧URLの登録は消していません。</aside>
'''


def transform(name, content):
    """完全一致した箇所だけを変更し、既存の専用認証値やFirebase資格情報をコピーしない。"""
    if name=='announce.php':
        if b'<!-- JMRC domain migration: marks only' in content:return content
        if content.count(b'const eventId = ')!=1 or content.count(b'function populateSelects()')!=1 or b"'id' => $e['id']" not in content:raise RuntimeError('Announce source changed')
        position=content.rfind(b'</body>')
        if position<0:raise RuntimeError('Announce closing body missing')
        return content[:position]+BRIDGE.encode()+content[position:]
    if name=='entry/forum_new/api.php':
        old=b'$url = "https://gymkinki.com/entry/forum_new/";';new=b'$url = "https://jmrc-kinki.com/entry/forum_new/";'
        if old not in content and content.count(new)==1:return content
        if content.count(old)!=1:raise RuntimeError('Notification URL changed')
        return content.replace(old,new)
    if name=='entry/forum_new/index.php':
        if NOTICE.encode() in content:return content
        if content.count(b'<body>')!=1:raise RuntimeError('Forum markup changed')
        return content.replace(b'<body>',b'<body>\n'+NOTICE.encode(),1)
    raise RuntimeError('Unknown migration source')


def prepare(web):
    for name in ['announce.php','entry/forum_new/api.php','entry/forum_new/index.php']:
        path=Path(web)/name;before=path.read_bytes();after=transform(name,before)
        if after!=before:path.write_bytes(after)
