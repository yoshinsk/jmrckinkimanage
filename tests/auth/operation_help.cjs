// Path: tests/auth/operation_help.cjs
// 機能: 外部通信を遮断し、操作説明のキーボード・タップ・フォーム送信を画面幅ごとに検証する。
'use strict';
const {chromium,webkit} = require('playwright');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const assets = path.resolve(__dirname, '../../public/manage/assets');
const host = 'https://help.example.invalid';
const form = `<form class="office-form">
  <label class="office-field">役職<select name="role"><option>事務局</option></select></label>
  <label class="office-field">任期の最終日<input type="date" name="last_day" aria-describedby="hint"><span id="hint">任意</span></label>
  <label class="office-field office-wide">申請理由<input name="reason"></label>
  <div class="office-submit"><button class="office-button">招待メールを送る</button>
  <button class="office-button" disabled>登録を承認する</button></div>
</form>`;

// 実際のCSSとJSだけをローカルから読み込む。すべてのリクエストはこのブラウザー内で完結する。
async function check(browser, width) {
  const ctx = await browser.newContext({viewport:{width,height:750},hasTouch:true,locale:'ja-JP'});
  try {
    const page = await ctx.newPage();
    page.setDefaultTimeout(4000);
    await page.route('**/*', route => {
      const url = new URL(route.request().url());
      if (url.origin !== host) return route.abort();
      const file = path.basename(url.pathname);
      if (['office.css','dashboard.css','operation-help.css','operation-help.js'].includes(file)) {
        return route.fulfill({path:path.join(assets,file)});
      }
      const body = file === 'staff-roles.php' ? form : '<a class="office-button" href="/manage/">サインインする</a>';
      return route.fulfill({contentType:'text/html', body:`<!doctype html><html lang="ja">
        <meta charset="utf-8"><link rel="stylesheet" href="dashboard.css">
        <link rel="stylesheet" href="office.css"><link rel="stylesheet" href="operation-help.css">
        <script src="operation-help.js" defer></script>
        <main class="portal-container office-page"><h1>担当者の登録</h1>${body}</main></html>`});
    });
    await page.goto(host+'/staff-roles.php');
    await page.evaluate(()=>{
      window.posts=0;
      document.addEventListener('submit',e=>{e.preventDefault();window.posts++;});
    });
    const tip = page.locator('.operation-tip:visible');
    assert.equal(await page.locator('button.operation-help').count(),5);
    await page.keyboard.press('Tab');
    assert.match(await tip.innerText(),/運営委員/);
    await page.keyboard.press('Escape');
    assert.equal(await tip.count(),0);
    assert.match(await page.locator('[name=last_day]').getAttribute('aria-describedby'),/^hint operation-tip-/);
    await page.locator('[name=reason]').fill('担当者の交代');
    const send = page.locator('button.office-button').first();
    await send.hover();
    await tip.waitFor();
    assert.match(await tip.innerText(),/24時間/);
    await page.keyboard.press('Escape');
    // 無効な操作も説明は読める。説明を表示するボタンは送信しない。
    for (const button of await page.locator('button.operation-help').all()) {
      await button.tap();
      await tip.waitFor();
      const box=await tip.boundingBox();
      assert.ok(box.x>=0 && box.y>=0 && box.width+box.x<=width+1 && box.y+box.height<=751);
      await button.tap();
      assert.equal(await tip.count(),0);
    }
    assert.equal(await page.evaluate(()=>window.posts),0);
    assert.equal(await page.locator('[name=reason]').inputValue(),'担当者の交代');
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
    await send.click();
    assert.equal(await page.evaluate(()=>window.posts),1);
    await page.goto(host+'/staff-invite.php');
    await page.locator('.operation-help').tap();
    assert.match(await tip.innerText(),/パスワード/);
    assert.equal(page.url(),host+'/staff-invite.php');
    console.log('PASS',width);
  } finally { await ctx.close(); }
}
(async()=>{
  const engine=process.argv.includes('--webkit') ? webkit : chromium;
  const browser=await engine.launch();
  try { for(const width of [320,390,1280]) await check(browser,width); }
  finally { await browser.close(); }
})().catch(e=>{console.error(e);process.exitCode=1;});
