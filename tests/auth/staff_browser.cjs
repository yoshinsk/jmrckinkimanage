// Path: tests/auth/staff_browser.cjs
// 機能: 隔離HTTPSの架空アカウントで権限管理と招待リンクのスマートフォン表示を検証する。
'use strict';
const {chromium,webkit,devices}=require('playwright');
const assert=require('node:assert/strict');
const origin='https://web', cases=[];
async function verify(engine,device) {
  const browser=await engine.launch();
  try {
    const ctx=await browser.newContext({...devices[device],ignoreHTTPSErrors:true,locale:'ja-JP'});
    await ctx.route('**/*',route=>new URL(route.request().url()).origin===origin?route.continue():route.abort());
    const p=await ctx.newPage();
    p.setDefaultTimeout(9000);
    const check=(label,ok)=>{assert.ok(ok,label); cases.push({case:device+' '+label,result:'PASS'});};
    const fits=()=>p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1);
    await p.goto(origin+'/manage/staff-invite.php#'+'a'.repeat(64));
    check('招待値をURLから除去',p.url()===origin+'/manage/staff-invite.php' && await p.locator('[name=token]').inputValue()==='a'.repeat(64));
    check('車両やライセンス欄は不要',await p.locator('input:visible').count()===2 && await fits());
    await p.goto(origin+'/manage/');
    await p.getByLabel('メールアドレス').fill('u7@example.invalid');
    await p.getByLabel('パスワード').fill('lab-password-only');
    await Promise.all([p.waitForURL(origin+'/manage/'),p.getByRole('button',{name:'サインイン',exact:true}).tap()]);
    await p.locator('a[href="/manage/staff-roles.php"]').tap();
    await p.getByRole('heading',{name:'ユーザー・権限管理',exact:true}).waitFor();
    check('管理画面の横幅',await fits());
    const search=async email=>{
      await p.locator('input[name=email]:visible').fill(email);
      await Promise.all([p.waitForNavigation(),p.getByRole('button',{name:'検索する'}).tap()]);
    };
    await search('u1@example.invalid');
    check('既存アカウントは登録申請',await p.getByRole('button',{name:'登録を申請する'}).count()===1 && await fits());
    await search('new-staff@example.invalid');
    check('未登録者は招待先を再確認',await p.locator('[name=confirm_email]').isVisible() && await fits());
    await search('u7@example.invalid');
    check('自分の解除ボタンなし',await p.locator('input[value=revoke]').count()===0);
  } finally { await browser.close(); }
}
(async()=>{
  await verify(chromium,'Pixel 7');
  await verify(webkit,'iPhone 13');
  process.stdout.write(JSON.stringify({cases}));
})().catch(e=>{console.error(e.message);process.exit(1);});
