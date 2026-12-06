// Path: tests/operator_lab/finance_browser.cjs
// 機能: 3万円・5万円の架空状態をDBなしで描画し、残額・次操作・入力例をスマートフォン幅で検証する。
'use strict';
const {chromium,webkit,devices}=require('playwright'),fs=require('node:fs'),assert=require('node:assert/strict');
const data=JSON.parse(fs.readFileSync('/artifacts/unit.json','utf8')),cases=[];
const css=['/source/public/manage/assets/dashboard.css','/source/public/manage/assets/office.css','/source/scripts/operator_lab/lab.css'].map(p=>fs.readFileSync(p,'utf8')).join('\n');
const check=(label,ok)=>{assert.ok(ok,label);cases.push(label);};
(async()=>{
 for(const [name,engine,device] of [['chromium',chromium,'Pixel 7'],['webkit',webkit,'iPhone 13']]){
  const b=await engine.launch({headless:true});try{
   const c=await b.newContext({...devices[device],javaScriptEnabled:false}),p=await c.newPage();
   for(const f of data.fixtures){
    await p.setContent(f.html.replace('</head>','<style>'+css+'</style></head>'));
    const text=await p.locator('.operator-lab-next').innerText();
    check(name+' 残額 '+f.total+'/'+f.paid,text.includes(f.balance.toLocaleString('en-US')+'円'));
    if(f.balance>0){check(name+' 取引番号 '+f.total+'/'+f.paid,await p.locator('#reference').inputValue()===(f.paid?'TEST-1-2':'TEST-1-1'));check(name+' 入力金額 '+f.total+'/'+f.paid,await p.locator('#confirm-amount').inputValue()===String(f.paid?f.balance:10000));}
    else{check(name+' 記録終了と交代先',text.includes('事務局役の記録はここまで')&&text.includes('承認者役'));}
    check(name+' 訂正は閉じる',!await p.locator('details').evaluate(e=>e.open));
    for(const width of [320,390,844]){await p.setViewportSize({width,height:844});check(name+' はみ出さない '+width,await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));}
   }
   await p.screenshot({path:'/artifacts/finance-'+name+'.png',fullPage:true});await c.close();
  }finally{await b.close();}
 }
 process.stdout.write(JSON.stringify({status:'PASS',cases,business_posts:0,fixture_only:true}));
})().catch(e=>{process.stderr.write(JSON.stringify({status:'FAIL',message:e.message,last:cases.at(-1)}));process.exit(1);});
