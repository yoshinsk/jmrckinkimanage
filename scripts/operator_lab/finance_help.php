<?php
// Path: scripts/operator_lab/finance_help.php
// 機能: 検証サイトの実際の請求・入金状況から次の操作と入力例を描画する。DBやPOST値は変更しない。
declare(strict_types=1);

/** 請求残額を基準に案内し、50,000円の固定例や入金履歴の推測を使わない。 */
function operator_lab_finance_plan(?array $record,array $caps):array
{
    if(!$record){return ['title'=>'最初に対象のクラブを選んでください','next'=>'この画面の下にある一覧から、練習中のクラブを選んでください。','href'=>'#list'];}
    $id=(int)$record['intake']['id'];$invoice=$record['invoice'];
    $base=['id'=>$id,'paid'=>(int)($invoice['paid_yen']??0),'balance'=>(int)($invoice['balance_yen']??0)];
    if(!$invoice){return $base+['title'=>'まだ請求が発行されていません','next'=>'事務局役で請求を発行し、そのまま入金を記録してください。承認者役への交代は、残額が0円になってからです。','href'=>'#target'];}
    if(isset($record['guide'])&&!$record['guide']['ready']){return $base+['title'=>'振込先の確認が必要です','next'=>'入金を追加せず、事務局役で請求時の振込先を確認してください。','href'=>'#guide'];}
    foreach($record['payments'] as $p){if((int)$p['unallocated_yen']>0){return $base+['title'=>'入金の訂正・確認が必要です','next'=>'入金を追加せず、事務局役で未充当額と訂正明細を確認してください。','href'=>'#payments'];}}
    if($record['stage']==='inactive'){return $base+['title'=>'事務局の確認が必要です','next'=>'差し戻し・不承認の状況を事務局役で確認してください。','href'=>'#target'];}
    if($base['balance']>0){
        if(!($caps['confirm']??false)){return $base+['title'=>'入金確認はまだ完了していません','next'=>'マイページでサインアウトし、事務局役で入り直して同じ申請番号を開いてください。承認者役では入金を記録しません。','href'=>'/manage/'];}
        $amount=$base['paid']===0?min(10000,$base['balance']):$base['balance'];$n=count($record['payments'])+1;
        $keys=array_column($record['payments'],'source_key');while(in_array('TEST-'.$id.'-'.$n,$keys,true)){$n++;}
        return $base+['title'=>$base['paid']>0?number_format($base['paid']).'円の入金が確認済みです':'入金はまだ記録されていません',
            'next'=>'次は '.number_format($amount).'円を記録してください。記録できると残額は '.number_format($base['balance']-$amount).'円になります。',
            'href'=>'#confirm','amount'=>$amount,'reference'=>'TEST-'.$id.'-'.$n];
    }
    if($record['eligibility']['approved']??false){return $base+['title'=>'年度登録の承認まで完了しています','next'=>'この練習は完了です。入金を追加する必要はありません。年度開始前の資格が無効と表示されても、承認済みとは別の表示です。','href'=>'#target'];}
    return $base+['title'=>'入金確認は完了です。残額は0円です。',
        'next'=>($caps['approve']??false)?'次は、下の「年度登録の承認」で確認欄にチェックを付け、「年度登録を承認する」を押してください。':'事務局役の記録はここまでです。マイページでサインアウトし、承認者役で入り直して同じ申請を開き、満額入金を確認して年度登録を承認してください。',
        'href'=>($caps['approve']??false)?'#approve':'/manage/'];
}

/** 既存のフォーム・認証・CSRFは保持し、GET画面の空欄にだけ練習例を補う。 */
function operator_lab_finance_html(string $body,?array $record,array $caps,?string $error,string $method='GET'):string
{
    $p=operator_lab_finance_plan($record,$caps);$e=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $html='<section class="office-panel operator-lab-next" aria-labelledby="lab-next-title"><h2 id="lab-next-title">いまの状況と、次にすること</h2>';
    if($error){$html.='<p role="alert"><strong>入力を確認してください。</strong> '.$e($error).' 取引番号には日本語を使わず、下の具体例を入力してください。</p>';}
    $html.='<p role="status"><strong>'.$e($p['title']).'</strong></p>';
    if($record&&$record['invoice']){$html.='<p>申請番号 <strong>'.$p['id'].'</strong> ／ 入金確認済み <strong>'.number_format($p['paid']).'円</strong> ／ 残額 <strong>'.number_format($p['balance']).'円</strong></p>';}
    $html.='<p><strong>'.$e($p['next']).'</strong></p>';
    if(isset($p['reference'])){
        $body=preg_replace_callback('~<input\b[^>]*\bid="reference"[^>]*>~',static fn($m)=>substr($m[0],0,-1).' aria-describedby="lab-reference-help" autocapitalize="none" spellcheck="false">',$body)??$body;
        $html.='<p id="lab-reference-help">今回の銀行の取引番号：<code>'.$e($p['reference']).'</code>。この文字列をそのまま使えます。「メモした申請番号」という日本語は入力しません。</p><p>空欄には今日の日付・'.number_format($p['amount']).'円・上の取引番号を入力例として表示しています。内容を確認して「銀行明細と照合して記録する」を押してください。実際の振込は不要です。</p>';
        if($method==='GET'&&!$error){
            $values=['received-on'=>(new DateTimeImmutable('now',new DateTimeZone('Asia/Tokyo')))->format('Y-m-d'),'confirm-amount'=>(string)$p['amount'],'reference'=>$p['reference']];
            foreach($values as $id=>$value){$body=preg_replace_callback('~<input\b[^>]*\bid="'.preg_quote($id,'~').'"[^>]*>~',static function($m)use($e,$value){return preg_replace('/\bvalue=""/','value="'.$e($value).'"',$m[0],1);},$body)??$body;}
        }
    }
    $html.='<a class="office-button secondary" href="'.$e($p['href']).'">'.($p['href']==='/manage/'?'役を交代するためマイページへ':'次の操作の場所へ進む').'</a><p>表示は現在の登録内容です。入金後は「入金確認済み」が増え、「残額」が減ったことを確認します。操作しただけで承認済みにはなりません。</p></section>';
    // 通常の入金練習では訂正操作を閉じ、必要な場合だけ明示的に開く。権限判定は元画面のまま。
    $body=preg_replace_callback('~<section\b[^>]*aria-labelledby="correction"[^>]*>.*?</section>~s',static fn($m)=>'<details class="office-disclosure"><summary>訂正が必要なときだけ開く（通常の練習では使いません）</summary>'.$m[0].'</details>',$body)??$body;
    return preg_replace_callback('~</h1>~',static fn($m)=>$m[0].$html,$body,1)??$body;
}
