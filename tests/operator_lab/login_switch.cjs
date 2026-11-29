// Path: tests/operator_lab/login_switch.cjs
// 機能: 1タブのままサインアウト直後に役を交代する回帰試験。申請・請求・入金・初期化は行わない。
'use strict';
const {chromium,webkit,devices}=require('playwright'),fs=require('node:fs'),assert=require('node:assert/strict');
const input=JSON.parse(fs.readFileSync(0,'utf8')),origin='https://portal-test.gymkinki.com',cases=[];
assert.equal(input.url,origin+'/');let businessPosts=0,blocked=0,productionAttempts=0;
const check=(label,value)=>{assert.ok(value,label);cases.push(label);};
(async()=>{
 for(const [name,engine,device] of [['chromium',chromium,'Pixel 7'],['webkit',webkit,'iPhone 13']]){
  const browser=await engine.launch({headless:true});
  try{
   const context=await browser.newContext({...devices[device],httpCredentials:{username:input.gate_user,password:input.gate_password,origin},extraHTTPHeaders:{Authorization:'Basic '+Buffer.from(input.gate_user+':'+input.gate_password).toString('base64')}});
   await context.route('**/*',route=>{
    const r=route.request(),u=new URL(r.url());
    if(u.origin!==origin){if(r.url()==='https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css')return route.fulfill({path:'/lab/bootstrap.css',contentType:'text/css'});if(u.hostname==='gymkinki.com')productionAttempts++;blocked++;return route.abort();}
    if(r.method()==='POST'&&!['/entry/login.php','/manage/logout.php'].includes(u.pathname)){businessPosts++;return route.abort();}return route.continue();
   });
   const page=await context.newPage();await page.goto(origin+'/entry/login.php');
   for(const role of ['club','office','finance','club','office']){
    check(name+' ログインの戻り先 '+role,await page.locator('input[name=app]').inputValue()==='manage'&&await page.locator('input[name=return_key]').inputValue()==='dashboard');
    await page.getByLabel('メールアドレス').fill(input.accounts[role].email);await page.getByLabel('パスワード').fill(input.accounts[role].password);
    await Promise.all([page.waitForURL(origin+'/manage/'),page.getByRole('button',{name:'サインイン',exact:true}).click()]);
    check(name+' 役の交代 '+role,await page.locator('.account-email').innerText()===input.accounts[role].email);
    const response=await page.goto(origin+'/manage/club-register.php');check(name+' 申請画面を閲覧 '+role,response.status()===200);
    await page.goto(origin+'/manage/'); // サインアウトボタンはマイページにある。次のログイン前には移動しない。
    await Promise.all([page.waitForURL('**/entry/login.php**'),page.getByRole('button',{name:'サインアウト',exact:true}).click()]);
    check(name+' サインアウト直後も同じ1タブ '+role,context.pages().length===1&&await page.getByRole('button',{name:'サインイン',exact:true}).count()===1);
    // 次の役ではgotoしない。ログアウト直後の画面から入力することが回帰条件。
   }
   check(name+' 一般の公開は引き続き禁止',(await context.request.get(origin+'/manage/staff-roles.php')).status()===404);
   await context.close();
  }finally{await browser.close();}
 }
 assert.equal(businessPosts,0);assert.equal(productionAttempts,0);input.accounts={};
 process.stdout.write(JSON.stringify({status:'PASS',cases,business_posts:businessPosts,production_requests:productionAttempts,external_requests_blocked:blocked}));
})().catch(e=>{input.accounts={};process.stderr.write(JSON.stringify({status:'FAIL',error:e.name,last_case:cases.at(-1)}));process.exit(1);});
