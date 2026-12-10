// Path: tests/license/announce_transfer_browser.cjs
// 機能: 外部通信なしのChromium/WebKitで印のファイル保存・確認・読込・競合拒否をスマートフォン相当で検証する。
'use strict';
const {chromium,webkit,devices}=require('playwright'),assert=require('node:assert/strict'),fs=require('node:fs');
const script=fs.readFileSync('/code/public/manage/assets/announce-transfer.js','utf8'),cases=[];
const record=(name,ok)=>{assert.ok(ok,name);cases.push({case:name,result:'PASS'});process.stderr.write(name+' PASS\n');};
(async()=>{for(const [engine,name,device] of [[chromium,'Chromium','Pixel 7'],[webkit,'WebKit','iPhone 13']]){
 const browser=await engine.launch({headless:true});try{
  const context=await browser.newContext({...devices[device],acceptDownloads:true});
  await context.route('**/*',route=>route.fulfill({contentType:'text/html; charset=utf-8',body:'<!doctype html><html lang="ja"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><body><main>架空の大会画面</main><script>'+script+'</script><script>JmrcAnnounceTransfer.mount(20,[501,502,503],()=>window.applied=true)</script></body></html>'}));
  const old=await context.newPage();await old.goto('https://gymkinki.com/announce.php');await old.locator('summary').click();
  await old.evaluate(()=>{localStorage.setItem('rerun_20','[1]');localStorage.setItem('absent_20','[2]');});
  const downloaded=old.waitForEvent('download');downloaded.catch(()=>{});await old.getByRole('button',{name:'① この端末の印をファイルに保存'}).click();const download=await downloaded;
  const payload=fs.readFileSync(await download.path());record(name+' 書出しは大会IDと印だけ',!payload.toString().includes('password')&&JSON.parse(payload).rerun[0]===502);
  const page=await context.newPage();await page.goto('https://jmrc-kinki.com/announce.php');await page.locator('summary').click();
  record(name+' オリジンごとの印を区別',await page.evaluate(()=>localStorage.getItem('rerun_20')===null));
  await page.getByLabel('③ 引継ぎファイルを選択').setInputFiles({name:'marks.json',mimeType:'application/json',buffer:payload});
  await page.getByRole('status').filter({hasText:'まだ保存していません'}).waitFor();
  record(name+' ファイル選択だけでは保存しない',await page.evaluate(()=>localStorage.getItem('rerun_20')===null));
  await page.getByRole('button',{name:'④ 内容を確認して印を読み込む'}).click();
  record(name+' 確認後に正しい印を保存・画面反映',await page.evaluate(()=>window.applied===true&&localStorage.getItem('rerun_20')==='[1]'&&localStorage.getItem('absent_20')==='[2]'));
  record(name+' 旧端末の印を保持',await old.evaluate(()=>localStorage.getItem('rerun_20')==='[1]'));
  await page.evaluate(()=>localStorage.setItem('rerun_20','[0]'));
  await page.getByLabel('③ 引継ぎファイルを選択').setInputFiles({name:'other.json',mimeType:'application/json',buffer:payload});
  await page.getByRole('status').filter({hasText:'上書きせず中止'}).waitFor();
  record(name+' 競合時は上書きしない',await page.evaluate(()=>localStorage.getItem('rerun_20')==='[0]'));
  record(name+' スマートフォンで横はみ出しなし',await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
  await context.close();
 }finally{await browser.close();}
}console.log(JSON.stringify({status:'PASS',cases,network:'none',fixture_only:true,production_connections:0}));})().catch(error=>{console.error('Announce fixture browser validation failed: '+error.message);process.exit(1);});
