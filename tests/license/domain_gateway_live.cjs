// Path: tests/license/domain_gateway_live.cjs
// 機能: 実在する既存アカウントの新URLでの認証と読取だけを検証する。資格情報・本文・Cookie値を出力せず、業務POSTは遮断する。
'use strict';
const {chromium,webkit,devices}=require('playwright'),assert=require('node:assert/strict'),fs=require('node:fs');
const accounts=JSON.parse(fs.readFileSync(0,'utf8')),cases=[];let blocked=0,authPosts=0;
const check=(name,value)=>{assert.ok(value,name);cases.push({case:name,result:'PASS'});};
(async()=>{
 for(const [engine,name,device] of [[chromium,'Chromium','Pixel 7'],[webkit,'WebKit','iPhone 13']]){
  const browser=await engine.launch({headless:true});
  try{
   for(const account of accounts){
    const context=await browser.newContext({...devices[device],locale:'ja-JP',timezoneId:'Asia/Tokyo'});
    await context.route('**/*',route=>{
     const request=route.request(),url=new URL(request.url());
     if(url.href==='https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css')return route.fulfill({path:'/lab/vendor/bootstrap-5.3.3.min.css',contentType:'text/css'});
     if(!['gymkinki.com','jmrc-kinki.com'].includes(url.hostname))return route.abort();
     if(!['GET','HEAD'].includes(request.method())){
      if(request.method()!=='POST'||url.hostname!=='jmrc-kinki.com'||!['/entry/login.php','/manage/logout.php'].includes(url.pathname)){blocked++;return route.abort();}
      authPosts++;
     }
     return route.continue();
    });
    const page=await context.newPage(),prefix=name+' '+account.role;
    await page.goto('https://jmrc-kinki.com/manage/');check(prefix+' 新URLの認証画面',new URL(page.url()).hostname==='jmrc-kinki.com'&&new URL(page.url()).pathname==='/entry/login.php');
    await page.getByLabel('メールアドレス').fill(account.email);await page.getByLabel('パスワード').fill(account.password);
    await Promise.all([page.waitForURL('https://jmrc-kinki.com/manage/'),page.getByRole('button',{name:'サインイン',exact:true}).tap()]);
    check(prefix+' 既存アカウントで同じ本人のマイページ',await page.locator('.account-email').innerText()===account.email);
    check(prefix+' 旧ホームページへの案内',await page.getByRole('link',{name:'JMRC近畿ホームページ',exact:true}).getAttribute('href')==='https://gymkinki.wixsite.com/mysite');
    check(prefix+' スマートフォンで横はみ出しなし',await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
    const cookie=(await context.cookies('https://jmrc-kinki.com')).find(c=>c.name==='PHPSESSID');check(prefix+' Secure・HttpOnly・ホスト限定Cookie',cookie&&cookie.secure&&cookie.httpOnly&&cookie.domain==='jmrc-kinki.com');
    const flags=await context.request.get('https://jmrc-kinki.com/manage/club-register.php?format=json');check(prefix+' クラブの両受付は保留',flags.status()===200&&Object.values((await flags.json()).open_by_kind).every(v=>v===false));
    const prep=await context.request.get('https://jmrc-kinki.com/manage/preparation.php?section=club_opening&format=json');check(prefix+' 事務局とエントラントの権限を区別',prep.status()===(account.role==='office'?200:403));
    if(account.role==='office'){const data=(await prep.json()).data;check(prefix+' 正本と受付設定を維持',data.source_mode==='shadow'&&!data.intake_enabled&&!data.new_submission_open&&!data.renewal_submission_open);}
    await page.goto('https://jmrc-kinki.com/entry/');
    const practice=page.locator('a[href="/practice/"]'),forum=page.locator('a[href="/entry/forum_new/"]');check(prefix+' PC・モバイルの練習会リンクが同一ホスト',await practice.count()===2);check(prefix+' PC・モバイルのフォーラムリンクが同一ホスト',await forum.count()===2);
    for(const path of ['/practice/','/entry/forum_new/','/entry/forum/']){const response=await page.goto('https://jmrc-kinki.com'+path);check(prefix+' ログイン後の既存ページ '+path,response.status()===200&&new URL(page.url()).hostname==='jmrc-kinki.com');}
    const old=await context.newPage();await old.goto('https://gymkinki.com/manage/');check(prefix+' 旧Cookieを新側へ転用しない',new URL(old.url()).hostname==='gymkinki.com'&&new URL(old.url()).pathname==='/entry/login.php');await old.close();
    await page.goto('https://jmrc-kinki.com/manage/');
    await Promise.all([page.waitForURL('https://jmrc-kinki.com/entry/login.php'),page.getByRole('button',{name:'サインアウト',exact:true}).tap()]);
    await page.goto('https://jmrc-kinki.com/manage/');check(prefix+' 共通サインアウト後は再認証',new URL(page.url()).pathname==='/entry/login.php');
    await context.close();
   }
  }finally{await browser.close();}
 }
 process.stdout.write(JSON.stringify({status:'PASS',cases,engines:['Chromium','WebKit'],devices:['Pixel 7','iPhone 13'],tls_verification:true,business_posts_executed:0,business_posts_blocked:blocked,authentication_posts:authPosts,real_business_records_created:0})+'\n');
})().catch(()=>{console.error('Live authentication/read-only validation failed; details withheld.');process.exitCode=1;}).finally(()=>{for(const a of accounts){a.password='';}});
