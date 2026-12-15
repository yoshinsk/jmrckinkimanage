// Path: public/manage/assets/staff-invite.js
// 機能: 招待値をブラウザーの履歴から除き、登録時のPOSTだけに渡す。
'use strict';
(() => {
  const token=location.hash.slice(1);
  history.replaceState(null,'',location.pathname);
  if (!/^[a-f0-9]{64}$/.test(token)) return;
  const form=document.querySelector('form');
  form.elements.token.value=token;
  document.getElementById('invite-note').textContent='招待を受け取ったメールアドレスでサインインできます。パスワードは半角英数字なら12～72文字です。';
  form.querySelector('button').disabled=false;
  const {password,password_confirm:confirm}=form.elements;
  form.addEventListener('input',()=>{
    password.setCustomValidity(new TextEncoder().encode(password.value).length>72?'72バイト以内にしてください。':'');
    confirm.setCustomValidity(password.value===confirm.value?'':'パスワードが一致しません。');
  });
})();
