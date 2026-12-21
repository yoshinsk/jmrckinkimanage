<?php
// Path: src/Card/CardService.php
// 機能: General本人の会員証・不透明QRを発行し、公開照会には有効時だけ氏名・会員番号を返す。
declare(strict_types=1);
namespace Jmrc\Card;
use PDO;
use PDOException;
use Jmrc\Auth\HttpFailure;
use Jmrc\Billing\Eligibility;
final class CardService
{
    public function __construct(private readonly PDO $db,private readonly array $config) {}

    /** 所属承認サービスの取引内専用。新QRは発行せず、既存番号の履歴と旧QR失効を原子的に保存する。 */
    public function replaceNumberForClubChange(int $actor,int $member): void
    {
        if (!$this->db->inTransaction()) { throw new \LogicException('Affiliation transaction required'); }
        $next=$this->run("SELECT id FROM portal_affiliations WHERE membership_id=? AND status='approved' AND valid_until IS NULL AND decided_by=?",[$member,$actor])->fetchColumn();
        if (!$next) { throw new HttpFailure(409,'所属変更の承認を確認してください'); }
        $n=$this->number($member);
        if (!$n) { return; } // 未発行者は本人の初回発行時に変更先コードを利用する。
        $basis=$this->basis($member);$box=$this->box();
        // 所属以外の採番元が同時に変わっていたら、この承認でライセンス訂正まで追認しない。
        $original=$basis;$original['club_year_id']=$n['club_year_id'];
        $original['display_code']=$n['club_year_id']===null?'000000':$this->run('SELECT display_code FROM portal_club_years WHERE id=?',[$n['club_year_id']])->fetchColumn();
        if (!$this->matches($n,$original,$this->fingerprint($original,$box))) { throw new HttpFailure(409,'所属以外の採番元に変更があります。事務局へ確認してください'); }
        if ((int)$n['club_year_id']===(int)$basis['club_year_id']) { throw new HttpFailure(409,'会員番号の変更先を確認してください'); }
        if ((int)$basis['key_version']!==1) { throw new HttpFailure(503,'ライセンス情報の鍵形式を確認してください'); }
        $license=$box->open($basis['value_cipher'],'jmrc:identifier:v1:'.$basis['source_identifier_id']);
        if (!preg_match('/^[A-Za-z0-9-]{1,64}$/D',$license)) { throw new HttpFailure(422,'ライセンス番号を事務局で確認してください'); }
        $number=$license.'-G-'.$basis['display_code'];
        $this->run('UPDATE portal_card_tokens SET revoked_at=UTC_TIMESTAMP(6),row_version=row_version+1 WHERE membership_id=? AND revoked_at IS NULL',[$member]);
        $this->run('UPDATE portal_member_numbers SET valid_until=UTC_TIMESTAMP(6) WHERE id=?',[$n['id']]);
        $digest=$box->digest($number,'member-number');
        $past=$this->run('SELECT * FROM portal_member_numbers WHERE membership_id=? AND number_hmac=? FOR UPDATE',[$member,$digest])->fetch(PDO::FETCH_ASSOC);
        if ($past) {
            // 元のクラブへ戻ると番号も同じになる。番号の一意制約を維持して再利用し、所属の各期間は所属履歴で残す。
            if ((int)$past['club_year_id']!==(int)$basis['club_year_id'] || (int)$past['source_identifier_id']!==(int)$basis['source_identifier_id'] || $past['source_kind']!==$basis['kind']) {
                throw new HttpFailure(409,'過去の会員番号の登録元を確認してください');
            }
            $this->run('UPDATE portal_member_numbers SET valid_until=NULL,source_fingerprint=?,row_version=row_version+1 WHERE id=?',[$this->fingerprint($basis,$box),$past['id']]);
        } else {
            $this->run('INSERT INTO portal_member_numbers(membership_id,user_id,year,source_kind,source_identifier_id,club_year_id,number_cipher,number_hmac,key_version,valid_from,source_fingerprint) VALUES(?,?,?,?,?,?,?,?,1,UTC_TIMESTAMP(6),?)',[
                $member,$basis['user_id'],$basis['year'],$basis['kind'],$basis['source_identifier_id'],$basis['club_year_id'],
                $box->seal($number,'jmrc:member-number:v1:'.$member),$digest,$this->fingerprint($basis,$box)]);
        }
        $this->audit($actor,'GENERAL_NUMBER_CLUB_CHANGED',$member);
    }

    /** 発行は本人の明示POSTからのみ。同じ採番元の再送は番号・QRを増やさない。 */
    public function issue(int $actor,int $member): array
    {
        return $this->tx(function () use ($actor,$member): array {
            $m=$this->owned($actor,$member,true);$state=(new Eligibility($this->db))->evaluate($member);
            if (!$state['active']) { throw new HttpFailure(409,'現在有効なGeneral資格が必要です'); }
            $basis=$this->basis($member);$box=$this->box();$fingerprint=$this->fingerprint($basis,$box);
            $n=$this->number($member);
            if ($n && !$this->matches($n,$basis,$fingerprint)) { throw new HttpFailure(409,'採番元の変更があります。事務局へ確認してください'); }
            if (!$n) {
                if ($this->hasHistory($member)) { throw new HttpFailure(409,'会員番号の再発行は事務局へ確認してください'); }
                if ((int)$basis['key_version']!==1) { throw new HttpFailure(503,'ライセンス情報の鍵形式を確認してください'); }
                $license=$box->open($basis['value_cipher'],'jmrc:identifier:v1:'.$basis['source_identifier_id']);
                if (!preg_match('/^[A-Za-z0-9-]{1,64}$/D',$license)) { throw new HttpFailure(422,'ライセンス番号を事務局で確認してください'); }
                $number=$license.'-G-'.$basis['display_code'];
                $this->run('INSERT INTO portal_member_numbers(membership_id,user_id,year,source_kind,source_identifier_id,club_year_id,number_cipher,number_hmac,key_version,valid_from,source_fingerprint) VALUES(?,?,?,?,?,?,?,?,1,UTC_TIMESTAMP(6),?)',[
                    $member,$actor,$m['year'],$basis['kind'],$basis['source_identifier_id'],$basis['club_year_id'],
                    $box->seal($number,'jmrc:member-number:v1:'.$member),$box->digest($number,'member-number'),$fingerprint]);
                $this->audit($actor,'GENERAL_NUMBER_ISSUED',$member);$n=$this->number($member);
            }
            $token=$this->currentToken($member);
            if ($token && ((int)$token['member_number_id']!==(int)$n['id'] || $token['expires_at']<=$this->now())) {
                $this->run('UPDATE portal_card_tokens SET revoked_at=UTC_TIMESTAMP(6),row_version=row_version+1 WHERE id=?',[$token['id']]);$token=false;
            }
            if (!$token) {
                $plain=bin2hex(random_bytes(32));
                $this->run('INSERT INTO portal_card_tokens(membership_id,token_hash,expires_at,issued_by,member_number_id,token_cipher) VALUES(?,?,?,?,?,?)',[
                    $member,hash('sha256',$plain,true),$state['valid_until'],$actor,$n['id'],$box->seal($plain,'jmrc:card-token:v1:'.$member)]);
                $this->audit($actor,'GENERAL_QR_ISSUED',$member);
            }
            return $this->read($actor,$member);
        });
    }

    /** 本人だけに確定済み会員証項目を返す。未払い・停止・期限切れなら番号やQRも返さない。 */
    public function read(int $actor,int $member): array
    {
        $m=$this->owned($actor,$member);$state=(new Eligibility($this->db))->evaluate($member);
        if (!$state['active']) { return ['available'=>false,'can_issue'=>false]; }
        $n=$this->number($member);
        if (!$n) { return ['available'=>false,'can_issue'=>!$this->hasHistory($member)]; }
        $basis=$this->basis($member);$box=$this->box();
        if (!$this->matches($n,$basis,$this->fingerprint($basis,$box))) { return ['available'=>false,'can_issue'=>false,'notice'=>'採番元の変更を事務局で確認してください']; }
        $t=$this->currentToken($member);
        if (!$t || (int)$t['member_number_id']!==(int)$n['id'] || $t['expires_at']<=$this->now()) { return ['available'=>false,'can_issue'=>true]; }
        $plain=$box->open($t['token_cipher']??'','jmrc:card-token:v1:'.$member);
        if (!hash_equals($t['token_hash'],hash('sha256',$plain,true))) { throw new HttpFailure(503,'QR保管情報を確認してください'); }
        // 氏名は本人プロフィールから毎回取得。採番元・匿名照会には含めない。
        $profile=$this->run('SELECT last_name,first_name FROM portal_profiles WHERE user_id=?',[$actor])->fetch(PDO::FETCH_ASSOC);
        $name=trim(implode(' ',array_filter([$profile['last_name']??'',$profile['first_name']??''],static fn($v)=>$v!=='')));
        return ['available'=>true,'can_issue'=>true,'year'=>(int)$m['year'],'name'=>$name,
            'member_number'=>$box->open($n['number_cipher'],'jmrc:member-number:v1:'.$member),
            'club_abbreviation'=>$state['affiliation_suspended']?'所属停止中':$basis['club_abbreviation'],
            'license_type'=>\Jmrc\License\LicenseTypes::display($basis['types_json'],$basis['license_type'])?:($basis['kind']==='jaf_competition'?'JAF競技':'JAF審判員'),
            'qr_url'=>$this->publicUrl().'#'.$plain];
    }

    /** QRの紛失等に備え本人が失効可能。会員資格や会員番号の取消/再発行にはしない。 */
    public function revoke(int $actor,int $member): array
    {
        return $this->tx(function () use ($actor,$member): array {
            $this->owned($actor,$member,true);
            $s=$this->run('UPDATE portal_card_tokens SET revoked_at=UTC_TIMESTAMP(6),row_version=row_version+1 WHERE membership_id=? AND revoked_at IS NULL',[$member]);
            if ($s->rowCount()>0) { $this->audit($actor,'GENERAL_QR_REVOKED',$member); }
            return $this->read($actor,$member);
        });
    }

    /** 内部の真偽APIは互換性を保つ。公開項目はR13の確定範囲だけに限定する。 */
    public function verify(mixed $token): bool { return $this->publicDetails($token)['active']; }

    /** 有効な不透明トークンと最新資格が揃った場合だけ氏名・番号を開示する。 */
    public function publicDetails(mixed $token): array
    {
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D',$token)) { return ['active'=>false]; }
        $s=$this->run("SELECT t.*,n.number_cipher,n.source_fingerprint,n.source_identifier_id,n.club_year_id,n.source_kind,n.valid_until AS number_until
            FROM portal_card_tokens t JOIN portal_member_numbers n ON n.id=t.member_number_id AND n.membership_id=t.membership_id
            JOIN portal_memberships m ON m.id=t.membership_id AND m.member_type='general'
            WHERE t.token_hash=? AND t.revoked_at IS NULL AND UTC_TIMESTAMP(6)<t.expires_at AND n.valid_until IS NULL",[hash('sha256',$token,true)]);
        $t=$s->fetch(PDO::FETCH_ASSOC);if (!$t) { return ['active'=>false]; }
        $member=(int)$t['membership_id'];
        if (!(new Eligibility($this->db))->evaluate($member)['active']) { return ['active'=>false]; }
        $basis=$this->basis($member);$box=$this->box();
        if(!$this->matches($t,$basis,$this->fingerprint($basis,$box))){return ['active'=>false];}
        $profile=$this->run('SELECT last_name,first_name FROM portal_profiles WHERE user_id=?',[$basis['user_id']])->fetch(PDO::FETCH_ASSOC)?:[];
        return ['active'=>true,'name'=>trim(($profile['last_name']??'').' '.($profile['first_name']??'')),
            'member_number'=>$box->open($t['number_cipher'],'jmrc:member-number:v1:'.$member)];
    }

    private function owned(int $actor,int $member,bool $lock=false): array
    {
        $s=$this->run('SELECT * FROM portal_memberships WHERE id=? AND user_id=?'.($lock?' FOR UPDATE':''),[$member,$actor]);$m=$s->fetch(PDO::FETCH_ASSOC);
        if (!$m) { throw new HttpFailure(404,'対象の会員資格がありません'); }
        if ($m['member_type']!=='general') { throw new HttpFailure(422,'会員証はGeneralのみです'); }return $m;
    }
    /** 採番元は申請時に選択済みの本人ライセンスと、現在の承認済み所属。別番号を自動選択しない。 */
    private function basis(int $member): array
    {
        $s=$this->run("SELECT m.id,m.user_id,m.year,i.id AS source_identifier_id,i.kind,i.key_version,i.value_cipher,i.license_type,d.types_json,
            cy.id AS club_year_id,COALESCE(cy.display_code,'000000') AS display_code,
            COALESCE(cy.name_short,c.name_short,IF(EXISTS(SELECT 1 FROM portal_affiliations p WHERE p.membership_id=m.id AND p.status='pending'),'所属確認中','所属クラブなし')) AS club_abbreviation
            FROM portal_memberships m JOIN portal_identifiers i ON i.id=m.general_license_identifier_id AND i.user_id=m.user_id AND i.kind=m.general_license_kind
            LEFT JOIN portal_license_details d ON d.identifier_id=i.id
            LEFT JOIN portal_affiliations f ON f.membership_id=m.id AND f.status='approved' AND f.valid_until IS NULL
            LEFT JOIN portal_club_years cy ON cy.id=f.club_year_id AND cy.year=m.year LEFT JOIN portal_clubs c ON c.id=cy.club_id WHERE m.id=?",[$member]);
        return $s->fetch(PDO::FETCH_ASSOC)?:throw new HttpFailure(409,'会員証の登録元を確認してください');
    }
    private function fingerprint(array $b,SecretBox $box): string
    {
        $parts=[$b['id'],$b['user_id'],$b['year'],$b['source_identifier_id'],$b['kind'],$b['key_version'],base64_encode($b['value_cipher']),$b['license_type'],$b['club_year_id'],$b['display_code']];
        // 移行前の採番元は維持。発行日は本人証・公開QRの追加項目にも失効条件にも使わない。
        if($b['types_json']!==null){$parts[]=$b['types_json'];}
        return $box->digest(json_encode($parts,JSON_THROW_ON_ERROR),'card-source');
    }
    private function matches(array $n,array $b,string $fingerprint): bool
    {
        return is_string($n['source_fingerprint']??null) && hash_equals($n['source_fingerprint'],$fingerprint)
            && (int)$n['source_identifier_id']===(int)$b['source_identifier_id'] && (int)$n['club_year_id']===(int)$b['club_year_id'] && $n['source_kind']===$b['kind'];
    }
    private function number(int $member): array|false { return $this->run('SELECT * FROM portal_member_numbers WHERE membership_id=? AND valid_until IS NULL',[$member])->fetch(PDO::FETCH_ASSOC); }
    private function hasHistory(int $member): bool { return (bool)$this->run('SELECT id FROM portal_member_numbers WHERE membership_id=? LIMIT 1',[$member])->fetchColumn(); }
    private function currentToken(int $member): array|false { return $this->run('SELECT * FROM portal_card_tokens WHERE membership_id=? AND revoked_at IS NULL',[$member])->fetch(PDO::FETCH_ASSOC); }
    private function box(): SecretBox { return new SecretBox($this->config['data_key']??null); }
    private function now(): string { return (new \DateTimeImmutable('now',new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.u'); }
    private function publicUrl(): string
    {
        $url=$this->config['card_public_url']??'';$p=is_string($url)?parse_url($url):false;
        if (!$p || ($p['scheme']??'')!=='https' || empty($p['host']) || ($p['path']??'')!=='/manage/card-check.php'
            || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])) { throw new HttpFailure(503,'QR照会URLの設定を確認してください'); }return $url;
    }
    private function run(string $sql,array $args): \PDOStatement { $s=$this->db->prepare($sql);$s->execute($args);return $s; }
    private function audit(int $actor,string $action,int $member): void
    {
        $request=bin2hex(random_bytes(16));
        $this->run("INSERT INTO portal_audit_events(actor_user_id,action,entity_type,entity_id,request_id,changes_redacted,occurred_at) VALUES (?,?,'membership',?,?,'{}',UTC_TIMESTAMP(6))",[$actor,$action,$member,$request]);
        $this->run("INSERT INTO portal_outbox(event_key,event_type,entity_id,payload_minimal) VALUES (?,?,?,'{}')",[$action.':'.$request,$action,$member]);
    }
    private function tx(callable $fn): array
    {
        if($this->db->inTransaction()) { throw new \LogicException('Independent card transaction required'); }
        for($i=0;$i<3;$i++) {
            $this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');$this->db->beginTransaction();
            try {$r=$fn();$this->db->commit();return $r;}catch(\Throwable $e) {
                if($this->db->inTransaction()) {$this->db->rollBack();}
                if($e instanceof PDOException) {
                    $n=(int)($e->errorInfo[1]??0);if(in_array($n,[1205,1213],true) && $i<2) {usleep(20000*($i+1));continue;}
                    if($n===1062) {throw new HttpFailure(409,'会員証の同時処理を再確認してください');}
                }throw $e;
            }
        }throw new HttpFailure(503,'会員証処理を再試行してください');
    }
}
