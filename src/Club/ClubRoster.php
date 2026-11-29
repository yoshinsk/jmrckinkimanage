<?php
// Path: src/Club/ClubRoster.php
// 機能: 2026年度の公式90件を名称の基準にし、旧近畿リストの相違情報を候補から除く。旧名称・コード・ID・所属権限は変更しない。
declare(strict_types=1);
namespace Jmrc\Club;

final class ClubRoster
{
    /** N26で2027更新確認の前年度資料と確定した2026年5月12日現在の名簿。現在年度の資格や本人アカウントの証明には使わない。 */
    public static function rows():array{return require __DIR__.'/roster2026.php';}

    public static function find(string $code):?array
    {
        foreach(self::rows() as $row){if($row['code']===$code){return $row;}}return null;
    }

    /** 一意なコードだけで表示を補助する。類似名称による結合・削除・旧履歴の修正はしない。 */
    public static function candidates(array $existing):array
    {
        $roster=self::rows();$used=[];$out=[];
        foreach($existing as $item){
            $reference=str_starts_with($item['ref'],'portal:')?($item['reference_code']??''):$item['code'];
            // 固定5桁が同じでも別クラブの場合がある。旧台帳との明示対応による6桁だけで照合する。
            $matches=array_values(array_filter($roster,static fn($r)=>$r['code']===$reference));
            if(count($matches)===1){
                $r=$matches[0];$used[$r['code']]=true;
                $peers=array_filter($existing,static fn($p)=>(str_starts_with($p['ref'],'portal:')?($p['reference_code']??''):$p['code'])===$reference);
                // 同一コードの複数レコードは、どれが正しいかを勝手に決めない。
                if(count($peers)!==1){unset($used[$r['code']]);continue;}
                $item['name']=$r['name'];$item['short_name']=$r['short_name'];$item['roster_code']=$r['code'];$item['source_year']=2026;
            }
            // 名簿外の近畿登録情報は流用せず、候補未選択の申請後に事務局が個別確認する。
            if(!$matches && ($item['is_kinki_member']??(str_starts_with($item['ref'],'portal:')&&$reference===''?0:1))){continue;}
            $out[]=$item;
        }
        foreach($roster as $r){if(!isset($used[$r['code']])){$out[]=['ref'=>'roster2026:'.$r['code'],'name'=>$r['name'],'short_name'=>$r['short_name'],'code'=>$r['code'],'roster_code'=>$r['code'],'source_year'=>2026];}}
        return $out;
    }
}
