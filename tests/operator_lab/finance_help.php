<?php
// Path: tests/operator_lab/finance_help.php
// 機能: 実請求額に応じた案内・入力例・エラー時の入力保持を、架空の状態だけで検証する。
declare(strict_types=1);
require __DIR__.'/../../scripts/operator_lab/finance_help.php';
$cases=0;$check=static function($label,$ok)use(&$cases){if(!$ok){throw new RuntimeException($label);}$cases++;};
$r=['intake'=>['id'=>1],'invoice'=>['paid_yen'=>0,'balance_yen'=>30000],'payments'=>[],'stage'=>'unpaid','eligibility'=>['approved'=>false]];
$c=['confirm'=>true,'approve'=>false];$p=operator_lab_finance_plan($r,$c);
$check('3万円の初回例',$p['reference']==='TEST-1-1'&&$p['amount']===10000&&str_contains($p['next'],'20,000'));
$r['invoice']=['paid_yen'=>10000,'balance_yen'=>20000];$r['payments']=[['source_key'=>'TEST-1-1','unallocated_yen'=>0]];
$p=operator_lab_finance_plan($r,$c);$check('残額を使い4万円を固定しない',$p['amount']===20000&&$p['reference']==='TEST-1-2');
$r['invoice']['balance_yen']=40000;$check('5万円の請求にも対応',operator_lab_finance_plan($r,$c)['amount']===40000);
$r['invoice']=['paid_yen'=>30000,'balance_yen'=>0];$r['stage']='approval';
$p=operator_lab_finance_plan($r,$c);$check('記録完了後は承認者へ',$p['href']==='/manage/'&&!isset($p['reference'])&&str_contains($p['next'],'承認者役'));
$check('承認者は承認欄へ',operator_lab_finance_plan($r,['confirm'=>false,'approve'=>true])['href']==='#approve');
$r['eligibility']['approved']=true;$r['stage']='ready';$check('承認済みは完了',str_contains(operator_lab_finance_plan($r,$c)['title'],'完了'));
$r['payments'][0]['unallocated_yen']=10000;$check('訂正後に追加入金を促さない',!isset(operator_lab_finance_plan($r,$c)['reference']));
$check('未選択は一覧へ',operator_lab_finance_plan(null,$c)['href']==='#list');
$r['payments']=[];$r['invoice']=['paid_yen'=>0,'balance_yen'=>30000];$r['stage']='unpaid';$r['eligibility']['approved']=false;
$html='<html lang="ja"><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><main class="portal-container office-page"><h1>会費</h1><form><label for="reference">銀行の取引番号</label><input id="reference" value=""><label for="confirm-amount">入金額</label><input id="confirm-amount" value=""><label for="received-on">入金日</label><input id="received-on" value=""><input name="_csrf" value="keep-token"></form><section aria-labelledby="correction"><h2 id="correction">訂正</h2><button>訂正する</button></section></main></body></html>';
$got=operator_lab_finance_html($html,$r,$c,null);$check('番号を空欄へ補う',str_contains($got,'id="reference" value="TEST-1-1"'));
$check('金額を空欄へ補う',str_contains($got,'id="confirm-amount" value="10000"'));
$check('認証値を変更しない',str_contains($got,'name="_csrf" value="keep-token"'));
$posted=str_replace('id="reference" value=""','id="reference" value="TEST-手入力"',$html);
$got=operator_lab_finance_html($posted,$r,$c,'<script>error</script>','POST');
$check('エラー時に入力を変更しない',str_contains($got,'value="TEST-手入力"'));
$check('エラー文を実行しない',!str_contains($got,'<script>error')&&str_contains($got,'&lt;script&gt;'));
$check('エラー時は別欄も補完しない',str_contains($got,'id="confirm-amount" value=""'));
$check('権限なしで入力を促さない',!isset(operator_lab_finance_plan($r,[])['reference']));
$check('入金前の承認者は事務局へ戻す',str_contains(operator_lab_finance_plan($r,['confirm'=>false,'approve'=>true])['next'],'事務局役'));
$check('訂正操作は閉じて保持',str_contains(operator_lab_finance_html($html,$r,$c,null),'<details class="office-disclosure">'));
$fixtures=[];foreach([30000,50000] as $total){foreach([0,10000,$total] as $paid){$r['invoice']=['paid_yen'=>$paid,'balance_yen'=>$total-$paid];$r['payments']=$paid?[['source_key'=>'TEST-1-1','unallocated_yen'=>0]]:[];$r['stage']=$paid===$total?'approval':'unpaid';$fixtures[]=['total'=>$total,'paid'=>$paid,'balance'=>$total-$paid,'html'=>operator_lab_finance_html($html,$r,$c,null)];}}
echo json_encode(['status'=>'PASS','cases'=>$cases,'fixtures'=>$fixtures]);
