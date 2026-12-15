// Path: tests/operator_lab/identity_browser.cjs
// 機能: 内部隔離環境または専用検証HTTPSだけで、入力補助・別内部ID・6桁拒否・権限境界を実ブラウザー検証する。
'use strict';
const {chromium,webkit,devices}=require('playwright'),fs=require('node:fs'),assert=require('node:assert/strict');
const access=JSON.parse(fs.readFileSync(0,'utf8')),origin='https://portal-test.gymkinki.com',cases=[];
assert.equal(access.url,origin+'/');assert.ok(['chromium','webkit'].includes(process.env.LAB_ENGINE));
function check(name,ok){assert.ok(ok,name);cases.push({case:name,result:'PASS'});}
(async()=>{
 const engine=process.env.LAB_ENGINE,b=await ({chromium,webkit}[engine]).launch({headless:true});let posts=0;const ids={};
 try{
  const c=await b.newContext({...devices[engine==='chromium'?'Pixel 7':'iPhone 13'],ignoreHTTPSErrors:true,locale:'ja-JP',timezoneId:'Asia/Tokyo',httpCredentials:{username:access.gate_user,password:access.gate_password,origin},extraHTTPHeaders:{Authorization:'Basic '+Buffer.from(access.gate_user+':'+access.gate_password).toString('base64')}});
  await c.route('**/*',route=>{const u=new URL(route.request().url());if(u.origin===origin)return route.continue();if(u.href==='https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css')return route.fulfill({path:'/lab/bootstrap.css',contentType:'text/css'});return route.abort();});
  const p=await c.newPage();p.on('request',r=>{if(r.method()==='POST'){assert.equal(new URL(r.url()).origin,origin);posts++;}});
  const click=async name=>{await Promise.all([p.waitForNavigation(),p.getByRole('button',{name,exact:true}).click()]);};
  const login=async role=>{
   await p.goto(origin+'/manage/');const logout=p.locator('form[action="/manage/logout.php"] button');if(await logout.count())await Promise.all([p.waitForNavigation(),logout.click()]);
   await p.goto(origin+'/entry/login.php');await p.locator('input[name=email]').fill(access.accounts[role].email);await p.locator('input[name=password]').fill(access.accounts[role].password);await Promise.all([p.waitForNavigation(),p.locator('button[type=submit]').click()]);
   check('サインイン '+role,p.url().startsWith(origin+'/manage/'));
  };
  const number=access.number,guide=origin+'/identity-practice.php?number='+number;
  const read=async id=>(await (await c.request.get(origin+'/manage/club-register.php?format=json&id='+id)).json()).record;
  await login('club');await p.goto(guide);
  check('案内と3件の準備ボタン',await p.getByRole('heading',{name:'同じJAF番号の登録を試す',exact:true}).count()===1&&await p.locator('form[action="/manage/club-register.php"]').count()===3);
  await p.locator('#practice-number').fill(number.replace(/[0-9]/g,v=>String.fromCharCode(v.charCodeAt(0)+0xFEE0)));await p.locator('#practice-number').blur();check('全角数字は半角へ自動整形',await p.locator('#practice-number').inputValue()===number);
  check('配列の練習番号を拒否',(await c.request.get(origin+'/identity-practice.php?number%5B%5D=99963')).status()===422);
  check('不正な練習番号を拒否',(await c.request.get(origin+'/identity-practice.php?number=1234X')).status()===422);
  for(const key of ['A','B','C']){
   const before=await (await c.request.get(origin+'/manage/club-register.php?format=json')).json();
   await p.goto(guide);await click(key+'の入力済みフォームを開く');
   check(key+'は未提出の新規入力例',await p.locator('#club-jaf_number').inputValue()===number&&await p.locator('#club-registration_kind').inputValue()==='new'&&await p.locator('#club-candidate_ref').inputValue()==='');
   check(key+'のローマ数字を保持',(await p.locator('#club-club_short').inputValue()).includes(key==='B'?'Ⅲ':'Ⅰ'));
   const mine=await (await c.request.get(origin+'/manage/club-register.php?format=json')).json();check(key+'の準備だけでは申請を増やさない',JSON.stringify(mine.applications)===JSON.stringify(before.applications));
   await p.locator('[name=jaf_confirmed]').check();await click('申請を提出する');ids[key]=Number(new URL(p.url()).searchParams.get('id'));check(key+'の提出',ids[key]>0&&(await read(ids[key])).review_state==='submitted');
  }
  await login('other');check('他のクラブ役は申請を読めない',(await c.request.get(origin+'/manage/club-register.php?format=json&id='+ids.A)).status()===403);
  await login('finance');await p.goto(guide);check('財務役に申請準備ボタンを出さない',await p.locator('form[action="/manage/club-register.php"]').count()===0);
  await p.goto(origin+'/manage/');const csrf=await p.locator('input[name=_csrf]').first().inputValue();
  check('財務役の照合POSTを拒否',(await c.request.post(origin+'/manage/club-register.php?format=json',{form:{_csrf:csrf,action:'link',id:String(ids.A),row_version:'1',fixed_code:number,checked:'1'}})).status()===403);
  await login('office');
  for(const key of ['A','B','C']){
   await p.goto(origin+'/manage/club-register.php?id='+ids[key]);await p.locator('#target-ref').selectOption('');await p.locator('#fixed-code').fill(number);await p.locator('input[name=checked]').check();
   const response=await Promise.all([p.waitForNavigation(),p.getByRole('button',{name:'照合結果を年度登録へ接続する',exact:true}).click()]);
   if(key==='C')check('Cは6桁重複で停止',response[0].status()===409&&(await p.locator('body').innerText()).includes('6桁クラブコードは登録済み'));
   else check(key+'を年度へ接続',(await read(ids[key])).club_year_id>0);
  }
  const a=await read(ids.A),bb=await read(ids.B),cc=await read(ids.C);
  check('AとBは異なる年度クラブID',a.club_year_id!==bb.club_year_id);
  check('Cは保存済みの確認待ちを維持',cc.review_state==='submitted'&&cc.club_year_id===null&&Number(cc.row_version)===1);
  await p.goto(guide);const result=p.locator('#identity-results'),linked=await result.locator('.identity-linked').allInnerTexts();
  check('利用者が2クラブの6桁と内部IDを確認できる',linked.length===2&&linked.some(x=>x.includes('1'+number))&&linked.some(x=>x.includes('2'+number))&&new Set(linked.map(x=>x.match(/内部ID：\s*(\d+)/)?.[1])).size===2);
  check('Cの確認待ちが案内にも表示される',(await result.innerText()).includes('練習CⅠ')&&(await result.innerText()).includes('事務局の確認待ち'));
  check('スマートフォンで横はみ出しなし',await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
  await p.screenshot({path:'/artifacts/'+engine+'-identity.png',fullPage:true});await c.close();
  process.stdout.write(JSON.stringify({status:'PASS',engine,cases,lab_business_posts:posts,production_business_posts:0,number,intake_ids:ids}));
 }finally{await b.close();}
})().catch(e=>{process.stderr.write(JSON.stringify({status:'FAIL',lastPassed:cases.at(-1)?.case,error:e.message}));process.exit(1);});
