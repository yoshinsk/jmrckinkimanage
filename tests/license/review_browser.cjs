// Path: tests/license/review_browser.cjs
// 機能: 24画面のタッチ操作・文字拡大・資格遷移・下書き・確認票を実ブラウザーと架空データで検証する。
'use strict';
const {chromium,webkit,devices}=require('playwright'),assert=require('node:assert/strict');
const cases=[],browsers=[];
function check(name,ok){assert.ok(ok,name);cases.push({case:name,result:'PASS'});}
async function run(engine,name,device){
 const browser=await engine.launch({headless:true});
 try{
  browsers.push({engine:name,version:browser.version(),device});
  const c=await browser.newContext({...devices[device],locale:'ja-JP',ignoreHTTPSErrors:true,javaScriptEnabled:false});
  await c.route('**/*',r=>r.request().url()==='https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css'?r.fulfill({path:__dirname+'/vendor/bootstrap-5.3.3.min.css',contentType:'text/css'}):new URL(r.request().url()).hostname==='web'?r.continue():r.abort());
  const p=await c.newPage();await p.goto('https://web/manage/');await p.getByLabel('メールアドレス').fill('u7@example.invalid');await p.getByLabel('パスワード').fill('lab-password-only');
  await Promise.all([p.waitForURL('https://web/manage/'),p.getByRole('button',{name:'サインイン',exact:true}).tap()]);
  await p.getByRole('link',{name:'機能の操作確認',exact:false}).tap();await p.waitForURL('**/review.php');
  const links=await p.locator('.menu-list a').evaluateAll(xs=>xs.map(x=>x.getAttribute('href')));check(name+' 24画面の入口',links.length===24);
  await p.screenshot({path:`/artifacts/${name}-review-overview.png`,fullPage:false});
  for(const href of links){
   const r=await p.goto('https://web'+href);check(name+' GET '+href,r.status()===200);
   check(name+' 架空と保留を明示 '+href,await p.locator('.review-banner').count()===1 && await p.getByText('確認が残る事項',{exact:true}).count()===1);
   check(name+' 全POSTの送信先を確認領域に限定 '+href,await p.locator('main form').evaluateAll(fs=>fs.every(f=>new URL(f.getAttribute('action'),location.href).pathname==='/manage/review.php')));
   for(const width of [320,390,844,1280]){
    await p.setViewportSize({width,height:844});
    check(name+' 幅'+width+' '+href,await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1 && [...document.querySelectorAll('.office-button,.signout,summary,.office-form input:not([type=hidden]),.office-form select,.office-form textarea')].filter(e=>e.getBoundingClientRect().height>0).every(e=>e.getBoundingClientRect().height>=44)));
   }
   await p.setViewportSize({width:320,height:844});await p.evaluate(()=>document.documentElement.style.fontSize='200%');check(name+' 文字200% '+href,await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));await p.evaluate(()=>document.documentElement.style.fontSize='');
  }
  await p.setViewportSize(devices[device].viewport);
  async function go(screen){const r=await p.goto('https://web/manage/review.php?screen='+screen);assert.equal(r.status(),200,screen);}
  async function submit(label){
   const button=p.getByRole('button',{name:label,exact:true});
   const invalid=await button.evaluate(b=>b.form.noValidate?[]:Array.from(b.form.elements).filter(e=>e.willValidate&&!e.validity.valid).map(e=>({name:e.name,value:e.value,message:e.validationMessage})));
   assert.deepEqual(invalid,[],name+' 入力検証 '+label);
   await Promise.all([p.waitForNavigation(),button.tap()]);
  }
  async function role(value){const details=p.locator('details').first();if(!await details.getAttribute('open'))await details.locator('summary').tap();await p.getByLabel('立場を切り替える').selectOption(value);await submit('立場を変更');}
  await go('overview');await submit('会員証の例を見る');
  check(name+' 初心者の固定例から会員証へ',new URL(p.url()).searchParams.get('screen')==='card');
  check(name+' 有効会員証を表示',await p.locator('[data-eligibility=active]').count()===1 && (await p.locator('.review-card').innerText()).includes('確認 太郎'));
  await p.screenshot({path:`/artifacts/${name}-review-card.png`,fullPage:true});
  await go('billing');await submit('最後の入金を取り消す');check(name+' 入金取消で資格無効',await p.locator('[data-eligibility=inactive]').count()===1);
  await p.getByLabel('入金識別番号（架空）').fill('BROWSER-REVIEW-1');await submit('入金確認を試す');check(name+' 再入金で資格を再判定',await p.locator('[data-eligibility=active]').count()===1);
  await p.screenshot({path:`/artifacts/${name}-review-billing.png`,fullPage:true});
  await go('temporary');await submit('Temporary申請を試す');await p.getByLabel('イベント',{exact:true}).selectOption('B');await submit('Temporary申請を試す');check(name+' 同日別イベントを拒否',(await p.getByRole('alert').innerText()).includes('同じ開催日'));
  await role('club');await go('temporary');await submit('主催クラブとして承認する');check(name+' クラブ代表で主催承認',(await p.locator('.office-panel .office-records').innerText()).includes('主催承認 済'));
  await role('office');
  // 下書きを作成し、保存結果と閲覧対象を確認。外部サービスへ送信する操作は存在しない。
  for(const [screen,button] of [['events','日程の下書きを保存する'],['notices','記事の下書きを保存する'],['documents','資料情報を保存する'],['handbook','文書情報を保存する'],['links','リンク案を保存する'],['meetings','案内・回答を保存する'],['inquiries','問い合わせを試す'],['notifications','通知文案を保存する'],['accounts','対応付けを試す']]){
   await go(screen);await submit(button);check(name+' 下書き保存 '+screen,await p.getByRole('status').count()===1 && (await p.locator('.office-records dl').count())>=1);
  }
  await go('relief');check(name+' 見送りの見舞金は説明だけ',await p.locator('#field-date,#field-event').count()===0 && (await p.locator('main').innerText()).includes('今回は見送ります'));
  await go('memberships');check(name+' 運転免許の2項目は任意',!(await p.getByLabel('免許証番号（架空）').evaluate(e=>e.required)) && !(await p.getByLabel('免許有効期限（架空）').evaluate(e=>e.required)));
  await p.getByLabel('免許証番号（架空）').fill('');await p.getByLabel('免許有効期限（架空）').fill('');await submit('General申請を試す');
  check(name+' ブラウザーも空欄の免許で操作可能',await p.getByRole('alert').count()===0 && await p.getByRole('status').count()===1);
  check(name+' 12/5 本人氏名・JAF登録名・エントリー名を区別',await p.getByLabel('氏名',{exact:true}).count()===1&&await p.getByLabel('JAFライセンス登録名（カタカナまたはローマ字のみ）',{exact:true}).count()===1&&await p.getByLabel('競技会エントリー名（漢字、ひらがな等）',{exact:true}).count()===1);
  await p.screenshot({path:`/artifacts/${name}-review-member-privacy.png`,fullPage:true});
  await role('club');await go('affiliations');
  check(name+' 12/5 代表の表示に生年月日の値なし',!(await p.locator('main').innerText()).includes('1990-04-01'));
  // このセッションでは冒頭の会員証の例で承認済み。いったん所属を差し戻してから境界を確認する。
  await submit('所属を差し戻す');
  check(name+' N75 所属承認前は名簿を保存できない',await p.getByRole('form',{name:'架空の会員一覧CSV'}).count()===0);
  await submit('所属を承認する');
  const csvForm=p.getByRole('form',{name:'架空の会員一覧CSV',exact:true});
  const csvData=await csvForm.locator('input[name]').evaluateAll(xs=>Object.fromEntries(xs.map(x=>[x.name,x.value])));
  const memberCsv=await c.request.post('https://web/manage/review.php?screen=affiliations',{form:csvData});
  check(name+' N42 スマートフォンから架空CSVを保存',memberCsv.status()===200&&(await memberCsv.body()).subarray(0,3).toString('hex')==='efbbbf'&&!(await memberCsv.text()).includes('1990-04-01'));
  const excelForm=p.getByRole('form',{name:'架空の会員一覧Excel',exact:true});
  const [memberExcel]=await Promise.all([p.waitForEvent('download'),excelForm.getByRole('button',{name:'10項目だけの架空Excelを保存',exact:true}).tap()]);
  await memberExcel.saveAs(`/artifacts/${name}-review-members.xlsx`);
  check(name+' N42 スマートフォンの保存ボタンで架空Excelを取得',memberExcel.suggestedFilename()==='jmrc-demo-members-not-for-submission.xlsx'&&await memberExcel.failure()===null);
  check(name+' N42 Excel保存後も一覧を表示',new URL(p.url()).searchParams.get('screen')==='affiliations'&&await excelForm.isVisible());
  await p.screenshot({path:`/artifacts/${name}-review-club-privacy.png`,fullPage:true});
  await role('office');await go('memberships');
  await p.getByLabel('氏名',{exact:true}).fill('');await submit('General申請を試す');
  check(name+' 必須の氏名はサーバーで拒否',await p.getByRole('alert').count()===1);
  await p.locator('#review-help > summary').tap();await p.setViewportSize({width:320,height:844});await p.evaluate(()=>document.documentElement.style.fontSize='200%');
  check(name+' 使い方展開320px・文字200%',await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));await p.evaluate(()=>document.documentElement.style.fontSize='');
  await go('notices');await p.getByLabel('見出し').fill('PUBLIC-REVIEW');await p.getByLabel('公開範囲').selectOption('public');await submit('記事の下書きを保存する');
  await role('public');await go('notices');check(name+' 公開例は公開記事だけ',(await p.locator('.office-records dl').count())===1 && (await p.locator('.office-panel .office-records').innerText()).includes('PUBLIC-REVIEW'));
  check(name+' 公開例に投稿フォームなし',await p.getByRole('button',{name:'記事の下書きを保存する',exact:true}).count()===0);
  await go('card');check(name+' QR公開項目の例',(await p.locator('main').innerText()).includes('DEMO123-G-100001') && !(await p.locator('main').innerText()).includes('確認用の住所'));
  await role('office');await go('insurance');await p.getByLabel('会員区分').selectOption('temporary');await submit('加入意思・人数を確認する');check(name+' Temporary保険は対象外',await p.getByRole('alert').count()===1);
  await p.getByLabel('会員区分').selectOption('general');await p.getByLabel('同じ年度クラブの有効General人数（架空）').fill('4');await submit('加入意思・人数を確認する');
  const download=c.request.get('https://web/manage/review.php?screen=insurance&download=insurance');const file=await download;check(name+' 確認Excel生成',file.status()===200 && (await file.body()).subarray(0,2).toString()==='PK');
  await p.screenshot({path:`/artifacts/${name}-review-insurance.png`,fullPage:true});
  await p.getByLabel('確認結果').selectOption('change');await p.getByLabel('メモ（個人情報を含めない）').fill('保険料と期間の確認が必要');await submit('確認メモを保存');
  const notes=await c.request.get('https://web/manage/review.php?download=notes');check(name+' メモ24画面を書出し',notes.status()===200 && (await notes.json())['画面別確認'].length===24 && (await notes.text()).includes('保険料と期間の確認が必要'));
  await go('clubs');
  const clubForm=p.getByRole('form',{name:'正会員クラブの年度登録の操作',exact:true});
  check(name+' レビュー4の表示名と5桁制約',await clubForm.getByLabel('JAF登録番号（5桁）',{exact:true}).getAttribute('maxlength')==='5'&&await clubForm.getByLabel('他地区の場合の所属支部',{exact:true}).count()===1);
  check(name+' レビュー4のグループ順',JSON.stringify(await clubForm.locator(':scope > fieldset > legend').allTextContents())===JSON.stringify(['クラブの情報','代表者の情報','連絡先の情報','会費の確認']));
  await p.screenshot({path:`/artifacts/${name}-review4-clubs.png`,fullPage:true});
  await p.getByLabel('料金計算の区分',{exact:true}).selectOption('organization');await p.getByLabel('料金計算の会員区分',{exact:true}).selectOption('regular');await p.getByLabel('料金計算の登録方法',{exact:true}).selectOption('new');await submit('2027年度の料金を計算');
  check(name+' 加盟団体の新規料金をスマートフォンで確認',(await p.getByRole('region',{name:'2027年度の料金計算'}).locator('dd').allTextContents()).join('/')==='20,000円/10,000円/30,000円');
  await p.getByLabel('JAF登録クラブですか',{exact:true}).selectOption('yes');
  await p.getByLabel('JMRC近畿の事業として競技会を主催しますか',{exact:true}).selectOption('yes');
  await submit('他地域クラブの区分を確認');
  check(name+' 他地域のJMRC主催JAFクラブは正会員',await p.locator('[data-regional-membership="regular"]').count()===1);
  await p.getByLabel('JMRC近畿の事業として競技会を主催しますか',{exact:true}).selectOption('no');await submit('他地域クラブの区分を確認');
  check(name+' 例外でない他地域クラブは賛助',await p.locator('[data-regional-membership="supporting"]').count()===1);
  await p.getByLabel('JMRC近畿の事業として競技会を主催しますか',{exact:true}).selectOption('unknown');await submit('他地域クラブの区分を確認');
  check(name+' 確認不足なら前の判定を残さず保留',await p.locator('[data-regional-membership="pending"]').count()===1 && await p.locator('[data-regional-membership="regular"],[data-regional-membership="supporting"]').count()===0);
  await role('finance');await go('operations');await p.getByLabel('登録する役職').selectOption('APPROVER');await submit('役職の承認可否を試す');check(name+' 運営委員から承認者への承認例',await p.getByRole('region',{name:'役職承認の確認結果'}).count()===1);
  await p.getByLabel('登録対象',{exact:true}).selectOption('self');await submit('役職の承認可否を試す');check(name+' 自己承認は画面でも拒否',(await p.getByRole('alert').innerText()).includes('本人の申請'));
  await role('approver');await go('operations');await p.getByLabel('登録する役職').selectOption('COMMITTEE');await submit('役職の承認可否を試す');check(name+' 承認者から運営委員への承認例',await p.getByRole('region',{name:'役職承認の確認結果'}).count()===1);
  await go('handbook');await p.getByLabel('成立した当該クラスの戦数').fill('6');await submit('成立条件・有効戦数・表彰人数を試算');check(name+' 6戦なら4戦の計算例',(await p.getByRole('region',{name:'シリーズの計算例'}).innerText()).includes('4戦'));
  await go('notifications');await submit('表彰案内の文案を作る');check(name+' 表彰メールは未送信の文案のみ',(await p.locator('main').innerText()).includes('年間シリーズ表彰のご案内（確認用・未送信）'));
  await go('insurance');check(name+' 保険請求連絡の入力は2項目',await p.getByRole('form',{name:'保険請求の2項目'}).locator('input:not([type=hidden])').count()===2);await submit('請求連絡の2項目を確認する');check(name+' 同姓同名は電話確認の案内',(await p.locator('main').innerText()).includes('同姓同名の場合は電話で確認'));
  const main=await p.goto('https://web/manage/');check(name+' 本番相当の受付保留を維持',main.status()===200 && await p.locator('a[href="/manage/memberships.php"]').count()===0);
  await Promise.all([p.waitForURL('**/entry/login.php'),p.getByRole('button',{name:'サインアウト',exact:true}).tap()]);
  check(name+' ログアウト後は確認画面401',(await c.request.get('https://web/manage/review.php')).status()===401);await c.close();
 }finally{await browser.close();}
}
(async()=>{await run(chromium,'chromium','Pixel 7');await run(webkit,'webkit','iPhone 13');process.stdout.write(JSON.stringify({status:'PASS',browsers,cases,javascript_disabled:true}));})().catch(e=>{process.stderr.write(JSON.stringify({status:'FAIL',error:String(e),stack:e.stack}));process.exit(1);});
