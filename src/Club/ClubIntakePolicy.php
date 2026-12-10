<?php
// Path: src/Club/ClubIntakePolicy.php
// 機能: 新規・再加入と年度更新の開始条件を分離し、提出と提出後の処理で共用する。個人受付・正本は変更しない。
declare(strict_types=1);
namespace Jmrc\Club;
use Jmrc\Auth\HttpFailure;
final class ClubIntakePolicy
{
    /** 11/29回答: 2027更新は3/31終日まで。それ以降の申請は前年登録があっても再加入の新規料金。
     * 受付期間の延長には使わない。元の提出日時を渡し、処理日で既存請求を再計算しない。
     */
    public static function registrationAtSubmission(int $year,string $kind,\DateTimeImmutable $submitted):string
    {
        if(!isset(ClubRegistrationData::REGISTRATIONS[$kind])){throw new \InvalidArgumentException('登録方法を確認してください');}
        return $year===2027 && $kind==='renewal' && $submitted>=new \DateTimeImmutable('2027-04-01T00:00:00+09:00')?'rejoin':$kind;
    }
    /** 未設定は停止。これは受付の準備保留であり、年度正本を切り替える操作ではない。 */
    public static function enabled(?array $config=null):bool
    {
        $config??=function_exists('jmrc_auth_config')?\jmrc_auth_config():[];
        return ($config['club_intake_enabled']??false)===true;
    }
    /** UTC保存値を厳密に検証し、存在しない日時や暗黙のタイムゾーン補正で受付を開けない。 */
    private static function date(mixed $value):?\DateTimeImmutable
    {
        if(!is_string($value)){return null;}
        foreach(['Y-m-d H:i:s.u','Y-m-d H:i:s'] as $format){
            $date=\DateTimeImmutable::createFromFormat('!'.$format,$value,new \DateTimeZone('UTC'));
            if($date&&$date->format($format)===$value){return $date;}
        }
        return null;
    }
    /** 新規・旧保存値rejoinは年度開始、更新は年度別の明示設定と年度開始の遅い方。更新未設定は停止。 */
    public static function startsAt(array $year,string $kind,?array $config=null):?\DateTimeImmutable
    {
        if(!in_array($kind,['new','rejoin','renewal'],true)){return null;}
        $start=self::date($year['club_open_at']??null);
        if(!$start||$kind!=='renewal'){return $start;}
        $config??=function_exists('jmrc_auth_config')?\jmrc_auth_config():[];
        $schedule=$config['club_renewal_open_at']??null;
        $renewal=is_array($schedule)?self::date($schedule[$year['year']??0]??null):null;
        return $renewal?max($start,$renewal):null;
    }
    /** 締切後の訂正・照合は維持し、開始前の区分への変更・接続は認めない。 */
    public static function started(array $year,\DateTimeImmutable $at,?array $config=null,string $kind='new'):bool
    {
        $start=self::startsAt($year,$kind,$config);$until=self::date($year['valid_until']??null);
        return self::enabled($config)&&in_array($year['source_mode']??null,['shadow','portal'],true)
            &&$start&&$until&&$start<$until&&$start<=$at&&$at<$until;
    }
    /** テスト時計はPHP引数だけ。新規提出には共通の締切も適用する。 */
    public static function open(array $year,\DateTimeImmutable $at,?array $config=null,string $kind='new'):bool
    {
        $close=self::date($year['club_close_at']??null);$until=self::date($year['valid_until']??null);
        return self::started($year,$at,$config,$kind)&&$close&&$until&&$at<$close;
    }
    public static function requireOpen(\PDO $db,int $year,?array $config=null,string $kind='new'):void
    {
        self::requirePeriod($db,$year,$config,$kind,true);
    }
    public static function requireStarted(\PDO $db,int $year,string $kind,?array $config=null):void
    {
        self::requirePeriod($db,$year,$config,$kind,false);
    }
    /** 提出後の直接請求・承認でも保存済み区分を参照する。正式申請に未接続の年度登録は更新として保守的に扱う。 */
    public static function requireClubStarted(\PDO $db,int $clubYear,?array $config=null):void
    {
        $s=$db->prepare("SELECT y.*,COALESCE(i.registration_kind,'renewal') AS registration_kind FROM portal_club_years cy JOIN portal_years y ON y.year=cy.year LEFT JOIN portal_club_intakes i ON i.club_year_id=cy.id AND i.review_state='linked' WHERE cy.id=?");
        $s->execute([$clubYear]);$r=$s->fetch(\PDO::FETCH_ASSOC);
        if(!self::enabled($config)){throw new HttpFailure(503,'クラブ登録の受付は準備中です');}
        if(!$r||!self::started($r,new \DateTimeImmutable('now',new \DateTimeZone('UTC')),$config,$r['registration_kind'])){throw new HttpFailure(422,'この登録方法の受付開始前、未設定、または年度終了後です');}
    }
    /** 年度行は既存の取引内でロックする。提出後は締切ではなく、区分の開始と年度終了を検査する。 */
    private static function requirePeriod(\PDO $db,int $year,?array $config,string $kind,bool $submission):void
    {
        if(!self::enabled($config)){throw new HttpFailure(503,'クラブ登録の受付は準備中です');}
        $s=$db->prepare('SELECT * FROM portal_years WHERE year=? FOR UPDATE');$s->execute([$year]);$r=$s->fetch(\PDO::FETCH_ASSOC);
        $now=new \DateTimeImmutable('now',new \DateTimeZone('UTC'));
        if(!$r||!($submission?self::open($r,$now,$config,$kind):self::started($r,$now,$config,$kind))){throw new HttpFailure(422,'この登録方法の受付期間外、または開始日時が未設定です');}
    }
}
