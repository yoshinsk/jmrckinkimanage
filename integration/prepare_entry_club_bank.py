# Path: integration/prepare_entry_club_bank.py
# 機能: 共通認証と案内を組み込んだエントリーの配置用コピーに、クラブ口座の任意入力を適用する。
from pathlib import Path
import re


def once(text, old, new):
    """元の処理が変わった場合は、誤った場所を書き換える前に停止する。"""
    if text.count(old) != 1:
        raise RuntimeError('Review entry club bank integration: ' + old[:45])
    return text.replace(old, new)


def registration(text):
    """初回登録では口座の値を送信しない。パスワード以降の項目は残す。"""
    start = text.index('  <div class="mb-3"><label class="form-label">送金先銀行口座情報')
    end = text.index('  <!-- パスワード入力エリア', start)
    if re.findall(r'name="([^"]+)"', text[start:end]) != [
            'bank_name', 'bank_branch', 'bank_type', 'bank_type', 'bank_account', 'bank_account_holder']:
        raise RuntimeError('Unexpected club registration fields')
    return text[:start] + '  <p>銀行口座の登録は不要です。必要な場合は、登録後にオンラインエントリーのマイページで入力できます。</p>\n\n' + text[end:]


def create(text):
    """古い画面から届く口座は採用しない。メール認証前の再登録では同じIDの口座だけ引き継ぐ。"""
    guard = '    if ($isReRegistration) { portal_guard_reregistration($pdo,$userId); }'
    text = once(text, guard, guard + """
    // 仮登録を作り直す前に、保存済みの口座を同じトランザクション内で確保する。
    $clubBank = ['', '', '', '', null];
    if ($isReRegistration && $roleId === 2) {
        $bank = $pdo->prepare('SELECT bank_name, bank_branch, bank_account, bank_account_holder, bank_type FROM clubs WHERE user_id=? FOR UPDATE');
        $bank->execute([$userId]);
        $clubBank = $bank->fetch(PDO::FETCH_NUM) ?: $clubBank;
    }""")
    return once(text, "$_POST['bank_name']??'', $_POST['bank_branch']??'', $_POST['bank_account']??'', $_POST['bank_account_holder']??'', $_POST['bank_type']??'普通'", '...$clubBank')


def profile(text):
    """連絡先などの必須条件は変えず、口座だけを任意にする。"""
    start = text.index('      <div class="row">\n        <div class="col-md-4 mb-2"><input type="text" name="bank_name"')
    end = text.index('      <button class="btn btn-primary">保存', start)
    fields = text[start:end]
    if fields.count(' data-required') != 4 or fields.count('name="bank_') != 6:
        raise RuntimeError('Unexpected club profile fields')
    # 旧画面の半角チェックは全角英数字の自動変換より先に保存を止めるため、口座番号はサーバーで検証する。
    fields = fields.replace(' data-required', '').replace(' data-type="alnum"', '')
    for name, label in [('bank_name', '銀行名'), ('bank_branch', '支店名'),
                        ('bank_account', '口座番号'), ('bank_account_holder', '口座名義人')]:
        fields = once(fields, f'name="{name}"', f'name="{name}" aria-label="{label}"')
    return text[:start] + """      <h2 class="h5 mt-3">クラブの銀行口座（任意）</h2>
      <p>口座を登録しなくても、ほかの項目を保存できます。<br>
        登録・訂正するときは、銀行名、支店名、口座の種類、口座番号、口座名義人を確認して「保存」を押してください。
        口座の欄をすべて空にしても、登録済みの口座は消えません。</p>
      <?php // 別の画面で訂正された口座を古い内容で上書きしないための照合値。
      $bankSnapshot = [$p['bank_name'], $p['bank_branch'], $p['bank_type'] ?? '', $p['bank_account'], $p['bank_account_holder']]; ?>
      <input type="hidden" name="club_bank_version" value="<?=hash('sha256', serialize($bankSnapshot))?>">
""" + fields + text[end:]


def update(text):
    """変更時だけ口座を検証し、クラブ情報と同じトランザクションで保存する。"""
    text = once(text, ",'bank_name','bank_branch','bank_account','bank_account_holder'];", '];')
    marker = '        $sql = "UPDATE clubs SET'
    fragment = Path(__file__).with_name('club_bank_update.php').read_text(encoding='utf-8')
    text = once(text, marker, fragment.removeprefix('<?php\n') + '\n' + marker)
    # clubs には updated_at 列がない。ほかの役職の UPDATE には触れない。
    text = once(text, 'contact_email=?,\n            bank_name=?, bank_branch=?, bank_type=?, bank_account=?, bank_account_holder=?,\n            updated_at=NOW()',
                'contact_email=?{$bankSet}')
    return once(text, "trim($_POST['bank_name']), trim($_POST['bank_branch']), ($_POST['bank_type']??'普通'), trim($_POST['bank_account']), trim($_POST['bank_account_holder']),", '...$bankValues,')


def prepare(entry):
    """4ファイルすべての前提を確認し、OSにかかわらず同一の配置物を生成する。"""
    entry = Path(entry)
    if entry.resolve() == (Path(__file__).resolve().parents[2] / 'jmrckinki/httpdocs/entry').resolve():
        raise ValueError('Use a staging copy')
    changes = {}
    for name, transform in [('clubregist.php', registration), ('register_handler.php', create),
                            ('mypage.php', profile), ('update_profile.php', update)]:
        path = entry / name
        changes[path] = transform(path.read_text(encoding='utf-8')).encode('utf-8')
    for path, data in changes.items():
        path.write_bytes(data)
