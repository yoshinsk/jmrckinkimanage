// Path: tests/auth/entry_help.cjs
// 機能: 隔離HTTPSの既存3画面で説明の表示、登録区分、入力やタップの副作用を検査する。
'use strict';
const {chromium, webkit, devices} = require('playwright');
const assert = require('node:assert/strict');
const origin = 'https://web';

async function verify(engine, device) {
  const browser = await engine.launch();
  try {
    const context = await browser.newContext({...devices[device], ignoreHTTPSErrors:true, locale:'ja-JP'});
    const errors = [], counts = {};
    // 外部通信と送信を遮断する。メニューの開閉には本番と同じBootstrapをローカルから返す。
    await context.route('**/*', route => {
      const req = route.request(), url = new URL(req.url());
      if (req.method() !== 'GET') {
        errors.push(req.method());
        return route.abort();
      }
      if (url.href === 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css')
        return route.fulfill({path:'/lab/vendor/bootstrap-5.3.3.min.css',contentType:'text/css'});
      if (url.href === 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js')
        return route.fulfill({contentType:'text/javascript',path:'/lab/vendor/bootstrap-5.3.3.bundle.min.js'});
      return url.origin === origin ? route.continue() : route.abort();
    });
    const page = await context.newPage();
    page.on('pageerror', e => errors.push(e.message));
    page.setDefaultTimeout(6500);
    for (const name of ['login','clubregist','regist']) {
      const response = await page.goto(origin+'/entry/'+name+'.php');
      assert.equal(response.status(),200,name);
      // 小画面のメニューを実際に開き、本文の登録案内とは独立に数える。
      const toggle=page.locator('.navbar-toggler'),nav=page.locator('#mainNav');
      await toggle.tap();
      await page.locator('#mainNav.show').waitFor();
      const registration=nav.getByRole('link',{name:'エントラント登録',exact:true});
      assert.equal(await registration.count(),1,name);
      const back=nav.getByRole('link',{name:'ポータルへ戻る',exact:true});
      assert(await back.isVisible() && await back.getAttribute('href')==='/manage/');
      if(name==='clubregist')assert.equal(await page.getByRole('link',{name:'JMRC近畿ホームページ'}).getAttribute('href'),'http://jmrc-kinki.net/');
      assert.equal(await registration.getAttribute('href'),'/entry/regist.php');
      assert(await nav.locator('a[href="/practice/"]').first().isVisible());
      assert(await nav.getByRole('link',{name:'サインイン',exact:true}).isVisible());
      assert(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth));
      await toggle.tap();
      await nav.waitFor({state:'hidden'});
      if(name==='login')assert(await page.locator('.container.py-4 a[href="/entry/regist.php"]').isVisible());
      const form = page.locator('.container.py-4 form');
      assert.equal(await form.getAttribute('method'),'post');
      if (name !== 'login') {
        assert.equal(await form.getAttribute('action'),'register_handler.php');
        assert.equal(await form.locator('[name=role]').inputValue(),name==='regist'?'ENTRANT':'CLUB');
      }
      if (name === 'clubregist') {
        assert.equal(await form.locator('[name^="bank_"]').count(),0);
        assert(await form.getByText(/銀行口座の登録は不要/).isVisible());
      }
      if (name === 'regist') {
        await page.selectOption('#personal_membership','今回入会');
        await page.locator('#jmrc_join_member').check();
        assert(await page.locator('#beneficiary_area').isVisible());
      }
      // すべての説明ボタンがフォームの値と送信回数を変えないことを確認する。
      const snapshot = () => form.evaluate(f => JSON.stringify([...new FormData(f)]));
      const initial = await snapshot();
      const missing = await page.evaluate(() => {
        window.sent = 0;
        document.addEventListener('submit',e=>{window.sent++;e.preventDefault();},true);
        return [...document.querySelectorAll('.container.py-4 :is(form input:not([type=hidden]),form select,button.btn,a[href^="/entry/"])')]
          .filter(el=>!document.getElementById(el.getAttribute('aria-describedby'))?.textContent)
          .map(el=>el.name || el.id || el.textContent.trim());
      });
      assert.deepEqual(missing,[],name+' missing '+missing.join(','));
      counts[name] = await page.locator('.operation-help').count();
      assert(counts[name] >= {login:7,clubregist:14,regist:40}[name]);
      for (const width of [320,390,844,1280]) {
        await page.setViewportSize({width,height:width===844?390:844});
        const status = await page.evaluate(() => {
          if (document.documentElement.scrollWidth > innerWidth+1) return 'overflow';
          for (const button of document.querySelectorAll('.operation-help')) {
            if (!button.offsetWidth) continue;
            if (button.type !== 'button' || button.closest('label')) return 'unsafe button';
            // Bootstrapの滑らかなスクロールが終わる前に画面外の項目を押さない。
            button.scrollIntoView({block:'center',behavior:'instant'});
            button.click();
            const tip = document.getElementById(button.getAttribute('aria-controls'));
            const r = tip.getBoundingClientRect();
            if (r.width===0 || r.left < -1 || r.right>innerWidth+1 || r.top < -1 || r.bottom>innerHeight+1) return tip.textContent;
            button.click();
            if (!tip.hidden) return 'close';
          }
          return 'ok';
        });
        assert.equal(status,'ok',device+' '+name+' '+width+' '+status);
      }
      await page.setViewportSize(devices[device].viewport);
      const tip = page.locator('.operation-tip:visible');
      const help = async control => page.locator('[aria-controls="'+await control.getAttribute('aria-describedby')+'"]');
      const target = page.locator(name==='login'?'a[href="/entry/clubregist.php"]':name==='regist'?'#agree_privacy':'#togglePassword');
      await (await help(target)).tap();
      assert(await tip.isVisible());
      await page.keyboard.press('Escape');
      assert.equal(await tip.count(),0);
      await (await help(form.locator('button.btn'))).tap();
      assert(await tip.isVisible());
      await page.locator('h1').tap();
      assert.equal(await tip.count(),0);
      assert.equal(await snapshot(),initial);
      assert.equal(await page.evaluate(()=>window.sent),0);
      if (name!=='login') {
        await page.locator('#togglePassword').check();
        assert.equal(await page.locator('#inputPassword').getAttribute('type'),'text');
        await page.locator('#togglePassword').uncheck();
        assert.equal(await page.locator('#inputPassword').getAttribute('type'),'password');
        await form.locator('button.btn').tap();
        assert(await form.locator('.is-invalid').count()>0);
      }
      assert.deepEqual(errors,[]);
    }
    return counts;
  } finally { await browser.close(); }
}

(async()=>{
  const pixel = await verify(chromium,'Pixel 7');
  const iphone = await verify(webkit,'iPhone 13');
  assert.deepEqual(pixel,iphone);
  console.log(JSON.stringify({pixel,iphone}));
})().catch(error=>{console.error(error);process.exitCode=1;});
