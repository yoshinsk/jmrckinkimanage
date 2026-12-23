<?php
// Path: src/Billing/BillingService.php
// 機能: 会費の一意請求、事務局/財務の入金確認・逆仕訳と資格再判定を同一取引で行う。
declare(strict_types=1);
namespace Jmrc\Billing;
require_once __DIR__.'/../Mail/ClubActivityMail.php';
use Jmrc\Mail\ClubActivityMail;
use PDO;
use PDOException;
use Jmrc\Auth\HttpFailure;
require_once __DIR__.'/../Club/ClubDuties.php';

require_once __DIR__.'/../Club/ClubOfficeRecords.php';
final class BillingService
{
    // N63。既存の共通ビューを変更せず、返金後の不足分にも同じ入金確認・逆仕訳を適用する。
    private const CHARGES='(SELECT invoice_id,invoice_line_id,amount_yen,membership_id,club_year_id FROM portal_invoice_charge_targets
        UNION ALL SELECT invoice_id,invoice_line_id,amount_yen,NULL,club_year_id FROM portal_refund_shortfalls WHERE invoice_id IS NOT NULL)';
    // N74。個人会員の受付開始だけではTemporaryの支払いを案内しない。設定がなければ保留する。
    public function __construct(private readonly PDO $db,private readonly bool $temporaryPaymentEnabled=false) {}

    /** 年度クラブごとに一件だけ発行。金額は年度・区分のマスターから取得し、仮の金額を採用しない。 */
    public function issueClub(int $actor,int $clubYear): array
    {
        return $this->tx(function (?array &$notice) use ($actor,$clubYear): array {
            $cy=$this->one('SELECT * FROM portal_club_years WHERE id=? FOR UPDATE',[$clubYear])?:throw new HttpFailure(404,'年度クラブがありません');
            $this->actor($actor);$this->permission($actor,'billing.confirm');
            (new \Jmrc\Club\ClubDuties($this->db))->requireDuty($actor,'record');
            $old=$this->one('SELECT invoice_id FROM portal_club_charges WHERE club_year_id=?',[$clubYear]);
            if ($old) { return $this->invoice((int)$old['invoice_id']); }
            $a=$this->one('SELECT status FROM portal_applications WHERE id=? FOR UPDATE',[$cy['application_id']]);
            // 既存承認を取り込んだだけの年度に、会費を再請求しない。移行時の照合を先に行う。
            if ($a['status']==='approved') { throw new HttpFailure(409,'既存年度登録の会費証跡を事務局で照合してください'); }
            if (!in_array($a['status'],['submitted','approved'],true) || !in_array($cy['status'],['pending','approved'],true)) { throw new HttpFailure(409,'現在の状態では請求できません'); }
            if(!\Jmrc\Club\ClubIntakePolicy::enabled()){throw new HttpFailure(503,'クラブ会費の受付は準備中です');}
            \Jmrc\Club\ClubIntakePolicy::requireClubStarted($this->db,$clubYear);
            if (!$this->one("SELECT year FROM portal_years WHERE year=? AND source_mode IN('shadow','portal') AND UTC_TIMESTAMP(6)<valid_until FOR UPDATE",[$cy['year']])) { throw new HttpFailure(409,'年度会費の対象外です'); }
            if (!$this->one('SELECT category_digit FROM portal_club_categories WHERE category_digit=? AND enabled=1',[$cy['category_digit']])) { throw new HttpFailure(422,'クラブ区分を確認してください'); }
            $rules=$this->all("SELECT * FROM portal_fee_rules WHERE year=? AND purpose_code='club_fee' AND member_type=? AND charge_unit='year'
                AND enabled=1 AND valid_from<=UTC_TIMESTAMP(6) AND UTC_TIMESTAMP(6)<valid_until FOR UPDATE",[$cy['year'],'club_'.$cy['category_digit']]);
            $accounts=$this->all("SELECT * FROM portal_bank_accounts WHERE purpose_code='club_fee' AND (year=? OR year IS NULL) AND enabled=1
                AND (valid_from IS NULL OR valid_from<=UTC_TIMESTAMP(6)) AND (valid_until IS NULL OR UTC_TIMESTAMP(6)<valid_until) FOR UPDATE",[$cy['year']]);
            $intake=$this->one("SELECT annual_yen,joining_yen FROM portal_club_intakes WHERE club_year_id=? AND review_state='linked' FOR UPDATE",[$clubYear]);
            if($intake){
                // 先頭6だけで料金を推定しない。確定した申請区分と入会金を固定した一意の合計請求へ接続する。
                $rule=['id'=>null,'amount_yen'=>(int)$intake['annual_yen']+(int)$intake['joining_yen']];
                $description='クラブ会費 '.$cy['year'].'（年会費 '.(int)$intake['annual_yen'].'円・入会金 '.(int)$intake['joining_yen'].'円）';
            }else{
                if (count($rules)!==1 || (int)$rules[0]['amount_yen']<=0) { throw new HttpFailure(422,'年度・クラブ区分の年会費マスターを設定してください'); }
                $rule=$rules[0];$description='正会員クラブ年会費 '.$cy['year'];
            }
            if (count($accounts)!==1) { throw new HttpFailure(422,'クラブ年会費の入金先口座を設定してください'); }
            $bank=$accounts[0];
            // N32: 新規のクラブ請求にも用途別URLを保存する。既発行の請求と入金は書き換えない。
            $url=$bank['payment_url'];
            if($url!==null&&!$this->validPaymentUrl($url)){throw new HttpFailure(422,'クラブ決済URLは認証情報を含まないHTTPSで設定してください');}
            $this->run("INSERT INTO portal_invoices(application_id,invoice_no,payer_club_year_id,status,account_id,account_snapshot_cipher,payment_url_snapshot,idempotency_key,issued_at)
                VALUES(?,?,?,'issued',?,?,?,?,UTC_TIMESTAMP(6))",[$cy['application_id'],'CLUB-'.$cy['year'].'-'.$clubYear,$clubYear,$bank['id'],$bank['details_cipher'],$url,'club:'.$clubYear]);
            $invoice=(int)$this->db->lastInsertId();
            $this->run("INSERT INTO portal_invoice_lines(invoice_id,fee_rule_id,purpose_code,club_year_id,description,quantity,unit_amount_yen,amount_yen)
                VALUES(?,?,'club_fee',?,?,1,?,?)",[$invoice,$rule['id'],$clubYear,$description,$rule['amount_yen'],$rule['amount_yen']]);$line=(int)$this->db->lastInsertId();
            $this->run('INSERT INTO portal_club_charges(club_year_id,invoice_id,invoice_line_id,amount_yen) VALUES(?,?,?,?)',[$clubYear,$invoice,$line,$rule['amount_yen']]);
            $notice=[$actor,'invoice','year',$clubYear,$invoice,$invoice];
            $this->record($actor,'INVOICED',['membership_id'=>null,'club_year_id'=>$clubYear],'invoice:'.$invoice);return $this->invoice($invoice);
        });
    }

    /** N30: 期限超過の入会金だけを別請求で発行する。年度行のロックと一意制約で再送・同時実行を保護する。 */
    public function issueClubJoining(int $actor,int $clubYear,?\DateTimeImmutable $at=null):array
    {
        return $this->tx(function(?array &$notice)use($actor,$clubYear,$at):array{
            $cy=$this->one('SELECT * FROM portal_club_years WHERE id=? FOR UPDATE',[$clubYear])?:throw new HttpFailure(404,'年度クラブがありません');
            $this->actor($actor);$this->permission($actor,'billing.confirm');
            (new \Jmrc\Club\ClubDuties($this->db))->requireDuty($actor,'record');
            if(!\Jmrc\Club\ClubIntakePolicy::enabled()){throw new HttpFailure(503,'クラブ会費の受付は準備中です');}
            $base=$this->one('SELECT invoice_id FROM portal_club_charges WHERE club_year_id=?',[$clubYear])?:throw new HttpFailure(409,'先に元の年会費請求を発行してください');
            $prior=$this->one('SELECT invoice_id FROM portal_club_joining_charges WHERE club_year_id=?',[$clubYear]);
            if($prior){return $this->invoice((int)$prior['invoice_id']);}
            \Jmrc\Club\ClubIntakePolicy::requireClubStarted($this->db,$clubYear);
            $app=$this->one('SELECT status FROM portal_applications WHERE id=? FOR UPDATE',[$cy['application_id']]);
            $year=$this->one('SELECT source_mode,valid_until FROM portal_years WHERE year=?',[$cy['year']]);
            $now=$at??new \DateTimeImmutable('now',new \DateTimeZone('UTC'));
            if(!in_array($app['status'],['submitted','approved'],true)||!in_array($cy['status'],['pending','approved'],true)||!in_array($year['source_mode'],['shadow','portal'],true)||$year['valid_until']<=$now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u')){throw new HttpFailure(409,'この年度登録へ追加請求できません');}
            $rule=(new \Jmrc\Club\ClubRenewalPayment($this->db))->evaluate($clubYear,$now);$amount=$rule['joining_required_yen'];
            if($rule['renewal_review_required']){throw new HttpFailure(409,'期限内の入金を期限後に訂正したため、入会金の扱いは事務局の確認待ちです');}
            if($amount<=0){throw new HttpFailure(409,'更新期限前または期限内の全額入金確認済みのため、追加請求はありません');}
            $original=$this->invoice((int)$base['invoice_id']);
            if(!in_array($original['status'],['issued','finalized'],true)){throw new HttpFailure(409,'元の請求の状態を確認してください');}
            // 元の請求時の口座を継承する。支払済みの年会費を削除・再請求・自動振替しない。
            $bank=$this->one('SELECT account_snapshot_cipher,payment_url_snapshot FROM portal_invoices WHERE id=?',[$base['invoice_id']]);
            $this->run("INSERT INTO portal_invoices(application_id,invoice_no,payer_club_year_id,status,account_id,account_snapshot_cipher,payment_url_snapshot,idempotency_key,issued_at) VALUES(?,?,?,'issued',?,?,?,?,UTC_TIMESTAMP(6))",[$cy['application_id'],'CLUB-JOIN-'.$cy['year'].'-'.$clubYear,$clubYear,$original['account_id'],$bank['account_snapshot_cipher'],$original['payment_url_snapshot'],'club-joining:'.$clubYear]);$invoice=(int)$this->db->lastInsertId();
            $this->run("INSERT INTO portal_invoice_lines(invoice_id,purpose_code,club_year_id,description,quantity,unit_amount_yen,amount_yen) VALUES(?,'club_fee',?,?,1,?,?)",[$invoice,$clubYear,'更新期限超過の入会金 '.$cy['year'].'（元請求 '.$original['invoice_no'].'）',$amount,$amount]);$line=(int)$this->db->lastInsertId();
            $this->run('INSERT INTO portal_club_joining_charges(club_year_id,invoice_id,invoice_line_id,amount_yen) VALUES(?,?,?,?)',[$clubYear,$invoice,$line,$amount]);
            (new \Jmrc\Club\ClubService($this->db))->refresh($clubYear);
            $notice=[$actor,'invoice','year',$clubYear,$invoice,$invoice];
            $this->record($actor,'JOINING_INVOICED',['membership_id'=>null,'club_year_id'=>$clubYear],'joining-invoice:'.$invoice);
            return $this->invoice($invoice);
        });
    }

    /** 本人/会計担当が請求を発行。マスター未設定・重複・entry既存会費は確認が済むまで停止。 */
    public function issue(int $actor,int $member): array
    {
        return $this->tx(function () use ($actor,$member): array {
            $m=$this->member($member);
            $this->actor($actor);
            if ($actor!==(int)$m['user_id']) { $this->permission($actor,'billing.confirm'); }
            $old=$this->charge($member);
            if ($old) { return $this->invoice($old['invoice_id']); }
            $application=$this->one('SELECT status FROM portal_applications WHERE id=? FOR UPDATE',[$m['application_id']]);
            if (!in_array($application['status'],['submitted','approved'],true) || $m['status']==='suspended') { throw new HttpFailure(409,'現在の申請状態では請求できません'); }
            // 別年度が受付中でも、この申請の年度が開始前なら新しい請求を作らない。
            $year=$this->one("SELECT year FROM portal_years WHERE year=? AND source_mode='portal'
                AND member_self_open_at<=UTC_TIMESTAMP(6) AND UTC_TIMESTAMP(6)<valid_until FOR UPDATE",[$m['year']]);
            if (!$year) { throw new HttpFailure(409,'この年度の会費は受付対象外です'); }
            if ($m['member_type']==='temporary') {
                if(!$this->temporaryPaymentEnabled){
                    throw new HttpFailure(409,'Temporaryの支払方法は未定です。請求は発行していません。');
                }
                $event=$this->one("SELECT participation_date FROM portal_events WHERE id=? AND status='published' FOR UPDATE",[$m['event_id']]);
                $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tokyo')))->format('Y-m-d');
                if (!$event || $event['participation_date']!==$m['participation_date'] || $event['participation_date']<$today) { throw new HttpFailure(409,'終了・中止・変更されたイベントの請求はできません'); }
            }
            $legacy=$this->one("SELECT f.id FROM jmrc_entry_fees f JOIN jmrc_entries e ON e.id=f.entry_id
                JOIN jmrc_events ev ON ev.id=e.event_id WHERE e.user_id=? AND YEAR(ev.event_date)=?
                AND (f.item_name LIKE 'JMRC個人入会金%' OR f.item_name LIKE 'JMRC個人会員費%') AND f.amount>0 LIMIT 1 FOR UPDATE",[$m['user_id'],$m['year']]);
            if ($legacy) { throw new HttpFailure(409,'既存entryに会費明細があります。事務局で照合してください'); }
            $rules=$this->all("SELECT * FROM portal_fee_rules WHERE year=? AND purpose_code='membership_fee' AND member_type=?
                AND enabled=1 AND valid_from<=UTC_TIMESTAMP(6) AND UTC_TIMESTAMP(6)<valid_until FOR UPDATE",[$m['year'],$m['member_type']]);
            if (count($rules)!==1 || (int)$rules[0]['amount_yen']<=0
                || $rules[0]['charge_unit']!==($m['member_type']==='general'?'year':'event')) {
                throw new HttpFailure(422,'年度会費マスターを確認してください');
            }
            $accounts=$this->all("SELECT * FROM portal_bank_accounts WHERE purpose_code='membership_fee' AND (year=? OR year IS NULL)
                AND enabled=1 AND (valid_from IS NULL OR valid_from<=UTC_TIMESTAMP(6))
                AND (valid_until IS NULL OR UTC_TIMESTAMP(6)<valid_until) FOR UPDATE",[$m['year']]);
            if (count($accounts)!==1) { throw new HttpFailure(422,'入金先口座マスターを確認してください'); }
            $rule=$rules[0];$account=$accounts[0];$key='membership:'.$member;
            // テスト32。個人会費のURLは2,000円専用。Temporaryや別金額の請求には転用しない。
            $url=$m['member_type']==='general'&&(int)$rule['amount_yen']===2000?$account['payment_url']:null;
            if($url!==null&&!$this->validPaymentUrl($url)){throw new HttpFailure(422,'個人会費の決済URLは認証情報を含まないHTTPSで設定してください');}
            $this->run("INSERT INTO portal_invoices(application_id,invoice_no,payer_user_id,status,account_id,account_snapshot_cipher,payment_url_snapshot,idempotency_key,issued_at)
                VALUES (?,?,?,'issued',?,?,?,?,UTC_TIMESTAMP(6))",[$m['application_id'],'JMRC-'.$m['year'].'-'.$member,$m['user_id'],$account['id'],$account['details_cipher'],$url,$key]);
            $invoice=(int)$this->db->lastInsertId();
            $this->run("INSERT INTO portal_invoice_lines(invoice_id,fee_rule_id,purpose_code,membership_id,description,quantity,unit_amount_yen,amount_yen)
                VALUES (?,?,'membership_fee',?,?,1,?,?)",[$invoice,$rule['id'],$member,$m['member_type'].'会費 '.$m['year'],$rule['amount_yen'],$rule['amount_yen']]);
            $line=(int)$this->db->lastInsertId();
            $this->run('INSERT INTO portal_membership_charges(membership_id,invoice_id,invoice_line_id,amount_yen) VALUES (?,?,?,?)',[$member,$invoice,$line,$rule['amount_yen']]);
            $this->audit($actor,'MEMBERSHIP_INVOICED',$member,'invoice:'.$invoice);
            return $this->invoice($invoice);
        });
    }

    /** 入金確認と必要額の充当。過入金は未充当残で保持し、別請求/返金へ自動で移さない。 */
    public function confirm(int $actor,int $invoice,int $amount,string $reference,string $operation,?string $receivedOn=null,?string $passbook=null): array
    {
        // 旧呼出しの確認時刻記録を維持し、新画面の銀行入金日だけを日本時間0時として明示保存する。
        $receivedAt=$receivedOn===null?null:$this->receivedAt($receivedOn);
        return $this->tx(function (?array &$notice) use ($actor,$invoice,$amount,$reference,$operation,$receivedAt,$passbook,$receivedOn): array {
            if($passbook!==null&&($receivedOn===null||\Jmrc\Club\ClubOfficeRecords::day($passbook)<$receivedOn)){
                throw new HttpFailure(422,'通帳の確認日は入金日以降にしてください。');
            }
            $ch=$this->lockInvoice($invoice);$this->actor($actor);$this->permission($actor,'billing.confirm');$this->clubRecorder($actor,$ch,'billing.confirm');
            if ($amount<=0 || $amount>1000000000 || !preg_match('/^[A-Za-z0-9_.:-]{1,100}$/D',$reference)) { throw new HttpFailure(422,'入金額と取引番号を確認してください'); }
            $this->key($operation);
            $prior=$this->one('SELECT * FROM portal_allocations WHERE operation_key=?',[$operation]);
            if ($prior) {
                $p=$this->one('SELECT * FROM portal_payments WHERE id=?',[$prior['payment_id']]);
                if ((int)$prior['invoice_line_id']!==(int)$ch['invoice_line_id'] || (int)$p['amount_yen']!==$amount || $p['source_key']!==$reference || ($passbook!==null&&$p['passbook_on']!==$passbook) || ($receivedAt!==null&&$p['received_at']!==$receivedAt)) { throw new HttpFailure(409,'処理キーが別の入金で使用済みです'); }
                return $this->invoice($invoice);
            }
            $i=$this->invoice($invoice);
            if (!in_array($i['status'],['issued','finalized'],true) || $i['balance_yen']<=0) { throw new HttpFailure(409,'この請求は追加入金の充当対象ではありません'); }
            // source_keyは振込名義のIDではなく、担当者が確認した銀行取引を識別する番号。
            if ($this->one("SELECT id FROM portal_payments WHERE account_id=? AND source_type='manual' AND source_key=?",[$i['account_id'],$reference])) { throw new HttpFailure(409,'この銀行取引は登録済みです'); }
            $this->run("INSERT INTO portal_payments(account_id,source_type,source_key,received_at,amount_yen,payer_name_cipher,status,confirmed_by,confirmed_at,passbook_on)
                VALUES (?,'manual',?,COALESCE(?,UTC_TIMESTAMP(6)),?,'','confirmed',?,UTC_TIMESTAMP(6),?)",[$i['account_id'],$reference,$receivedAt,$amount,$actor,$passbook]);
            $payment=(int)$this->db->lastInsertId();
            $allocated=min($amount,$i['balance_yen']);
            $this->run('INSERT INTO portal_allocations(payment_id,invoice_line_id,amount_yen,operation_key,created_by) VALUES (?,?,?,?,?)',[$payment,$ch['invoice_line_id'],$allocated,$operation,$actor]);
            $this->synchronize($ch['membership_id']===null?null:(int)$ch['membership_id'],$invoice);
            $this->record($actor,'PAYMENT_CONFIRMED',$ch,$operation);
            if($ch['club_year_id']!==null){$notice=[$actor,'payment','year',(int)$ch['club_year_id'],$payment,$invoice];}
            return $this->invoice($invoice)+['payment_id'=>$payment,'unallocated_yen'=>$amount-$allocated];
        });
    }

    /** 銀行CSVの確認済み明細だけを外側の取引内で充当。新しい実入金をここでは作らない。 */
    public function confirmImported(int $actor,int $invoice,int $payment,string $operation): array
    {
        if(!$this->db->inTransaction() || !preg_match('/^yucho:[1-9][0-9]*$/D',$operation)){throw new \LogicException('Bank transaction required');}
        $ch=$this->lockInvoice($invoice);$this->actor($actor);$this->permission($actor,'billing.confirm');$this->clubRecorder($actor,$ch,'billing.confirm');
        $p=$this->one("SELECT * FROM portal_payments WHERE id=? AND source_type='bank_csv' AND status='pending' FOR UPDATE",[$payment]);$i=$this->invoice($invoice);
        if(!$p || (int)$p['account_id']!==(int)$i['account_id'] || (int)$p['amount_yen']<=0 || (int)$p['amount_yen']>1000000000
            || !in_array($i['status'],['issued','finalized'],true) || $i['balance_yen']<=0){throw new HttpFailure(409,'入金・請求の最新状態を確認してください');}
        $amount=min((int)$p['amount_yen'],$i['balance_yen']);
        $this->run("UPDATE portal_payments SET status='confirmed',confirmed_by=?,confirmed_at=UTC_TIMESTAMP(6),row_version=row_version+1 WHERE id=?",[$actor,$payment]);
        $this->run('INSERT INTO portal_allocations(payment_id,invoice_line_id,amount_yen,operation_key,created_by) VALUES(?,?,?,?,?)',[$payment,$ch['invoice_line_id'],$amount,$operation,$actor]);
        $this->synchronize($ch['membership_id']===null?null:(int)$ch['membership_id'],$invoice);$this->record($actor,'PAYMENT_CONFIRMED',$ch,$operation);
        return $this->invoice($invoice)+['payment_id'=>$payment,'unallocated_yen'=>(int)$p['amount_yen']-$amount];
    }

    /** 確定後の記録修正。元行と同額/同対象の逆仕訳だけを追加し、元データや返金を作らない。 */
    public function reverse(int $actor,int $allocation,string $operation,string $reason): array
    {
        $original=$this->one('SELECT al.*,ch.invoice_id FROM portal_allocations al JOIN '.self::CHARGES.' ch ON ch.invoice_line_id=al.invoice_line_id WHERE al.id=?',[$allocation]);
        if (!$original) { throw new HttpFailure(404,'対象入金がありません'); }
        return $this->tx(function () use ($actor,$allocation,$operation,$reason,$original): array {
            $ch=$this->lockInvoice((int)$original['invoice_id']);$this->actor($actor);$this->permission($actor,'billing.correct');$this->clubRecorder($actor,$ch,'billing.correct');$this->key($operation);
            if (trim($reason)==='' || strlen($reason)>1500) { throw new HttpFailure(422,'修正理由を入力してください'); }
            $row=$this->one('SELECT * FROM portal_allocations WHERE id=? FOR UPDATE',[$allocation]);
            $this->one('SELECT id FROM portal_payments WHERE id=? FOR UPDATE',[$row['payment_id']]);
            if ((int)$row['amount_yen']<=0 || $row['reverses_id']!==null) { throw new HttpFailure(409,'逆仕訳は元の正の充当に対して実行してください'); }
            $prior=$this->one('SELECT * FROM portal_allocations WHERE operation_key=?',[$operation]);
            if ($prior) {
                if ((int)$prior['reverses_id']!==$allocation || $prior['reason']!==$reason) { throw new HttpFailure(409,'処理キーは別の修正で使用済みです'); }
                return $this->invoice((int)$ch['invoice_id']);
            }
            $this->run('INSERT INTO portal_allocations(payment_id,invoice_line_id,amount_yen,operation_key,reverses_id,created_by,reason) VALUES (?,?,?,?,?,?,?)',[$row['payment_id'],$row['invoice_line_id'],-(int)$row['amount_yen'],$operation,$allocation,$actor,$reason]);
            $this->synchronize($ch['membership_id']===null?null:(int)$ch['membership_id'],(int)$ch['invoice_id']);
            $this->record($actor,'PAYMENT_REVERSED',$ch,$operation);
            return $this->invoice((int)$ch['invoice_id']);
        });
    }

    /** 口座情報をJSONには返さず、支払う本人の画面でだけ復号する。 */
    public function readInvoiceForTransfer(int $actor,int $invoice,array $config):?string
    {
        // 必ず請求の閲覧権限を再確認。個人請求の残額があるときだけ発行時の原文を表示する。
        $item=$this->read($actor,$invoice);
        if($item['payment_held']||(int)$item['payer_user_id']!==$actor||!$item['membership_id']||$item['status']!=='issued'||!$item['balance_yen']){return null;}
        $bank=$this->one("SELECT account_id,account_snapshot_cipher FROM portal_invoices WHERE id=? AND status='issued'",[$invoice]);
        if(!$bank){return null;}
        $text=self::transferDetails((int)$bank['account_id'],$bank['account_snapshot_cipher'],$config);
        return $text===null?null:str_replace('【保険料振込先】','【請求額の振込先】',$text);
    }

    /** 準備確認と実際の案内で同じ読取条件を使う。平文や別の口座での代用はしない。 */
    public static function transferDetails(int $account,?string $cipher,array $config):?string
    {
        if(!str_starts_with($cipher??'','gcm1:')){return null;}
        try{
            $plain=(new \Jmrc\Card\SecretBox($config['data_key']??null))->open($cipher,'jmrc:bank-account:v1:'.$account);
            return trim($plain)===''?null:$plain;
        }catch(HttpFailure){return null;}
    }

    /** 本人・担当権限を確認し、最新の入金と資格を読み直す。 */
    public function read(int $actor,int $invoice): array
    {
        $row=$this->invoice($invoice);$this->actor($actor);
        if ($row['club_year_id']!==null) {
            $cy=$this->one('SELECT club_id FROM portal_club_years WHERE id=?',[$row['club_year_id']]);$this->clubAccess($actor,(int)$cy['club_id']);
        } elseif ($actor!==(int)$row['payer_user_id']) { $this->permission($actor,'billing.confirm'); }
        unset($row['account_snapshot_cipher']);
        $row['allocations']=$this->all('SELECT id,payment_id,amount_yen,reverses_id,created_at FROM portal_allocations WHERE invoice_line_id=? ORDER BY id',[$row['invoice_line_id']]);
        $state=$row['club_year_id']!==null?(new \Jmrc\Club\ClubEligibility($this->db))->evaluate((int)$row['club_year_id']):(new Eligibility($this->db))->evaluate((int)$row['membership_id']);
        return $row+['eligibility'=>$state];
    }

    /** 訂正後の未充当残を、同じ入金者の同一請求へ再充当する。別人・別口座へは移さない。 */
    public function reallocate(int $actor,int $invoice,int $payment,int $amount,string $operation): array
    {
        return $this->allocateRemainder($actor,$invoice,$payment,$amount,$operation,false);
    }

    /** N38: 同一年度クラブ・同一口座の元年会費と追加入会金に限り、確認済み入金の残額を手動充当する。 */
    public function splitClubPayment(int $actor,int $invoice,int $payment,int $amount,string $operation):array
    {
        return $this->allocateRemainder($actor,$invoice,$payment,$amount,$operation,true);
    }

    /** 既存の再充当と分割で、ロック順・残額検証・監査を共有する。入金自体は増やさない。 */
    private function allocateRemainder(int $actor,int $invoice,int $payment,int $amount,string $operation,bool $split):array
    {
        return $this->tx(function (?array &$notice) use ($actor,$invoice,$payment,$amount,$operation,$split): array {
            $ch=$this->lockInvoice($invoice);$this->actor($actor);$this->permission($actor,'billing.correct');$this->clubRecorder($actor,$ch,'billing.correct');$this->key($operation);
            $p=$this->one("SELECT * FROM portal_payments WHERE id=? AND status='confirmed' FOR UPDATE",[$payment]);
            $i=$this->invoice($invoice);
            if($split){
                if(!\Jmrc\Club\ClubIntakePolicy::enabled()){throw new HttpFailure(503,'クラブ会費の受付は準備中です');}
                $pair=$ch['club_year_id']===null?[]:$this->all('SELECT ch.invoice_id,ch.invoice_line_id,i.account_id FROM portal_invoice_charge_targets ch JOIN portal_invoices i ON i.id=ch.invoice_id WHERE ch.club_year_id=? AND (EXISTS(SELECT 1 FROM portal_club_charges c WHERE c.club_year_id=ch.club_year_id AND c.invoice_id=ch.invoice_id) OR EXISTS(SELECT 1 FROM portal_club_joining_charges c WHERE c.club_year_id=ch.club_year_id AND c.invoice_id=ch.invoice_id))',[$ch['club_year_id']]);
                $lines=array_column($pair,'invoice_line_id');
                $samePair=count($pair)===2&&count(array_unique(array_column($pair,'account_id')))===1;
                $linked=$samePair&&$this->one('SELECT id FROM portal_allocations WHERE payment_id=? AND invoice_line_id IN (?,?) AND amount_yen>0',[$payment,...$lines]);
                $outside=$samePair&&$this->one('SELECT id FROM portal_allocations WHERE payment_id=? AND invoice_line_id NOT IN (?,?)',[$payment,...$lines]);
                if(!$p||(int)$p['account_id']!==(int)$i['account_id']||!$linked||$outside||!in_array($ch['invoice_line_id'],$lines,true)){throw new HttpFailure(409,'同じクラブ・年度・口座の年会費と追加入会金の2請求だけに分けられます');}
            }elseif(!$p || (int)$p['account_id']!==(int)$i['account_id'] || !$this->one('SELECT id FROM portal_allocations WHERE payment_id=? AND invoice_line_id=? AND amount_yen>0',[$payment,$ch['invoice_line_id']])) { throw new HttpFailure(409,'元の請求への再充当のみ可能です'); }
            $old=$this->one('SELECT * FROM portal_allocations WHERE operation_key=?',[$operation]);
            if ($old) {
                if ((int)$old['payment_id']!==$payment || (int)$old['invoice_line_id']!==(int)$ch['invoice_line_id'] || (int)$old['amount_yen']!==$amount) { throw new HttpFailure(409,'処理キーが使用済みです'); }
                return $this->invoice($invoice);
            }
            $used=$this->one('SELECT COALESCE(SUM(amount_yen),0) AS amount FROM portal_allocations WHERE payment_id=?',[$payment]);
            // 返金済み・処理中の金額を別の請求に分割しない。元の請求の逆仕訳・復元は従来どおり。
            $reserved=$this->one("SELECT COALESCE(SUM(amount_yen),0) AS amount FROM portal_refunds WHERE payment_id=? AND status<>'rejected'",[$payment]);
            if ($amount<=0 || $amount>(int)$p['amount_yen']-(int)$used['amount']-($split?(int)$reserved['amount']:0) || $amount>$i['balance_yen'] || !in_array($i['status'],['issued','finalized'],true)) { throw new HttpFailure(422,'未充当残と請求残額の範囲で指定してください'); }
            $this->run('INSERT INTO portal_allocations(payment_id,invoice_line_id,amount_yen,operation_key,created_by) VALUES (?,?,?,?,?)',[$payment,$ch['invoice_line_id'],$amount,$operation,$actor]);
            $this->synchronize($ch['membership_id']===null?null:(int)$ch['membership_id'],$invoice);$this->record($actor,$split?'PAYMENT_SPLIT':'PAYMENT_REALLOCATED',$ch,$operation);
            // 分割・再充当で満額になる場合も承認待ちを確認する。元の入金メールは再送しない。
            if($ch['club_year_id']!==null){$notice=[$actor,'allocation','year',(int)$ch['club_year_id'],$payment,$invoice];}
            return $this->invoice($invoice);
        });
    }

    /** サービス内のロック順は会員→請求→充当。必要額は発行時点のchargeから取得。 */
    private function lockInvoice(int $id): array
    {
        $ch=$this->one('SELECT * FROM '.self::CHARGES.' AS targets WHERE invoice_id=?',[$id]);
        if (!$ch) { throw new HttpFailure(404,'会費請求がありません'); }
        if ($ch['club_year_id']!==null) { $this->one('SELECT id FROM portal_club_years WHERE id=? FOR UPDATE',[$ch['club_year_id']]); }
        else { $this->member((int)$ch['membership_id']); }
        $this->one('SELECT id FROM portal_invoices WHERE id=? FOR UPDATE',[$id]);
        return $ch;
    }
    private function member(int $id): array
    {
        return $this->one('SELECT * FROM portal_memberships WHERE id=? FOR UPDATE',[$id]) ?: throw new HttpFailure(404,'会員申請がありません');
    }
    private function charge(int $id): array|false { return $this->one('SELECT * FROM portal_membership_charges WHERE membership_id=?',[$id]); }
    private function invoice(int $id): array
    {
        $row=$this->one("SELECT i.*,ch.membership_id,ch.club_year_id,ch.invoice_line_id,ch.amount_yen,m.member_type,
            COALESCE((SELECT SUM(al.amount_yen) FROM portal_allocations al JOIN portal_payments p ON p.id=al.payment_id
                WHERE al.invoice_line_id=ch.invoice_line_id AND p.status='confirmed'),0) AS paid_yen
            FROM portal_invoices i JOIN ".self::CHARGES." ch ON ch.invoice_id=i.id LEFT JOIN portal_memberships m ON m.id=ch.membership_id WHERE i.id=?",[$id]);
        if (!$row) { throw new HttpFailure(404,'会費請求がありません'); }
        // 発行済みの明細と入金履歴は保持し、保留中はHTML・JSONのどちらにも決済先を出さない。
        $row['payment_held']=$row['member_type']==='temporary'&&!$this->temporaryPaymentEnabled;
        unset($row['member_type']);
        if($row['payment_held']){$row['payment_url_snapshot']=null;}
        // N32: 用途別に発行時保存したURLを返す。現在の口座URLで過去請求を補完しない。
        if($row['payment_url_snapshot']!==null&&!$this->validPaymentUrl($row['payment_url_snapshot'])){$row['payment_url_snapshot']=null;}
        $row['balance_yen']=max(0,(int)$row['amount_yen']-(int)$row['paid_yen']);
        unset($row['account_snapshot_cipher']);
        return $row;
    }
    private function synchronize(?int $member,int $invoice): void
    {
        $i=$this->invoice($invoice);
        $this->run('UPDATE portal_invoices SET status=?,finalized_at=?,row_version=row_version+1 WHERE id=?',[$i['balance_yen']===0?'finalized':'issued',$i['balance_yen']===0?gmdate('Y-m-d H:i:s'):null,$invoice]);
        if ($member!==null) { (new Eligibility($this->db))->refresh($member); }
        else { (new \Jmrc\Club\ClubService($this->db))->refresh((int)$i['club_year_id']); }
    }
    /** 個人会費と同じ台帳を使い、監査の対象種別だけをクラブ年度へ切り替える。 */
    private function record(int $actor,string $action,array $target,string $key): void
    {
        if ($target['membership_id']!==null) { $this->audit($actor,'MEMBERSHIP_'.$action,(int)$target['membership_id'],$key);return; }
        $action='CLUB_'.$action;$id=(int)$target['club_year_id'];
        $this->run("INSERT INTO portal_audit_events(actor_user_id,action,entity_type,entity_id,request_id,changes_redacted,occurred_at) VALUES (?,?,'club_year',?,?,'{}',UTC_TIMESTAMP(6))",[$actor,$action,$id,bin2hex(random_bytes(16))]);
        $this->run("INSERT INTO portal_outbox(event_key,event_type,entity_id,payload_minimal) VALUES (?,?,?,'{}')",[$action.':'.$key,$action,$id]);
    }
    /** クラブ請求だけに新しい担当分担を適用し、個人会費の既存権限と二重請求防止は維持する。 */
    private function clubRecorder(int $actor,array $charge,string $permission):void
    {
        if($charge['club_year_id']!==null){(new \Jmrc\Club\ClubDuties($this->db))->requireDuty($actor,'record',$permission);}
    }
    /** 本人は自クラブの請求を参照し、事務局・承認者は既存の業務権限で確認する。 */
    private function clubAccess(int $actor,int $club): void
    {
        $this->actor($actor);
        try { (new \Jmrc\Club\ClubService($this->db))->requireAccess($actor,$club); }
        catch(HttpFailure $e) { if($e->status!==403) { throw $e; }$this->permission($actor,'billing.confirm'); }
    }
    private function actor(int $id): void
    {
        if (!$this->one("SELECT u.id FROM users u JOIN portal_account_controls c ON c.user_id=u.id WHERE u.id=? AND u.email_verified=1 AND c.status='active'",[$id])) { throw new HttpFailure(401,'ログイン状態を確認してください'); }
    }
    private function permission(int $id,string $permission): void
    {
        if (!$this->one("SELECT g.id FROM portal_user_role_grants g JOIN portal_role_permissions p ON p.role_id=g.role_id JOIN portal_roles r ON r.id=g.role_id
            WHERE g.user_id=? AND p.permission_code=? AND g.scope_type='global' AND r.code IN ('OFFICE','FINANCE','COMMITTEE','APPROVER') AND g.status='active'
            AND (g.approved_by IS NOT NULL OR g.bootstrap_approval_ref IS NOT NULL) AND g.revoked_at IS NULL AND g.valid_from<=UTC_TIMESTAMP(6)
            AND (g.valid_until IS NULL OR UTC_TIMESTAMP(6)<g.valid_until) LIMIT 1 FOR UPDATE",[$id,$permission])) { throw new HttpFailure(403,'事務局または財務の会計権限が必要です'); }
    }
    /** 銀行明細の日付と確認担当者の処理時刻を区別する。実在しない日付・未来日を推測補正しない。 */
    private function receivedAt(string $day):string
    {
        $zone=new \DateTimeZone('Asia/Tokyo');$d=\DateTimeImmutable::createFromFormat('!Y-m-d',$day,$zone);
        if(!$d||$d->format('Y-m-d')!==$day||$day>(new \DateTimeImmutable('now',$zone))->format('Y-m-d')){throw new HttpFailure(422,'銀行明細の実際の入金日を確認してください');}
        return $d->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
    /** 口座由来でもURLを信頼せず、過去の保存値も同じ条件で検査する。外部通信は行わない。 */
    private function validPaymentUrl(string $url):bool
    {
        $parts=parse_url($url);
        return filter_var($url,FILTER_VALIDATE_URL)!==false&&$parts&&($parts['scheme']??'')==='https'&&!empty($parts['host'])&&!isset($parts['user'])&&!isset($parts['pass'])&&!preg_match('/[\x00-\x20\x7f\\\\]/',$url);
    }
    private function key(string $key): void { if (!preg_match('/^[a-f0-9]{32,64}$/D',$key)) { throw new HttpFailure(422,'処理キーが不正です'); } }
    private function audit(int $actor,string $action,int $member,string $key): void
    {
        $this->run("INSERT INTO portal_audit_events(actor_user_id,action,entity_type,entity_id,request_id,changes_redacted,occurred_at) VALUES (?,?,'membership',?,?,'{}',UTC_TIMESTAMP(6))",[$actor,$action,$member,bin2hex(random_bytes(16))]);
        $this->run("INSERT INTO portal_outbox(event_key,event_type,entity_id,payload_minimal) VALUES (?,?,?,'{}')",[$action.':'.$key,$action,$member]);
    }
    private function run(string $sql,array $values): \PDOStatement { $st=$this->db->prepare($sql);$st->execute($values);return $st; }
    private function one(string $sql,array $values): array|false { return $this->run($sql,$values)->fetch(PDO::FETCH_ASSOC); }
    private function all(string $sql,array $values): array { return $this->run($sql,$values)->fetchAll(PDO::FETCH_ASSOC); }
    private function tx(callable $fn): array
    {
        if ($this->db->inTransaction()) { throw new \LogicException('Independent billing transaction required'); }
        for ($i=0;$i<3;$i++) {
            // 会員ロック待機前の照会で古いREPEATABLE READスナップショットを作らない。
            // 同じ請求の待機者は、先行取引が確定した充当額を必ず読み直す。
            $this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $this->db->beginTransaction();
            try { $notice=null;
                $row=$fn($notice);
                $this->db->commit();
                // 再試行は新しい通知枠で開始し、コミット後に確定した1件だけを送る。
                if($notice!==null){ClubActivityMail::send($this->db,...$notice);}
                return $row; }
            catch (\Throwable $e) {
                if ($this->db->inTransaction()) { $this->db->rollBack(); }
                if ($e instanceof PDOException) {
                    $code=(int)($e->errorInfo[1]??0);
                    if (in_array($code,[1205,1213],true) && $i<2) { usleep(20000*($i+1));continue; }
                    if ($code===1062) { throw new HttpFailure(409,'請求または入金処理が重複しています'); }
                }
                throw $e;
            }
        }
        throw new HttpFailure(503,'会計処理を再度お試しください');
    }
}
