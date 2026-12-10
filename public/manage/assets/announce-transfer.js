// Path: public/manage/assets/announce-transfer.js
// 機能: アナウンスの再出走・不出走の印だけを端末間・新旧ホスト間で移す。氏名・認証情報は出力しない。
(function (root) {
    'use strict';
    const LIMIT = 262144;
    const fail = message => { throw new Error(message); };
    const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
    function ids(values) {
        if (!Array.isArray(values) || values.length > 10000 || values.some(n => !Number.isSafeInteger(n) || n < 1) || new Set(values).size !== values.length) fail('エントリー番号を確認できません。読み込みを中止しました。');
        return values;
    }
    function context(event, entries) {
        ids([event]); ids(entries);
        return {event_id: event, entry_ids: entries};
    }
    function marks(value, length) {
        if (!Array.isArray(value) || value.length > length || value.some(n => !Number.isSafeInteger(n) || n < 0 || n >= length) || new Set(value).size !== value.length) fail('保存された印の形式が不正です。元データを保持して中止しました。');
        return value;
    }
    function read(storage, key, length) {
        const value = storage.getItem(key);
        return value === null ? [] : marks(JSON.parse(value), length);
    }
    function capture(storage, event, entries) {
        const state = context(event, entries);
        return {format: 'jmrc-announce-marks', version: 1, ...state,
            rerun: read(storage, 'rerun_' + event, entries.length).map(i => entries[i]),
            absent: read(storage, 'absent_' + event, entries.length).map(i => entries[i])};
    }
    function plan(text, storage, event, entries) {
        if (typeof text !== 'string' || text.length > LIMIT) fail('引継ぎファイルは256KB以内にしてください。');
        const value = JSON.parse(text), state = context(event, entries);
        const keys = ['format', 'version', 'event_id', 'entry_ids', 'rerun', 'absent'];
        if (!value || typeof value !== 'object' || !same(Object.keys(value).sort(), keys.sort()) || value.format !== 'jmrc-announce-marks' || value.version !== 1) fail('このファイルはアナウンスの引継ぎ用ではありません。');
        ids(value.entry_ids);
        if (value.event_id !== state.event_id || !same(value.entry_ids, entries)) fail('大会または名簿の並びが一致しません。元の大会画面と最新の名簿を確認してください。');
        const changes = [];
        for (const [field, prefix] of [['rerun', 'rerun_'], ['absent', 'absent_']]) {
            ids(value[field]);
            const next = value[field].map(id => entries.indexOf(id)); marks(next, entries.length);
            const key = prefix + event, before = storage.getItem(key), current = read(storage, key, entries.length);
            if (current.length && !same(current, next)) fail('この端末には異なる印があります。上書きせず中止しました。先にこの端末の印も保存して担当者へ確認してください。');
            changes.push({key, before, after: JSON.stringify(next)});
        }
        return changes;
    }
    function apply(storage, changes) {
        // 確認後に別タブで変わった場合も上書きせず、2項目の保存失敗時は元の値へ戻す。
        if (changes.some(c => storage.getItem(c.key) !== c.before)) fail('確認中に別画面で印が変わりました。読み込み直してください。');
        const written = [];
        try { for (const c of changes) { storage.setItem(c.key, c.after); written.push(c); } }
        catch (error) {
            for (const c of written.reverse()) { if (c.before === null) storage.removeItem(c.key); else storage.setItem(c.key, c.before); }
            throw error;
        }
    }
    function mount(event, entries, onApplied) {
        const panel = document.createElement('details'); panel.className = 'container-fluid my-3';
        const summary = document.createElement('summary'); summary.textContent = '新しいURLへ再出走・不出走の印を引き継ぐ'; panel.append(summary);
        const help = document.createElement('p'); help.id = 'marks-help';
        help.textContent = '同じ大会を開き、①旧URLでファイルを保存 → ②新URLでサインイン → ③ファイルを選択 → ④内容を確認して読み込みます。元の端末の印は消しません。氏名・住所・パスワードはファイルに含めません。'; panel.append(help);
        const save = document.createElement('button'); save.type = 'button'; save.className = 'btn btn-outline-primary m-1'; save.textContent = '① この端末の印をファイルに保存'; panel.append(save);
        const label = document.createElement('label'); label.htmlFor = 'marks-file'; label.textContent = '③ 引継ぎファイルを選択'; panel.append(label);
        const file = document.createElement('input'); file.id = 'marks-file'; file.type = 'file'; file.accept = '.json,application/json'; file.setAttribute('aria-describedby', 'marks-help'); file.className = 'form-control my-2'; panel.append(file);
        const preview = document.createElement('p'); preview.setAttribute('role', 'status'); panel.append(preview);
        const confirm = document.createElement('button'); confirm.type = 'button'; confirm.className = 'btn btn-primary m-1'; confirm.textContent = '④ 内容を確認して印を読み込む'; confirm.hidden = true; panel.append(confirm);
        let pending = null, generation = 0;
        const report = error => { preview.textContent = error instanceof Error ? error.message : '読み込みに失敗しました。元のデータを確認してください。'; };
        save.addEventListener('click', () => {
            try {
                const data = capture(localStorage, event, entries), blob = new Blob([JSON.stringify(data)], {type: 'application/json'}), url = URL.createObjectURL(blob);
                const a = document.createElement('a'); a.href = url; a.download = 'jmrc-announce-' + event + '.json'; document.body.append(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(url), 1000);
                preview.textContent = '大会' + event + 'の印を保存しました。次に新URLで同じ大会を開いてください。';
            } catch (error) { report(error); }
        });
        file.addEventListener('change', async () => {
            const token = ++generation; pending = null; confirm.hidden = true;
            try {
                const selected = file.files[0]; if (!selected) return;
                if (selected.size > LIMIT) fail('引継ぎファイルは256KB以内にしてください。');
                const text = await selected.text(); if (token !== generation) return;
                pending = plan(text, localStorage, event, entries);
                preview.textContent = '大会' + event + '：再出走' + JSON.parse(pending[0].after).length + '件、不出走' + JSON.parse(pending[1].after).length + '件。まだ保存していません。'; confirm.hidden = false;
            } catch (error) { report(error); }
        });
        confirm.addEventListener('click', () => {
            try { if (!pending) return; apply(localStorage, pending); pending = null; confirm.hidden = true; onApplied(); preview.textContent = '印を読み込み、画面へ反映しました。次に再出走リストと不出走の表示を確認してください。'; }
            catch (error) { pending = null; confirm.hidden = true; report(error); }
        });
        document.body.append(panel);
    }
    const api = {capture, plan, apply, mount};
    if (typeof module === 'object' && module.exports) module.exports = api;
    else root.JmrcAnnounceTransfer = api;
})(typeof globalThis === 'object' ? globalThis : this);
