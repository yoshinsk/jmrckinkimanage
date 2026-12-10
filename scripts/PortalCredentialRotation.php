<?php
// Path: scripts/PortalCredentialRotation.php
// 機能: ポータル専用DB接続だけを同一権限の新認証へ段階切替する。旧認証は実FPM確認後に失効し、利用者の認証や業務表を変更しない。
declare(strict_types=1);
final class PortalCredentialRotation
{
    public function __construct(private readonly PDO $admin, private readonly string $schema) {}
    private function require(bool $ok): void { if (!$ok) { throw new RuntimeException('Credential rotation precondition failed'); } }
    public function connect(array $db): PDO { return new PDO($db['dsn'],$db['user'],$db['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]); }
    private function account(string $user,string $host): string { return $this->admin->quote($user).'@'.$this->admin->quote($host); }
    /** SHOW GRANTSの権限・列の表示順だけをそろえる。対象、列、権限の追加・欠落は同等と扱わない。 */
    public static function samePrivileges(array $a,array $b): bool
    {
        $normalize=static function(array $shape):array{
            $out=[];
            foreach($shape['prefixes'] as $prefix){
                $prefix=preg_replace_callback('/\((`[A-Za-z0-9_]+`(?:, `[A-Za-z0-9_]+`)*)\)/',static function(array $m):string{$columns=explode(', ',$m[1]);sort($columns);return '('.implode(', ',$columns).')';},$prefix);
                $parts=explode(' ON ',$prefix);if(count($parts)!==2){throw new RuntimeException('Unsupported grant shape');}
                $rights=preg_split('/,(?![^()]*\))/',substr($parts[0],6));$rights=array_map('trim',$rights);sort($rights);$out[]=implode(', ',$rights).' ON '.$parts[1];
            }
            sort($out);return $out;
        };
        return $a['host']===$b['host']&&$normalize($a)===$normalize($b);
    }
    /** 秘密値は返さず、既存接続・単一ホスト・単一DB・mysql_native_passwordと権限だけを内部で確認する。 */
    public function inspect(array $db): array
    {
        $pdo=$this->connect($db);$this->require($pdo->query('SELECT DATABASE()')->fetchColumn()===$this->schema);
        $s=$this->admin->prepare('SELECT Host,plugin FROM mysql.user WHERE User=?');$s->execute([$db['user']]);$accounts=$s->fetchAll(PDO::FETCH_ASSOC);
        $this->require(count($accounts)===1&&$accounts[0]['plugin']==='mysql_native_password');$host=$accounts[0]['Host'];
        $grants=$pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN);$prefixes=[];
        foreach($grants as $grant){
            if(str_starts_with($grant,'GRANT USAGE ON *.* TO ')){ $this->require(!str_contains($grant,' WITH '));continue; }
            $parts=explode(' TO ',$grant);$this->require(count($parts)===2&&!str_contains($parts[1],' WITH ')&&!str_contains($parts[1],' IDENTIFIED '));
            $this->require(str_contains($parts[0],' ON `'.$this->schema.'`.')&&!str_contains($parts[0],'GRANT OPTION'));$prefixes[]=$parts[0];
        }
        $this->require(count($prefixes)>0);sort($prefixes);return ['host'=>$host,'prefixes'=>$prefixes];
    }
    /** 新認証と元と同じ権限を用意してから設定を書き換える。途中の失敗では元設定と旧認証を残す。 */
    public function switch(string $configPath,string $backupRoot,string $newUser): array
    {
        $this->require(!is_link($configPath)&&is_file($configPath)&&preg_match('/^[a-z][a-z0-9_]{1,30}$/D',$newUser)===1);
        $before=file_get_contents($configPath);$config=require $configPath;$original=$config['db'];$found=$this->inspect($original);
        $s=$this->admin->prepare('SELECT COUNT(*) FROM mysql.user WHERE User=?');$s->execute([$newUser]);$this->require((int)$s->fetchColumn()===0);
        $new=$original;$new['user']=$newUser;$new['password']=bin2hex(random_bytes(32));$account=$this->account($newUser,$found['host']);
        $hash='*'.strtoupper(sha1(sha1($new['password'],true)));$created=false;$switched=false;
        $this->require(is_dir($backupRoot)&&!is_link($backupRoot));$backup=$backupRoot.'/portal-db-'.gmdate('Ymd\THis').'-'.bin2hex(random_bytes(4));
        $this->require(mkdir($backup,0700));file_put_contents($backup.'/auth.before.php',$before);chmod($backup.'/auth.before.php',0600);
        $phase='create';try{
            $this->admin->exec('CREATE USER '.$account.' IDENTIFIED BY PASSWORD '.$this->admin->quote($hash));$created=true;
            $phase='grants';
            foreach($found['prefixes'] as $prefix){$this->admin->exec($prefix.' TO '.$account);}
            $phase='verify-connect';$verified=$this->inspect($new);
            $phase='verify-grants';
            if(!self::samePrivileges($verified,$found)){file_put_contents($backup.'/grant-comparison.json',json_encode(['old'=>$found['prefixes'],'new'=>$verified['prefixes']],JSON_THROW_ON_ERROR));chmod($backup.'/grant-comparison.json',0600);$this->require(false);}
            $config['db']=$new;
            $body="<?php\n// 非公開: ポータルDB接続の段階更新。秘密値を公開領域やGitへ複製しない。\nreturn ".var_export($config,true).";\n";
            $phase='write';$this->require(hash_file('sha256',$configPath)===hash('sha256',$before));$tmp=$configPath.'.rotate-'.bin2hex(random_bytes(4));
            file_put_contents($tmp,$body);chmod($tmp,fileperms($configPath)&0777);chown($tmp,fileowner($configPath));chgrp($tmp,filegroup($configPath));
            $this->require(rename($tmp,$configPath));$switched=true;
            $record=['status'=>'SWITCHED_OLD_ACTIVE','config_path'=>$configPath,'config_sha256'=>hash('sha256',$body),'old_user'=>$original['user'],'new_user'=>$newUser,'host'=>$found['host'],'grant_prefixes'=>$found['prefixes'],'runtime_verified'=>false,'dependencies_confirmed'=>false];
            file_put_contents($backup.'/record.json',json_encode($record,JSON_THROW_ON_ERROR));chmod($backup.'/record.json',0600);
            return ['status'=>$record['status'],'backup'=>$backup,'grant_groups'=>count($found['prefixes']),'business_rows_changed'=>0];
        }catch(Throwable $error){if(!$switched&&$created){$this->admin->exec('DROP USER '.$account);}throw new RuntimeException('Rotation incomplete at '.$phase.'; inspect private recovery record',(int)($error instanceof PDOException?($error->errorInfo[1]??0):0));}
    }
    /** 実FPMと新旧ホストで確認した記録がある場合だけ旧専用認証を失効する。古い認証への復元はしない。 */
    public function retire(string $backup): array
    {
        $record=json_decode(file_get_contents($backup.'/record.json'),true,512,JSON_THROW_ON_ERROR);
        $this->require($record['status']==='SWITCHED_OLD_ACTIVE'&&$record['runtime_verified']===true&&($record['dependencies_confirmed']??false)===true&&hash_file('sha256',$record['config_path'])===$record['config_sha256']);
        $config=require $record['config_path'];$this->require($config['db']['user']===$record['new_user']);$this->require(self::samePrivileges($this->inspect($config['db']),['host'=>$record['host'],'prefixes'=>$record['grant_prefixes']]));
        $old=require $backup.'/auth.before.php';$this->require(self::samePrivileges($this->inspect($old['db']),['host'=>$record['host'],'prefixes'=>$record['grant_prefixes']]));
        $this->admin->exec('DROP USER '.$this->account($record['old_user'],$record['host']));$rejected=false;
        try{$this->connect($old['db']);}catch(PDOException){$rejected=true;}$this->require($rejected);
        $this->connect($config['db']);$record['status']='RETIRED';file_put_contents($backup.'/record.json',json_encode($record,JSON_THROW_ON_ERROR));
        return ['status'=>'RETIRED','old_authentication_rejected'=>true,'new_authentication_verified'=>true,'grant_groups'=>count($record['grant_prefixes']),'business_rows_changed'=>0];
    }
}
