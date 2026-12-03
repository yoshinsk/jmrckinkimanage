<?php
// Path: scripts/ClubIdentityDatabase.php
// 機能: 5桁の一意制約を安全に解除し、既存行・外部キー・年度コード・権限を保護して適用と復元を検証する。
declare(strict_types=1);
namespace Jmrc\Deployment;
use PDO;

final class ClubIdentityDatabase
{
    public function __construct(private readonly PDO $db,private readonly string $database)
    {
        $this->need(PHP_SAPI==='cli'&&in_array($database,['jmrckinki','jmrckinki_auth_lab','jmrc_portal_operator_lab'],true)&&$db->query('SELECT DATABASE()')->fetchColumn()===$database,'Unexpected CLI database');
        // 長時間のメタデータ待ちで既存受付を妨げない。全体サービスの停止や権限変更はしない。
        $db->exec('SET SESSION lock_wait_timeout=5');
    }
    private function need(bool $ok,string $message):void{if(!$ok){throw new \RuntimeException($message);}}
    private function all(string $sql):array{return $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);}
    private function digest(array $rows):string{return hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));}
    /** information_schemaの照合順序に依存せず、索引を同じ順序で照合する。 */
    private function indexes():array
    {
        $rows=$this->all("SELECT index_name,non_unique,seq_in_index,column_name FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='portal_clubs'");
        usort($rows,static fn($a,$b)=>strcmp($a['index_name'],$b['index_name'])?:($a['seq_in_index']<=>$b['seq_in_index']));return $rows;
    }
    /** ALTER後の索引の表示順と採番カウンターは定義の意味を変えないため、比較時だけ正規化する。 */
    private function schema():string
    {
        $raw=preg_replace('/ AUTO_INCREMENT=\d+/','',$this->db->query('SHOW CREATE TABLE portal_clubs')->fetch(PDO::FETCH_NUM)[1]);
        $lines=explode("\n",$raw);$keys=[];
        foreach($lines as $line){if(preg_match('/^  (UNIQUE )?KEY /',$line)){$keys[]=$line;}}
        sort($keys);$i=0;foreach($lines as &$line){if(preg_match('/^  (UNIQUE )?KEY /',$line)){$line=$keys[$i++];}}unset($line);
        return implode("\n",$lines);
    }

    /** 値はチェックサムにし、個人情報を移行記録へ出さない。監査ログの自然増は保護比較から除く。 */
    public function snapshot():array
    {
        $objects=$this->all('SELECT table_name,table_type FROM information_schema.tables WHERE table_schema=DATABASE() ORDER BY table_name');$schemas=[];$tables=[];
        foreach($objects as $object){
            $name=$object['table_name'];$this->need((bool)preg_match('/^[a-z0-9_]+$/D',$name),'Unexpected table');
            if($name!=='portal_clubs'){$schemas[$name]=preg_replace('/ AUTO_INCREMENT=\d+/','',$this->db->query('SHOW CREATE TABLE `'.$name.'`')->fetch(PDO::FETCH_NUM)[1]);}
            if($object['table_type']==='BASE TABLE'&&!in_array($name,['portal_clubs','audit_logs','portal_audit_events'],true)){$tables[]='`'.$name.'`';}
        }
        $columns=$this->all("SELECT column_name,column_type,is_nullable,column_default,extra,character_set_name,collation_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='portal_clubs' ORDER BY ordinal_position");
        $hasRoster=in_array('roster2026_code',array_column($columns,'column_name'),true);
        $oldColumns=array_values(array_filter($columns,static fn($c)=>$c['column_name']!=='roster2026_code'));
        $select=implode(',',array_map(static fn($c)=>'`'.$c['column_name'].'`',$oldColumns));
        return ['schema'=>$this->schema(),
            'indexes'=>$this->indexes(),
            'columns'=>$oldColumns,'has_roster'=>$hasRoster,'roster_rows'=>$hasRoster?(int)$this->db->query('SELECT COUNT(*) FROM portal_clubs WHERE roster2026_code IS NOT NULL')->fetchColumn():0,
            'duplicate_numbers'=>(int)$this->db->query('SELECT COUNT(*) FROM (SELECT fixed_code FROM portal_clubs GROUP BY fixed_code HAVING COUNT(*)>1) d')->fetchColumn(),
            'club_rows'=>(int)$this->db->query('SELECT COUNT(*) FROM portal_clubs')->fetchColumn(),'club_rows_sha256'=>$this->digest($this->all('SELECT '.$select.' FROM portal_clubs ORDER BY id')),
            'protected_schemas'=>$schemas,'protected_checksums'=>$this->all('CHECKSUM TABLE '.implode(',',$tables)),
            'triggers_sha256'=>$this->digest($this->all('SELECT trigger_name,action_statement FROM information_schema.triggers WHERE trigger_schema=DATABASE() ORDER BY trigger_name')),
            'permissions_sha256'=>$this->digest($this->all('SELECT grantee,table_name,privilege_type FROM information_schema.table_privileges WHERE table_schema=DATABASE() ORDER BY grantee,table_name,privilege_type'))];
    }
    /** 単一ALTERのみ。失敗時に別の業務データへ触る自動復旧は行わず、現在状態を確認して停止する。 */
    public function apply(array $before,string $ddl):array
    {
        $this->need($before===$this->snapshot()&&!$before['has_roster'],'Database changed or already migrated');
        $this->need(in_array(['index_name'=>'fixed_code','non_unique'=>0,'seq_in_index'=>1,'column_name'=>'fixed_code'],$before['indexes']),'Original unique index missing');
        $this->db->exec($ddl);$after=$this->snapshot();
        foreach(['columns','club_rows','club_rows_sha256','protected_schemas','protected_checksums','triggers_sha256','permissions_sha256'] as $key){$this->need($before[$key]===$after[$key],'Protected state changed: '.$key);}
        $this->need($after['has_roster']&&$after['roster_rows']===0,'Reference migration incomplete');
        $expected=array_values(array_filter($before['indexes'],static fn($i)=>$i['index_name']!=='fixed_code'));
        $expected[]=['index_name'=>'ix_portal_clubs_jaf_number','non_unique'=>1,'seq_in_index'=>1,'column_name'=>'fixed_code'];
        $expected[]=['index_name'=>'uq_portal_clubs_roster2026','non_unique'=>0,'seq_in_index'=>1,'column_name'=>'roster2026_code'];
        usort($expected,static fn($a,$b)=>strcmp($a['index_name'],$b['index_name']));
        $this->need($expected==$after['indexes'],'Unexpected index change');
        return ['status'=>'PASS','before'=>$before,'after'=>$after,'migration_sha256'=>hash('sha256',$ddl)];
    }
    /** 重複番号・名簿対応・後続変更があれば復元を拒否する。行の削除・統合・採番変更は一切しない。 */
    public function rollback(array $record):void
    {
        $now=$this->snapshot();
        $this->need($now['duplicate_numbers']===0&&$now['roster_rows']===0,'Distinct clubs or roster references must be preserved');
        $this->need($now===$record['after'],'Subsequent changes must be preserved');
        $this->db->exec('ALTER TABLE portal_clubs DROP CONSTRAINT chk_portal_clubs_roster2026, DROP INDEX uq_portal_clubs_roster2026, DROP COLUMN roster2026_code, DROP INDEX ix_portal_clubs_jaf_number, ADD UNIQUE KEY fixed_code (fixed_code)');
        $this->need($this->snapshot()===$record['before'],'Rollback mismatch');
    }
}
