<?php
// Path: src/License/LicenseService.php
// 機能: 本人ライセンスの登録/版管理更新、暗号保管・重複防止・会員証失効と資格再評価を一括実行。
declare(strict_types=1);
namespace Jmrc\License;
use PDO;
use PDOException;
use Jmrc\Auth\HttpFailure;
use Jmrc\Card\SecretBox;
final class LicenseService
{
    public function __construct(private readonly PDO $db,private readonly array $config) {}
    /** 公開入口では本人IDを固定する。移行用の他人更新・未知形式上書きへは到達させない。 */
    public function save(int $owner,array $input): array
    {
        if (($this->config['license_self_service_enabled']??false)!==true) {throw new HttpFailure(503,'ライセンス受付は準備中です');}
        return $this->tx(fn()=>$this->write($owner,$owner,$input,false));
    }
    /** 確認済みの移行だけを既存トランザクション内で実行。通常フォームからは呼ばない。 */
    public function importReviewed(int $actor,int $owner,array $input): array
    {
        if(!$this->db->inTransaction()){throw new \LogicException('Migration transaction required');}
        $this->requireMigration($actor);return $this->write($actor,$owner,$input,true);
    }
    public function requireMigration(int $actor): void
    {
        $s=$this->run("SELECT g.id FROM users u JOIN portal_account_controls c ON c.user_id=u.id
         JOIN portal_user_role_grants g ON g.user_id=u.id JOIN portal_roles r ON r.id=g.role_id
         JOIN portal_role_permissions p ON p.role_id=g.role_id AND p.permission_code='identifiers.migrate'
         WHERE u.id=? AND u.email_verified=1 AND c.status='active' AND r.code IN ('OFFICE','FINANCE','COMMITTEE','APPROVER') AND g.scope_type='global'
         AND g.status='active' AND (g.approved_by IS NOT NULL OR g.bootstrap_approval_ref IS NOT NULL) AND g.revoked_at IS NULL AND g.valid_from<=UTC_TIMESTAMP(6)
         AND (g.valid_until IS NULL OR UTC_TIMESTAMP(6)<g.valid_until) LIMIT 1",[$actor]);
        if(!$s->fetchColumn()){throw new HttpFailure(403,'事務局の明示された移行権限が必要です');}
    }
    /** 一覧には番号を含めない。本人が編集対象を選んだ場合だけ復号する。 */
    public function listing(int $owner): array
    {
        $this->actor($owner);
        return array_map($this->publicRow(...),$this->run("SELECT i.*,d.types_json,d.issued_on,d.registered_name_cipher,d.jaf_entry_name_cipher FROM portal_identifiers i LEFT JOIN portal_license_details d ON d.identifier_id=i.id WHERE i.user_id=? AND i.kind IN ('jaf_competition','jaf_official') ORDER BY i.id",[$owner])->fetchAll(PDO::FETCH_ASSOC));
    }
    public function read(int $owner,int $id): array
    {
        $this->actor($owner);$r=$this->row($owner,$id);
        $public=$this->publicRow($r);
        try{$public['number']=$this->box()->open($r['value_cipher'],'jmrc:identifier:v1:'.$id);}
        catch(HttpFailure $e){if($e->status!==503){throw $e;}$public['number']=null;$public['notice']='既存情報の保管形式を事務局で確認してください';}
        return $public;
    }
    /** 同じ番号の期限更新では暗号文を維持。番号/種類の変更では旧QRを失効し、番号再発行は保留。 */
    private function write(int $actor,int $owner,array $in,bool $migration): array
    {
        $in=\Jmrc\Input\TextInput::http($in);
        $this->actor($owner);$id=$this->positive($in['id']??0,true);$old=$id?$this->row($owner,$id,true):false;
        if($old && (int)$old['row_version']!==$this->positive($in['row_version']??null)){throw new HttpFailure(409,'別の更新があります。再読込してください');}
        $kind=$in['kind']??null;
        if(!in_array($kind,['jaf_competition','jaf_official'],true) || ($old && $old['kind']!==$kind)){throw new HttpFailure(422,'競技/審判員の区分は登録後に変更できません');}
        $box=$this->box();$plain=null;
        if($old){try{$plain=$box->open($old['value_cipher'],'jmrc:identifier:v1:'.$id);}catch(HttpFailure $e){if(!$migration){throw new HttpFailure(409,'既存形式の移行確認が必要です');}}}
        $number=$in['number']??'';
        if(!is_string($number)){throw new HttpFailure(422,'番号を確認してください');}
        $number=trim($number);if($number==='' && $plain!==null){$number=$plain;}
        if(!preg_match('/^[A-Za-z0-9-]{1,64}$/D',$number)){throw new HttpFailure(422,'JAFライセンス番号を入力してください');}
        $types=LicenseTypes::validate($kind,$in['license_types']??null);$typesJson=json_encode($types,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $issued=LicenseTypes::requiredIssuedOn($in['issued_on']??null);
        // 旧クライアント・確認移行で名前が省略されたときは、登録済みの暗号文を維持する。
        $name=array_key_exists('registered_name',$in)?LicenseTypes::registeredName($in['registered_name']):($old?$this->registeredName($old):null);
        // N73。未送信なら保持、本人が空欄を送ったときだけ解除する。読みや従来の大会名は流用しない。
        $entry=$old?$this->entryName($old):null;
        if(array_key_exists('jaf_entry_name',$in)){
            $value=$in['jaf_entry_name'];
            if(!is_string($value)||mb_strlen($value,'UTF-8')>128||preg_match('/[\p{Cc}\p{Cf}]/u',$value)){
                throw new HttpFailure(422,'JAFに登録した競技会エントリー名は128文字以内で入力してください。');
            }
            $entry=trim($value)===''?null:trim($value);
        }
        // 従来の40字欄は短い参照表示として維持し、全種別と発行日は独立した表に保存する。
        $type=$types[0].(count($types)>1?' 他'.(count($types)-1).'種':'');
        $expiry=$this->expiry(array_key_exists('expires_on',$in)?$in['expires_on']:($old['expires_on']??null));
        $hmac=$box->digest($number,'identifier:'.$kind);
        $duplicate=$this->run('SELECT id,user_id FROM portal_identifiers WHERE kind=? AND key_version=1 AND lookup_hmac=? AND id<>? LIMIT 1',[$kind,$hmac,$id])->fetch(PDO::FETCH_ASSOC);
        if($duplicate){
            if(!$old && (int)$duplicate['user_id']===$owner){$r=$this->row($owner,(int)$duplicate['id']);if($r['types_json']===$typesJson && $r['issued_on']===$issued && $r['expires_on']===$expiry && (!array_key_exists('registered_name',$in)||$this->registeredName($r)===$name) && (!array_key_exists('jaf_entry_name',$in)||$this->entryName($r)===$entry)){return $this->publicRow($r);}}
            throw new HttpFailure(409,'同じライセンスの登録があります。事務局へ確認してください');
        }
        if($old && $plain===$number && $old['license_type']===$type && $old['types_json']===$typesJson && $old['issued_on']===$issued && $old['expires_on']===$expiry && $this->registeredName($old)===$name && $this->entryName($old)===$entry && (int)$old['key_version']===1 && hash_equals($old['lookup_hmac'],$hmac)) {
            // 既に暗号化済みでも重複確保が未移行なら、claim作成まで省略しない。
            if($this->run('SELECT identifier_id FROM portal_license_claims WHERE identifier_id=? AND kind=? AND lookup_hmac=? AND key_version=1 FOR UPDATE',[$id,$kind,$hmac])->fetchColumn()){return $this->publicRow($old);}
        }
        $basisChanged=$old && ($plain!==$number || $old['license_type']!==$type || ($old['types_json']!==null && $old['types_json']!==$typesJson) || (int)$old['key_version']!==1);
        if($old){
            $snapshot=json_encode(['kind'=>$old['kind'],'value_cipher'=>base64_encode($old['value_cipher']),'lookup_hmac'=>bin2hex($old['lookup_hmac']),'key_version'=>$old['key_version'],'license_type'=>$old['license_type'],'expires_on'=>$old['expires_on'],'license_types'=>$old['types_json']===null?null:json_decode($old['types_json'],true,512,JSON_THROW_ON_ERROR),'issued_on'=>$old['issued_on'],'jaf_entry_name_cipher'=>$old['jaf_entry_name_cipher']===null?null:base64_encode($old['jaf_entry_name_cipher']),'registered_name_cipher'=>$old['registered_name_cipher']===null?null:base64_encode($old['registered_name_cipher'])],JSON_THROW_ON_ERROR);
            $this->run('INSERT INTO portal_identifier_revisions(identifier_id,previous_version,actor_user_id,snapshot_cipher) VALUES(?,?,?,?)',[$id,$old['row_version'],$actor,$box->seal($snapshot,'jmrc:identifier-history:v1:'.$id.':'.$old['row_version'])]);
            $cipher=$plain===$number && (int)$old['key_version']===1?$old['value_cipher']:$box->seal($number,'jmrc:identifier:v1:'.$id);
            $this->run('UPDATE portal_identifiers SET value_cipher=?,lookup_hmac=?,key_version=1,license_type=?,expires_on=?,verified_at=IF(?=1,NULL,verified_at),row_version=row_version+1 WHERE id=?',[$cipher,$hmac,$type,$expiry,(int)$basisChanged,$id]);
        }else{
            $this->run("INSERT INTO portal_identifiers(user_id,kind,value_cipher,lookup_hmac,key_version,license_type,expires_on) VALUES(?,?,'pending',?,1,?,?)",[$owner,$kind,$hmac,$type,$expiry]);$id=(int)$this->db->lastInsertId();
            $this->run('UPDATE portal_identifiers SET value_cipher=? WHERE id=?',[$box->seal($number,'jmrc:identifier:v1:'.$id),$id]);
        }
        $nameCipher=$old&&$this->registeredName($old)===$name?$old['registered_name_cipher']:($name===null?null:$box->seal($name,'jmrc:license-name:v1:'.$id));
        $entryCipher=$old&&$this->entryName($old)===$entry?$old['jaf_entry_name_cipher']:($entry===null?null:$box->seal($entry,'jmrc:jaf-entry-name:v1:'.$id));
        $this->run('INSERT INTO portal_license_details(identifier_id,types_json,issued_on,registered_name_cipher,jaf_entry_name_cipher) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE types_json=VALUES(types_json),issued_on=VALUES(issued_on),registered_name_cipher=VALUES(registered_name_cipher),jaf_entry_name_cipher=VALUES(jaf_entry_name_cipher)',[$id,$typesJson,$issued,$nameCipher,$entryCipher]);
        $claim=$this->run('SELECT identifier_id FROM portal_license_claims WHERE identifier_id=? FOR UPDATE',[$id])->fetchColumn();
        if($claim){$this->run('UPDATE portal_license_claims SET kind=?,lookup_hmac=?,key_version=1 WHERE identifier_id=?',[$kind,$hmac,$id]);}
        else{$this->run('INSERT INTO portal_license_claims(kind,lookup_hmac,key_version,identifier_id,user_id) VALUES(?,?,1,?,?)',[$kind,$hmac,$id,$owner]);}
        $members=$this->run('SELECT id FROM portal_memberships WHERE general_license_identifier_id=? ORDER BY id FOR UPDATE',[$id])->fetchAll(PDO::FETCH_COLUMN);
        foreach($members as $member){
            if($basisChanged){$this->run('UPDATE portal_card_tokens SET revoked_at=UTC_TIMESTAMP(6),row_version=row_version+1 WHERE membership_id=? AND revoked_at IS NULL',[$member]);}
            (new \Jmrc\Billing\Eligibility($this->db))->refresh((int)$member);
        }
        $request=bin2hex(random_bytes(16));$action=$migration?'LICENSE_MIGRATED':($old?'LICENSE_UPDATED':'LICENSE_REGISTERED');
        $this->run("INSERT INTO portal_audit_events(actor_user_id,action,entity_type,entity_id,request_id,changes_redacted,occurred_at) VALUES (?,?,'identifier',?,?,'{}',UTC_TIMESTAMP(6))",[$actor,$action,$id,$request]);
        $this->run("INSERT INTO portal_outbox(event_key,event_type,entity_id,payload_minimal) VALUES (?,?,?,'{}')",[$action.':'.$request,$action,$id]);
        return $this->publicRow($this->row($owner,$id));
    }
    private function expiry(mixed $v): ?string
    {
        if($v===null || $v===''){return null;}
        if(!is_string($v)){throw new HttpFailure(422,'有効期限を確認してください');}
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$v);
        if(!$d || $d->format('Y-m-d')!==$v){throw new HttpFailure(422,'有効期限を確認してください');}return $v;
    }
    private function positive(mixed $v,bool $zero=false): int
    {
        $n=filter_var($v,FILTER_VALIDATE_INT,['options'=>['min_range'=>$zero?0:1]]);if($n===false || $n===null){throw new HttpFailure(422,'対象と更新版を確認してください');}return $n;
    }
    private function actor(int $id): void
    {
        if(!$this->run("SELECT u.id FROM users u JOIN portal_account_controls c ON c.user_id=u.id WHERE u.id=? AND u.email_verified=1 AND c.status='active'",[$id])->fetchColumn()){throw new HttpFailure(401,'ログイン状態を確認してください');}
    }
    private function row(int $owner,int $id,bool $lock=false): array
    {
        return $this->run("SELECT i.*,d.types_json,d.issued_on,d.registered_name_cipher,d.jaf_entry_name_cipher FROM portal_identifiers i LEFT JOIN portal_license_details d ON d.identifier_id=i.id WHERE i.id=? AND i.user_id=? AND i.kind IN ('jaf_competition','jaf_official')".($lock?' FOR UPDATE':''),[$id,$owner])->fetch(PDO::FETCH_ASSOC)?:throw new HttpFailure(404,'本人のライセンスがありません');
    }
    private function publicRow(array $r): array
    {
        return array_intersect_key($r,array_flip(['id','kind','expires_on','issued_on','row_version']))+['jaf_entry_name'=>$this->entryName($r),'registered_name'=>$this->registeredName($r),'license_type'=>LicenseTypes::display($r['types_json'],$r['license_type']),'license_types'=>$r['types_json']===null?[]:json_decode($r['types_json'],true,512,JSON_THROW_ON_ERROR)];
    }
    /** 本人用の読取だけで復号する。会員証・公開QRの項目や資格判定には追加しない。 */
    private function entryName(array $r):?string
    {
        return ($r['jaf_entry_name_cipher']??null)===null?null:$this->box()->open($r['jaf_entry_name_cipher'],'jmrc:jaf-entry-name:v1:'.$r['id']);
    }
    private function registeredName(array $r):?string{return ($r['registered_name_cipher']??null)===null?null:$this->box()->open($r['registered_name_cipher'],'jmrc:license-name:v1:'.$r['id']);}
    private function box(): SecretBox {return new SecretBox($this->config['data_key']??null);}
    private function run(string $sql,array $args): \PDOStatement {$s=$this->db->prepare($sql);$s->execute($args);return $s;}
    private function tx(callable $fn): array
    {
        if($this->db->inTransaction()){throw new \LogicException('Independent license transaction required');}
        for($i=0;$i<3;$i++){$this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');$this->db->beginTransaction();
            try{$r=$fn();$this->db->commit();return $r;}catch(\Throwable $e){if($this->db->inTransaction()){$this->db->rollBack();}
                if($e instanceof PDOException){$n=(int)($e->errorInfo[1]??0);if(in_array($n,[1205,1213],true) && $i<2){usleep(20000*($i+1));continue;}if($n===1062){throw new HttpFailure(409,'ライセンスの重複または同時更新があります');}}
                throw $e;}}
        throw new HttpFailure(503,'更新を再試行してください');
    }
}
