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
    // 招待の説明を読んでも、フォームが送信されたり招待値が表示されたりしない。
    const tip=p.locator('.operation-tip:visible');
    const helpFor=selector=>p.locator(selector).locator('xpath=ancestor::*[contains(@class,"operation-pair")][1]').locator('button.operation-help');
    await helpFor('[name=password]').tap();
    check('招待の文字数と送信の防止',await tip.count()===1 && (await tip.innerText()).includes('12～72') && await p.locator('form button.office-button').isEnabled());
    await p.keyboard.press('Escape');
    check('説明を閉じる',await tip.count()===0 && await fits());
    await p.goto(origin+'/manage/');
    await p.getByLabel('メールアドレス').fill('u7@example.invalid');
    await p.getByLabel('パスワード').fill('lab-password-only');
    await Promise.all([p.waitForURL(origin+'/manage/'),p.getByRole('button',{name:'サインイン',exact:true}).tap()]);
    // 連絡先へはページ内移動だけ。メールアプリを起動せず、宛先と件名を検査する。
    await p.locator('a[href="#portal-contact"]').tap();
    const contact=p.locator('#portal-contact');
    const mail=contact.locator('a[href^="mailto:"]');
    const recipient=new URL(await mail.getAttribute('href'));
    check('事務局の問い合わせ先と件名',p.url().endsWith('#portal-contact') && recipient.pathname===await mail.innerText()
      && recipient.searchParams.get('subject')==='JMRC近畿ポータルへのお問い合わせ' && !recipient.searchParams.has('body'));
    check('連絡先のタップ領域と横幅',await fits() && await mail.evaluate(a=>a.getBoundingClientRect().height>=44));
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
    const send=p.getByRole('button',{name:'招待メールを送る',exact:true});
    const before=p.url();
    await helpFor('[name=confirm_email]').tap();
    check('宛先の再入力', (await tip.innerText()).includes('もう一度'));
    await send.locator('..').locator('button.operation-help').tap();
    check('招待前に期限と次の手順を読める',p.url()===before && await tip.count()===1 && (await tip.innerText()).includes('24時間'));
    check('説明が画面内に収まる', await tip.evaluate(t=>{const r=t.getBoundingClientRect();return r.left>=0 && r.right<=innerWidth+1 && r.bottom<=innerHeight+1 && r.top>=0;}));
    await p.locator('h1').tap();
    check('説明の外を押すと閉じる',await tip.count()===0 && await fits());
    await search('u7@example.invalid');
    check('自分の解除ボタンなし',await p.locator('input[value=revoke]').count()===0);
    // 各画面のボタンと入力欄に説明があり、横スクロールせずに開けることを確認する。
    for(const path of ['','club-register.php','club-finance.php','profile-correct.php','bank-settings.php',
        'preparation.php','preparation.php?section=member_opening','memberships.php','licenses.php','editor.php','billing.php','bank.php',
        'insurance.php','license-export.php','review.php?screen=clubs','accounting-review.php',
        'accounting-review.php?section=income','information-preview.php?section=information']) {
      const response=await p.goto(origin+'/manage/'+path);
      const missing=await p.evaluate(()=>[...document.querySelectorAll(
          'input:not([type=hidden]),select,textarea,button:not(.operation-help),a.office-button,a.menu-link'
        )].filter(t=>t.offsetWidth && !t.closest('.operation-pair') && !t.closest('.office-field')?.querySelector('.operation-help'))
          .map(t=>t.name||t.textContent.trim().slice(0,32)));
      check(path+' 説明と画面幅 '+missing.join('、'),response.ok() && !missing.length && await fits());
      if(path.includes('review.php')) {
        const trigger=p.locator('button[popovertarget]:visible').last();
        await trigger.tap();
        check(path+' スクリプトなしで説明を表示',await p.locator('[popover]:popover-open').count()===1);
        await p.keyboard.press('Escape');
      }
    }
  } finally { await browser.close(); }
}
(async()=>{
  await verify(chromium,'Pixel 7');
  await verify(webkit,'iPhone 13');
  process.stdout.write(JSON.stringify({cases}));
})().catch(e=>{console.error(e.message);process.exit(1);});
