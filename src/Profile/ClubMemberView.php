<?php
// Path: src/Profile/ClubMemberView.php
// 機能: 12月5日受領の表示項目だけをクラブ代表向けに返す。未知の項目や配列を通さない。
declare(strict_types=1);
namespace Jmrc\Profile;
final class ClubMemberView
{
    // 回答の10項目のうち、本人と受取人の郵便番号・住所は別欄で管理する。
    public const FIELDS=[
        'name'=>'氏名','postcode'=>'郵便番号','address'=>'住所',
        'registered_name'=>'JAFライセンス登録名（カタカナまたはローマ字のみ）',
        'entry_name'=>'競技会エントリー名（漢字、ひらがな等）','jaf_number'=>'JAFライセンス番号',
        'phone'=>'携帯または自宅電話番号','beneficiary'=>'見舞金受取人（本人以外）名前',
        'beneficiary_relation'=>'続柄','beneficiary_postcode'=>'見舞金受取人の郵便番号',
        'beneficiary_address'=>'見舞金受取人の住所','beneficiary_phone'=>'見舞金受取人の電話番号',
    ];
    /** 画面で隠すだけにせず、返却配列を許可した名前と文字列だけで新しく作る。未登録値は推定しない。 */
    public static function project(array $profile):array
    {
        $out=[];
        foreach(self::FIELDS as $key=>$label){if(isset($profile[$key])&&is_string($profile[$key])){$out[$key]=$profile[$key];}}
        return $out;
    }

    /** N42: CSVも同じ10項目（12欄）に固定。未知の項目を除き、Excelの数式としての実行を防ぐ。 */
    public static function csv(array $profiles):string
    {
        $out=fopen('php://temp','w+b');
        if($out===false){throw new \RuntimeException('CSV buffer unavailable');}
        try{
            fwrite($out,"\xEF\xBB\xBF");fputcsv($out,array_values(self::FIELDS),',','"','');
            foreach($profiles as $profile){
                if(!is_array($profile)){throw new \InvalidArgumentException('会員情報の形式を確認してください');}
                $limited=self::project($profile);$cells=[];
                foreach(self::FIELDS as $key=>$label){
                    $v=$limited[$key]??'';
                    $cells[]=preg_match('/^[\s\x00-\x1F\x7F\x{FEFF}]*[=+\-@]/u',$v)?"'".$v:$v;
                }
                fputcsv($out,$cells,',','"','');
            }
            rewind($out);$bytes=stream_get_contents($out);
            if($bytes===false){throw new \RuntimeException('CSV read failed');}return $bytes;
        }finally{fclose($out);}
    }
}
