// Path: tests/license/domain_migration_browser.cjs
// 機能: internalネットワークの新旧ホストをスマートフォン相当のChromium/WebKitで検証。実データ・実ドメインへ接続しない。
'use strict';
const {chromium,webkit,devices}=require('playwright'),assert=require('node:assert/strict');
const phase=process.argv[2]||'new',cases=[];
const check=(name,value)=>{assert.ok(value,name);cases.push({case:name,result:'PASS'});};
(async()=>{
 for(const [engine,name,device] of [[chromium,'Chromium','Pixel 7'],[webkit,'WebKit','iPhone 13']]){
  const browser=await engine.launch({headless:true});
  try{
   const context=await browser.newContext({...devices[device],locale:'ja-JP',timezoneId:'Asia/Tokyo',ignoreHTTPSErrors:true});let qrPosted=null;
   await context.route('**/*',route=>{
    const request=route.request(),url=new URL(request.url());
    if(url.href==='https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css')return route.fulfill({path:__dirname+'/vendor/bootstrap-5.3.3.min.css',contentType:'text/css'});
    if(!['jmrc-kinki.com','gymkinki.com'].includes(url.hostname))return route.abort();
    if(phase==='redirect'&&url.hostname==='jmrc-kinki.com'&&url.pathname==='/manage/card-verify.php'&&request.method()==='POST'){
     qrPosted=new URLSearchParams(request.postData()).get('token');return route.fulfill({contentType:'application/json',body:'{"active":false}'});
    }
    if(!['GET','HEAD'].includes(request.method())&&!['/entry/login.php','/manage/logout.php'].includes(url.pathname))return route.abort();
    return route.continue();
   });
   const page=await context.newPage();
   if(phase==='new'){
    await page.goto('https://jmrc-kinki.com/manage/');
    check(name+' 新ホストのログイン画面',new URL(page.url()).hostname==='jmrc-kinki.com'&&new URL(page.url()).pathname==='/entry/login.php');
    await page.getByLabel('メールアドレス').fill('u3@example.invalid');await page.getByLabel('パスワード').fill('lab-password-only');
    await Promise.all([page.waitForURL('https://jmrc-kinki.com/manage/'),page.getByRole('button',{name:'サインイン',exact:true}).tap()]);
    check(name+' 既存パスワードでマイページ',new URL(page.url()).pathname==='/manage/');
    await page.goto('https://jmrc-kinki.com/manage/club-register.php');
    check(name+' 新規と更新の状況説明',await page.getByRole('heading',{name:'登録方法ごとの受付状況'}).isVisible());
    check(name+' スマートフォンで横はみ出しなし',await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
    const oldPage=await context.newPage();await oldPage.goto('https://gymkinki.com/manage/');
    check(name+' 旧Cookieと新Cookieを分離',new URL(oldPage.url()).pathname==='/entry/login.php');
    await page.goto('https://jmrc-kinki.com/manage/');
    await Promise.all([page.waitForURL('https://jmrc-kinki.com/entry/login.php'),page.getByRole('button',{name:'サインアウト',exact:true}).tap()]);
    await page.goto('https://jmrc-kinki.com/manage/');check(name+' サインアウト後は再認証',new URL(page.url()).pathname==='/entry/login.php');
   }else if(phase==='redirect'){
    await Promise.all([page.waitForResponse(r=>new URL(r.url()).pathname==='/manage/card-verify.php'),page.goto('https://gymkinki.com/manage/card-check.php#fixture-fragment')]);
    check(name+' 旧QRの断片を新ホストの照会に渡す',qrPosted==='fixture-fragment'&&page.url()==='https://jmrc-kinki.com/manage/card-check.php');
   }else{throw new Error('Unknown lab phase');}
   await context.close();
  }finally{await browser.close();}
 }
 process.stdout.write(JSON.stringify({status:'PASS',phase,cases,fixture_only:true})+'\n');
})().catch(error=>{console.error(error.message);process.exitCode=1;});
