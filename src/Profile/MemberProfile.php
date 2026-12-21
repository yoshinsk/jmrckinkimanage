<?php
// Path: src/Profile/MemberProfile.php
// Generalの年度申請ごとに本人と見舞金受取人を分けて検証し、暗号化した各版を追記する。
declare(strict_types=1);
namespace Jmrc\Profile;

use Jmrc\Auth\HttpFailure;
use Jmrc\Card\SecretBox;
use Jmrc\Input\TextInput;
use PDO;

final class MemberProfile
{
    public const PERSONAL=[
        'last_name'=>'姓','first_name'=>'名','birthday'=>'生年月日','entry_name'=>'競技会エントリー名',
        'postcode'=>'本人の郵便番号','address'=>'本人の住所','phone'=>'携帯または自宅電話番号',
    ];
    public const BENEFICIARY=[
        'beneficiary'=>'見舞金受取人の氏名','beneficiary_relation'=>'本人との続柄',
        'beneficiary_postcode'=>'受取人の郵便番号','beneficiary_address'=>'受取人の住所','beneficiary_phone'=>'受取人の電話番号',
    ];
    public const REQUIRED=['last_name','first_name','postcode','address','phone'];

    public function __construct(private readonly PDO $db,private readonly array $config){}

    /** 未入力と項目の欠落を区別。訂正時に一部だけ送られて他の項目が消えるのを防ぐ。 */
    public static function validate(array $input,bool $editing=false):array
    {
        $data=[];
        foreach(self::PERSONAL+self::BENEFICIARY as $key=>$label){
            $raw=$input[$key]??'';
            if(($editing&&!isset($input[$key]))||!is_string($raw)||strlen($raw)>1200){
                throw new HttpFailure(422,$label.'を確認してください。');
            }
            $v=TextInput::normalize($raw);
            if(preg_match('/[\p{Cc}\p{Cf}]/u',$v)||mb_strlen($v,'UTF-8')>(str_ends_with($key,'address')?300:100)){
                throw new HttpFailure(422,$label.'の文字と長さを確認してください。');
            }
            $v=trim($v);
            if($v===''&&in_array($key,self::REQUIRED,true)){throw new HttpFailure(422,$label.'を入力してください。');}
            if($v!==''&&str_ends_with($key,'postcode')){
                if(!preg_match('/^[0-9]{3}[- －]?[0-9]{4}$/D',$v)){throw new HttpFailure(422,$label.'は7桁で入力してください。');}
                $v=substr($v,0,3).'-'.substr($v,-4);
            }
            if($v!==''&&str_ends_with($key,'phone')){
                $v=str_replace([' ','-','－','(',')','（','）'],'',$v);
                if(!preg_match('/^(?:0[0-9]{9,10}|\+[1-9][0-9]{6,14})$/D',$v)){
                    throw new HttpFailure(422,$label.'を市外局番または国番号から入力してください。');
                }
            }
            if($key==='birthday'&&$v!==''&&(!preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D',$v,$m)
                ||!checkdate((int)$m[2],(int)$m[3],(int)$m[1])||$v>gmdate('Y-m-d',time()+32400))){
                throw new HttpFailure(422,'生年月日を確認してください。');
            }
            $data[$key]=$v;
        }
        $recipient=array_intersect_key($data,self::BENEFICIARY);
        if(array_filter($recipient,static fn($v)=>$v!=='')){
            foreach(self::BENEFICIARY as $key=>$label){
                if($recipient[$key]===''){throw new HttpFailure(422,$label.'も入力してください。');}
            }
            $compact=static fn($v)=>mb_strtolower(preg_replace('/\s+/u','',$v),'UTF-8');
            if($compact($data['beneficiary'])===$compact($data['last_name'].$data['first_name'])||$compact($data['beneficiary_relation'])==='本人'){
                throw new HttpFailure(422,'見舞金の受取人には本人以外の方を指定してください。');
            }
        }
        return $data;
    }

    /** 読み出す前にログイン本人の年度申請に絞る。通常の申請一覧には復号値を含めない。 */
    public function own(int $actor,int $id,bool $original=false):?array
    {
        $s=$this->db->prepare("SELECT m.year,p.revision,p.personal_cipher,p.beneficiary_cipher
            FROM portal_memberships m JOIN portal_member_profiles p ON p.membership_id=m.id
            WHERE m.user_id=? AND m.id=? AND m.member_type='general' ".
            ($original?'AND p.revision=1':'ORDER BY p.revision DESC LIMIT 1'));
        $s->execute([$actor,$id]);
        $r=$s->fetch(PDO::FETCH_ASSOC);
        if(!$r){return null;}
        $version=(int)$r['revision'];
        $context=self::context($actor,$id,(int)$r['year'],$version);
        $box=new SecretBox($this->config['data_key']??null);
        $fields=[];
        foreach(['personal','beneficiary'] as $group){
            $fields+=json_decode($box->open($r[$group.'_cipher'],$context.$group),true,16,JSON_THROW_ON_ERROR);
        }
        // 初版の申請内容と再送を比較するためにだけ使い、本人の入力欄には含めない。
        $initial=$fields['initial_club_year_id']??null;
        unset($fields['initial_club_year_id']);
        return ['revision'=>$version,'year'=>(int)$r['year'],'fields'=>$fields,'initial_club_year_id'=>$initial];
    }

    /** 申請、所属、監査と同じ取引で保存する。未登録の受取人も同じ形式で暗号化する。 */
    public function append(int $actor,int $id,int $year,int $version,array $fields):void
    {
        if(!$this->db->inTransaction()){throw new \LogicException('Membership transaction required');}
        $context=self::context($actor,$id,$year,$version);
        $box=new SecretBox($this->config['data_key']??null);
        $seal=static fn($keys,$group)=>$box->seal(json_encode(array_intersect_key($fields,$keys),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$context.$group);
        $s=$this->db->prepare('INSERT INTO portal_member_profiles(membership_id,revision,personal_cipher,beneficiary_cipher,recorded_at)
            VALUES(?,?,?,?,UTC_TIMESTAMP(6))');
        $s->execute([$id,$version,$seal(self::PERSONAL+['initial_club_year_id'=>true],'personal'),$seal(self::BENEFICIARY,'beneficiary')]);
    }

    /** 所有者・申請・年度・版・項目群のどれかが異なる暗号文は認証できない。 */
    private static function context(int $actor,int $id,int $year,int $version):string
    {
        return "jmrc:member-profile:v1:$actor:$id:$year:$version:";
    }
}
