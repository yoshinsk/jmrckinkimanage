<?php
// Path: src/Operations/PreparationService.php
// 機能: 事務局の運用準備を実DBの読取だけで確認する。受付・請求・権限・削除・設定の変更は行わない。
declare(strict_types=1);
namespace Jmrc\Operations;
use PDO;
use Jmrc\Auth\HttpFailure;
use Jmrc\Club\ClubFeePolicy;

final class PreparationService
{
    public function __construct(private readonly PDO $db, private readonly array $config) {}

    /** セッションや旧entry管理者の役割だけに依存せず、毎回有効な事務局同等権限を確認する。 */
    public function access(int $actor): void
    {
        if (!$this->scalar("SELECT COUNT(*) FROM users u JOIN portal_account_controls c ON c.user_id=u.id
            JOIN portal_user_role_grants g ON g.user_id=u.id JOIN portal_roles r ON r.id=g.role_id
            JOIN portal_role_permissions p ON p.role_id=r.id AND p.permission_code='profiles.correct'
            WHERE u.id=? AND u.email_verified=1 AND c.status='active' AND r.code IN ('OFFICE','FINANCE','COMMITTEE','APPROVER')
            AND g.scope_type='global' AND g.scope_club_id IS NULL AND g.status='active'
            AND (g.approved_by IS NOT NULL OR g.bootstrap_approval_ref IS NOT NULL) AND g.revoked_at IS NULL
            AND g.valid_from<=UTC_TIMESTAMP(6) AND (g.valid_until IS NULL OR UTC_TIMESTAMP(6)<g.valid_until)",[$actor])) {
            throw new HttpFailure(403,'事務局の確認権限が必要です');
        }
    }

    /** M5・M6。2027年度の切替前は予定時刻、開始後は現在時刻に適用する料金と口座を調べる。 */
    public function memberOpening(int $actor,?\DateTimeImmutable $now=null):array
    {
        $this->access($actor);
        $y=$this->query('SELECT source_mode,member_self_open_at,valid_from,valid_until FROM portal_years WHERE year=2027',[])->fetch(PDO::FETCH_ASSOC);
        if(!$y){throw new HttpFailure(404,'2027年度が設定されていません。');}
        $utc=new \DateTimeZone('UTC');
        $time=($now??new \DateTimeImmutable('now',$utc))->setTimezone($utc)->format('Y-m-d H:i:s.u');
        $scheduled='2026-12-31 15:00:00.000000';
        $target=max($scheduled,$time);
        $local=static fn($value)=>$value===null?'未設定':(new \DateTimeImmutable($value,$utc))->setTimezone(new \DateTimeZone('Asia/Tokyo'))->format('Y/m/d H:i:s');
        $fees=$this->query("SELECT amount_yen,charge_unit FROM portal_fee_rules WHERE year=2027 AND member_type='general'
            AND purpose_code='membership_fee' AND enabled=1 AND valid_from<=? AND ?<valid_until",[$target,$target])->fetchAll(PDO::FETCH_ASSOC);
        $banks=$this->query("SELECT id,details_cipher FROM portal_bank_accounts WHERE purpose_code='membership_fee'
            AND (year=2027 OR year IS NULL) AND enabled=1 AND (valid_from IS NULL OR valid_from<=?)
            AND (valid_until IS NULL OR ?<valid_until)",[$target,$target])->fetchAll(PDO::FETCH_ASSOC);
        // N35・N36。旧明細は支払済みとみなさず、会費の二重請求を避けるために照合する件数だけを示す。
        $legacy=$this->scalar("SELECT COUNT(*) FROM jmrc_entry_fees f JOIN jmrc_entries e ON e.id=f.entry_id
            JOIN jmrc_events ev ON ev.id=e.event_id WHERE YEAR(ev.event_date)=2027 AND f.amount>0
            AND (f.item_name LIKE 'JMRC個人入会金%' OR f.item_name LIKE 'JMRC個人会員費%')",[]);
        $clubs=$this->scalar("SELECT COUNT(*) FROM portal_club_years cy JOIN portal_club_categories cc ON cc.category_digit=cy.category_digit
            WHERE cy.year=2027 AND cy.status='approved' AND cy.shortfall_suspended_at IS NULL AND cc.enabled=1",[]);
        $period=$y['member_self_open_at']!==null && $y['member_self_open_at']<=$time && $time<$y['valid_until'];
        return [
            'scheduled_jst'=>$local($y['member_self_open_at']),'check_jst'=>$local($target),
            'dates_match'=>$y['member_self_open_at']===$scheduled && $y['valid_from']===$scheduled && $y['valid_until']==='2027-12-31 15:00:00.000000',
            'portal_source'=>$y['source_mode']==='portal','form_open'=>$period && $y['source_mode']==='portal',
            'fee_count'=>count($fees),'fee_ready'=>count($fees)===1 && (int)$fees[0]['amount_yen']===2000 && $fees[0]['charge_unit']==='year',
            'bank_count'=>count($banks),'bank_ready'=>count($banks)===1
                && \Jmrc\Billing\BillingService::transferDetails((int)$banks[0]['id'],$banks[0]['details_cipher'],$this->config)!==null,
            'legacy_fee_count'=>$legacy,'eligible_clubs'=>$clubs,
            'license_enabled'=>($this->config['license_self_service_enabled']??false)===true,
            'opening_authorized'=>false,'writes_enabled'=>false,
        ];
    }

    /** 設定は許可した真偽値だけを公開。鍵・接続先・口座本文・個人情報を返さない。 */
    public function overview(int $actor): array
    {
        $this->access($actor);
        $flags=[];
        foreach (['club_intake_enabled','license_self_service_enabled','insurance_intents_enabled','yucho_import_enabled','staff_role_requests_enabled'] as $key) {
            $flags[$key]=($this->config[$key]??false)===true;
        }
        $years=$this->query('SELECT year,source_mode,club_open_at,club_close_at,member_self_open_at FROM portal_years ORDER BY year DESC',[])->fetchAll(PDO::FETCH_ASSOC);
        $accounts=$this->query("SELECT a.id,a.purpose_code,a.year,a.enabled,a.valid_from,a.valid_until,
            CASE WHEN a.payment_url IS NULL OR a.payment_url='' THEN 0 ELSE 1 END AS has_payment_url,
            l.source_id,s.enabled AS source_enabled FROM portal_bank_accounts a
            LEFT JOIN portal_bank_source_accounts l ON l.account_id=a.id LEFT JOIN portal_bank_sources s ON s.id=l.source_id
            ORDER BY a.id LIMIT 201",[])->fetchAll(PDO::FETCH_ASSOC);
        return ['checked_at'=>(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tokyo')))->format(DATE_ATOM),
            'years'=>$years,'flags'=>$flags,'accounts'=>array_slice($accounts,0,200),'accounts_truncated'=>count($accounts)>200,
            'counts'=>[
                'clubs'=>$this->scalar('SELECT COUNT(*) FROM portal_clubs',[]),
                'club_years'=>$this->scalar('SELECT COUNT(*) FROM portal_club_years',[]),
                'event_links'=>$this->scalar('SELECT COUNT(*) FROM portal_events WHERE legacy_event_id IS NOT NULL',[]),
                'organizer_links'=>$this->scalar('SELECT COUNT(*) FROM portal_organizer_links',[]),
                'invoices'=>$this->scalar('SELECT COUNT(*) FROM portal_invoices',[]),
                'payments'=>$this->scalar('SELECT COUNT(*) FROM portal_payments',[]),
                'bank_review'=>$this->scalar("SELECT COUNT(*) FROM portal_yucho_rows WHERE status='review'",[]),
            ],'opening_authorized'=>false,'writes_enabled'=>false];
    }

    /**
     * C7: 新規クラブ提出の受付期間と停止設定を分けて読む。日時はUTC保存から日本時間へ変換する。
     * 任意時計は隔離試験専用の引数で、Web入力から受け取らない。件数だけで開始承認を代用しない。
     */
    public function clubOpening(int $actor,int $year,?\DateTimeImmutable $now=null):array
    {
        $this->access($actor);
        $row=$this->query('SELECT year,source_mode,club_open_at,club_close_at,valid_until FROM portal_years WHERE year=?',[$year])->fetch(PDO::FETCH_ASSOC);
        if(!$row){throw new HttpFailure(404,'確認する年度の設定がありません');}
        $utc=new \DateTimeZone('UTC');$jst=new \DateTimeZone('Asia/Tokyo');$now=($now??new \DateTimeImmutable('now',$utc))->setTimezone($utc);
        // DB定義のDATETIME(6)と一致する値だけを表示する。未設定を「受付中」と扱わない。
        $dates=[];
        foreach(['club_open_at','club_close_at','valid_until'] as $key){
            $value=$row[$key];$date=is_string($value)?\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u',$value,$utc):false;
            $dates[$key]=$date&&$date->format('Y-m-d H:i:s.u')===$value?$date:null;
        }
        $configured=$dates['club_open_at']&&$dates['club_close_at']&&$dates['valid_until']
            &&$dates['club_open_at']<$dates['club_close_at']&&$dates['club_close_at']<=$dates['valid_until'];
        $period=!$configured?'unconfigured':($now<$dates['club_open_at']?'not_open':($now<$dates['club_close_at']?'open':'closed'));
        $format=static fn(?\DateTimeImmutable $date)=>$date?->setTimezone($jst)->format('Y-m-d\TH:i:s.uP');
        $renewal=\Jmrc\Club\ClubIntakePolicy::startsAt($row,'renewal',$this->config);
        $time=$now->format('Y-m-d H:i:s.u');
        return ['year'=>$year,'source_mode'=>$row['source_mode'],'checked_at'=>$format($now),'period_state'=>$period,
            'intake_enabled'=>\Jmrc\Club\ClubIntakePolicy::enabled($this->config),
            'new_submission_open'=>(bool)$configured&&\Jmrc\Club\ClubIntakePolicy::open($row,$now,$this->config),
            'renewal_submission_open'=>(bool)$configured&&\Jmrc\Club\ClubIntakePolicy::open($row,$now,$this->config,'renewal'),
            'renewal_opens_at_jst'=>$format($renewal),
            'opens_at_jst'=>$format($dates['club_open_at']),'closes_at_exclusive_jst'=>$format($dates['club_close_at']),
            'last_submission_jst'=>$configured?$format($dates['club_close_at']->modify('-1 microsecond')):null,
            'enabled_fee_profiles'=>$this->scalar('SELECT COUNT(*) FROM portal_club_fee_profiles WHERE year=? AND enabled=1',[$year]),
            'eligible_bank_settings'=>$this->scalar("SELECT COUNT(*) FROM portal_bank_accounts WHERE purpose_code='club_fee' AND (year=? OR year IS NULL) AND enabled=1 AND (valid_from IS NULL OR valid_from<=?) AND (valid_until IS NULL OR ?<valid_until)",[$year,$time,$time]),
            'fee_readiness'=>$this->clubFeeReadiness($year),
            'staff_readiness'=>$this->clubStaffReadiness($year,$now,$dates['club_open_at']),
            'bank_at_opening'=>$dates['club_open_at']===null?null:$this->scalar("SELECT COUNT(*) FROM portal_bank_accounts WHERE purpose_code='club_fee' AND (year=? OR year IS NULL) AND enabled=1 AND (valid_from IS NULL OR valid_from<=?) AND (valid_until IS NULL OR ?<valid_until)",[$year,$dates['club_open_at']->format('Y-m-d H:i:s.u'),$dates['club_open_at']->format('Y-m-d H:i:s.u')]),
            'intakes'=>$this->scalar('SELECT COUNT(*) FROM portal_club_intakes WHERE year=?',[$year]),
            'correction_deadline_confirmed'=>false,'opening_authorized'=>false,'writes_enabled'=>false];
    }

    /** D06: 担当できる人数と自己承認禁止の影響だけを読む。氏名・内部IDを公開せず、兼任を妨げない。 */
    private function clubStaffReadiness(int $year,\DateTimeImmutable $now,?\DateTimeImmutable $opening):array
    {
        $duties=new \Jmrc\Club\ClubDuties($this->db);$items=[];$ready=true;$openingReady=$opening===null?null:true;
        foreach([
            ['review','','申請の照合・差し戻し'],['record','','請求・入金の記録'],
            ['record','billing.correct','入金の訂正'],['approve','','満額の確認・年度承認'],
        ] as [$duty,$permission,$label]){
            $current=count($duties->actors($duty,$now,$permission));
            $scheduled=$opening===null?null:count($duties->actors($duty,$opening,$permission));
            $ready=$ready&&$current>0;if($opening!==null){$openingReady=$openingReady&&$scheduled>0;}
            $items[]=['label'=>$label,'current_count'=>$current,'at_opening_count'=>$scheduled];
        }
        $approvers=$duties->actors('approve',$now);
        // 承認者が複数なら、申請者本人を除いても1名以上残る。支払済みか等の資格判定とは別に扱う。
        $blocked=count($approvers)>1?0:$this->scalar("SELECT COUNT(*) FROM portal_applications WHERE kind='club' AND year=? AND status='submitted'".(count($approvers)===1?' AND applicant_user_id=?':''),[$year,...$approvers]);
        return ['items'=>$items,'all_duties_available'=>$ready,'all_duties_available_at_opening'=>$openingReady,
            'submitted_without_other_approver'=>$blocked];
    }

    /** D06: 件数だけで準備完了とせず、正式申請と同じ確定料金を年会費・新規入会金とも照合する。 */
    private function clubFeeReadiness(int $year):array
    {
        if($year!==2027){return ['supported'=>false,'ready'=>false,'items'=>[]];}
        $rows=$this->query('SELECT jaf_kind,membership_kind,annual_yen,joining_yen,enabled FROM portal_club_fee_profiles WHERE year=?',[$year])->fetchAll(PDO::FETCH_ASSOC);
        $items=[];$ready=true;
        foreach(ClubFeePolicy::CATEGORIES as $category=>$label){
            if($category==='special_org'){continue;}
            foreach(['regular'=>'正会員','supporting'=>'賛助会員'] as $membership=>$memberLabel){
                if($category==='business'&&$membership==='regular'){continue;}
                $expected=ClubFeePolicy::quote($year,$category,$membership,'new');
                $matches=array_values(array_filter($rows,static fn($r)=>$r['jaf_kind']===$category&&$r['membership_kind']===$membership));
                $r=count($matches)===1?$matches[0]:null;
                $state=!$r?'missing':(!(bool)$r['enabled']?'disabled':((int)$r['annual_yen']===$expected['annual_yen']&&(int)$r['joining_yen']===$expected['joining_yen']?'ready':'mismatch'));
                $ready=$ready&&$state==='ready';
                $items[]=['category'=>$category,'membership'=>$membership,'label'=>$label.'・'.$memberLabel,'state'=>$state,
                    'annual_yen'=>$r===null?null:(int)$r['annual_yen'],'joining_yen'=>$r===null?null:(int)$r['joining_yen'],
                    'expected_annual_yen'=>$expected['annual_yen'],'expected_joining_yen'=>$expected['joining_yen']];
            }
        }
        return ['supported'=>true,'ready'=>$ready,'items'=>$items];
    }

    /**
     * T01: 明示して選んだ料金条件を年会費・入会金の別明細へ変換し、実在クラブの履歴・既存請求と照合する。
     * 履歴が0件でも新規とは断定しない。料金区分を数字コードから推定せず、既存請求も再発行しない。
     */
    public function clubPlan(int $actor,int $club,int $year,string $category,string $membership,string $registration): array
    {
        $this->access($actor);
        if ($club<1 || !$this->scalar('SELECT COUNT(*) FROM portal_clubs WHERE id=?',[$club])) { throw new HttpFailure(404,'対応済みのクラブがありません'); }
        try { $quote=ClubFeePolicy::quote($year,$category,$membership,$registration); }
        catch (\DomainException $error) { throw new HttpFailure(409,$error->getMessage()); }
        catch (\InvalidArgumentException $error) { throw new HttpFailure(422,$error->getMessage()); }
        $lines=[['kind'=>'annual','label'=>'クラブ年会費','amount_yen'=>$quote['annual_yen']]];
        if ($quote['joining_yen']>0) { $lines[]=['kind'=>'joining','label'=>'入会金','amount_yen'=>$quote['joining_yen']]; }
        $prior=$this->query('SELECT year,status FROM portal_club_years WHERE club_id=? AND year<? ORDER BY year DESC',[$club,$year])->fetchAll(PDO::FETCH_ASSOC);
        $current=$this->query('SELECT cy.id,cy.status,ch.invoice_id,ch.amount_yen FROM portal_club_years cy
            LEFT JOIN portal_club_charges ch ON ch.club_year_id=cy.id WHERE cy.club_id=? AND cy.year=?',[$club,$year])->fetch(PDO::FETCH_ASSOC);
        return ['club_id'=>$club,'quote'=>$quote,'lines'=>$lines,'prior_years'=>$prior,'current'=>$current?:null,
            'existing_invoice_amount_matches'=>$current && $current['invoice_id']!==null ? (int)$current['amount_yen']===$quote['total_yen']:null,
            'history_review_required'=>true,'code_mapping_review_required'=>false,'membership_mapping_review_required'=>true,'can_issue'=>false];
    }

    /**
     * T03: 既存entryの開催日・締切日と、明示的なイベント/主催者対応を照合する。
     * 日付だけの旧締切は既存entry同様その日を含める。複数日・不一致・対応未確認は照会可としない。
     */
    public function eventPlan(int $actor,int $legacyId,?\DateTimeImmutable $now=null): array
    {
        $this->access($actor);
        $event=$this->query('SELECT id,event_date,entry_start_date,entry_end_date,organizer_code FROM jmrc_events WHERE id=? AND is_deleted=0',[$legacyId])->fetch(PDO::FETCH_ASSOC);
        if (!$event) { throw new HttpFailure(404,'既存イベントがありません'); }
        $mapped=$this->query('SELECT e.id,e.status,e.starts_at,e.ends_at,cy.club_id FROM portal_events e
            JOIN portal_club_years cy ON cy.id=e.organizer_club_year_id WHERE e.legacy_event_id=?',[$legacyId])->fetch(PDO::FETCH_ASSOC);
        $jst=new \DateTimeZone('Asia/Tokyo');$dates=[];
        foreach (['event_date','entry_end_date'] as $key) {
            $value=$event[$key];$date=is_string($value)?\DateTimeImmutable::createFromFormat('!Y-m-d',$value,$jst):false;
            if (!$date || $date->format('Y-m-d')!==$value) { throw new HttpFailure(409,'既存イベントの日付を確認してください'); }
            $dates[$key]=$date;
        }
        $deadline=$dates['entry_end_date']->modify('+1 day');
        $end=$dates['event_date']->setTime(23,59,59,999999);
        $linked=$mapped ? $this->scalar('SELECT COUNT(*) FROM portal_organizer_links l JOIN clubs c ON c.user_id=l.legacy_club_user_id
            WHERE l.portal_club_id=? AND c.code=?',[$mapped['club_id'],$event['organizer_code']]):0;
        $sameDay=false;
        if ($mapped) {
            $utc=new \DateTimeZone('UTC');
            $start=(new \DateTimeImmutable($mapped['starts_at'],$utc))->setTimezone($jst);
            $last=(new \DateTimeImmutable($mapped['ends_at'],$utc))->modify('-1 microsecond')->setTimezone($jst);
            $sameDay=$start->format('Y-m-d')===$event['event_date'] && $last->format('Y-m-d')===$event['event_date'];
        }
        $mappedReady=$mapped && $mapped['status']==='published' && $sameDay && $linked===1;
        $window=\Jmrc\Events\OrganizerEligibilityPolicy::window(true,$now??new \DateTimeImmutable('now',$jst),$deadline,$end);
        return ['entry_year_policy_ok'=>is_string($event['entry_start_date']) && substr($event['entry_start_date'],0,4)===substr($event['event_date'],0,4),
            'legacy_event_id'=>$legacyId,'event_date'=>$event['event_date'],'entry_end_date'=>$event['entry_end_date'],
            'lookup_from'=>$deadline->format(DATE_ATOM),'lookup_until_exclusive'=>$dates['event_date']->modify('+8 days')->format(DATE_ATOM),
            'event_mapping_confirmed'=>(bool)$mappedReady,'window'=>$mappedReady?$window:'unconfirmed',
            'qualification_basis'=>'query_time','points_basis'=>'application_time','organizer_access_enabled'=>false,
            'reason'=>$mappedReady?'接続確認済み。主催者向けの開放は保留です。':'イベント・主催者・開催日の対応を確認してください。'] ;
    }

    /** T04: 内容を復号せず件数のみ棚卸し。候補は削除命令ではなく、保持記録と未確定の複製を分ける。 */
    public function personalDataInventory(int $actor,int $user): array
    {
        $this->access($actor);
        if ($user<1 || !$this->scalar('SELECT COUNT(*) FROM users WHERE id=?',[$user])) { throw new HttpFailure(404,'既存アカウントがありません'); }
        $definitions=[
            ['プロフィール','candidate','SELECT COUNT(*) FROM portal_profiles WHERE user_id=?'],
            ['ライセンス等の識別番号','candidate','SELECT COUNT(*) FROM portal_identifiers WHERE user_id=?'],
            ['会員番号','candidate','SELECT COUNT(*) FROM portal_member_numbers WHERE user_id=?'],
            ['競技・審判員の申告','candidate','SELECT COUNT(*) FROM portal_membership_declarations d JOIN portal_memberships m ON m.id=d.membership_id WHERE m.user_id=?'],
            ['年度申請の本人・受取人情報（訂正前を含む）','candidate','SELECT COUNT(*) FROM portal_member_profiles p JOIN portal_memberships m ON m.id=p.membership_id WHERE m.user_id=?'],
            ['プロフィール訂正履歴','review','SELECT COUNT(*) FROM portal_profile_changes WHERE user_id=?'],
            ['会員証の照会用記録','review','SELECT COUNT(*) FROM portal_card_tokens t JOIN portal_memberships m ON m.id=t.membership_id WHERE m.user_id=?'],
            ['保険帳票の出力記録','review','SELECT COUNT(*) FROM portal_insurance_export_items i JOIN portal_insurance_requests r ON r.id=i.request_id JOIN portal_memberships m ON m.id=r.membership_id WHERE m.user_id=?'],
            ['共通ログイン用アカウント','keep','SELECT COUNT(*) FROM users WHERE id=?'],
            ['会費の請求記録','keep','SELECT COUNT(*) FROM portal_invoices WHERE payer_user_id=?'],
        ];
        $items=[];foreach ($definitions as [$label,$scope,$sql]) { $items[]=['label'=>$label,'scope'=>$scope,'count'=>$this->scalar($sql,[$user])]; }
        return ['user_id'=>$user,'items'=>$items,'execution_enabled'=>false,
            'external_copies'=>'手元のExcel・CSV、メール添付、バックアップはこの件数に含みません。保存先・担当・期間の確認が必要です。',
            'retained'=>'共通アカウント、既存エントリー、請求・入金・操作ログは保持します。'];
    }

    /** 照会時の資格を再計算する。shadow年度を「未加入」と断定せず、過去のポイント権利は計算しない。 */
    public function latestMembership(int $actor,int $user,?\DateTimeImmutable $now=null): array
    {
        $this->access($actor);
        if ($user<1 || !$this->scalar('SELECT COUNT(*) FROM users WHERE id=?',[$user])) { throw new HttpFailure(404,'既存アカウントがありません'); }
        $now=($now??new \DateTimeImmutable('now',new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'));
        $time=$now->format('Y-m-d H:i:s.u');
        $years=$this->query('SELECT year,source_mode FROM portal_years WHERE valid_from<=? AND ?<valid_until',[$time,$time])->fetchAll(PDO::FETCH_ASSOC);
        $active=null;
        if (count($years)===1 && $years[0]['source_mode']==='portal') {
            $active=false;
            $ids=$this->query('SELECT id FROM portal_memberships WHERE user_id=? AND year=?',[$user,$years[0]['year']])->fetchAll(PDO::FETCH_COLUMN);
            foreach ($ids as $id) { $active=(new \Jmrc\Billing\Eligibility($this->db))->evaluate((int)$id,$now)['active'] || $active; }
        }
        return ['user_id'=>$user,'basis'=>'query_time','checked_at'=>$now->format(DATE_ATOM),'member_active'=>$active,
            'regular_club_active'=>null,'regular_club_reason'=>'正会員・賛助の実データ対応が未確定のため、所属先を数字コードだけで判定しません。',
            'points_recalculated'=>false,'auto_reject'=>false];
    }

    private function query(string $sql,array $args): \PDOStatement { $s=$this->db->prepare($sql);$s->execute($args);return $s; }
    private function scalar(string $sql,array $args): int { return (int)$this->query($sql,$args)->fetchColumn(); }
}
