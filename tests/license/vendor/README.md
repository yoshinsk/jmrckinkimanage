# 隔離ブラウザー検証用CSS

既存ヘッダーが読み込むBootstrap 5.3.3を、そのまま隔離ブラウザーへ返します。外部への通信を許可せず、実際の入力欄・余白・ボタンの描画を確認するためのファイルです。本番へ配置するファイルではありません。

- 取得元: https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css
- 取得日: 2026-10-30
- SHA-256: `3c8f27e6009ccfd710a905e6dcf12d0ee3c6f2ac7da05b0572d3e0d12e736fc8`
- MITライセンス。著作権表示・ライセンス案内はファイル冒頭に保持しています。

## メニューの開閉試験

隔離環境では [Bootstrap 5.3.3 の配布用 JavaScript](https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js) をローカルから読み込みます。MITライセンスの表示は先頭に保持しています。SHA-256 は 0833b2e9c3a26c258476c46266e6877fc75218625162e0460be9a3a098a61c6c です。
