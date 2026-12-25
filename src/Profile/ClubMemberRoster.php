<?php
// Path: src/Profile/ClubMemberRoster.php
// 機能: N42・N75。担当年度クラブの所属承認済みGeneralだけを代表向けの12欄に絞る。
declare(strict_types=1);
namespace Jmrc\Profile;

use Jmrc\Auth\HttpFailure;
use Jmrc\Card\SecretBox;
use Jmrc\Operations\AccountingWorkbook;
use PDO;

require_once __DIR__.'/ClubMemberView.php';

final class ClubMemberRoster
{
    public function __construct(private readonly PDO $db, private readonly array $config) {}

    /** 旧エントリーの肩書やクラブコードで権限を補わない。年度・代表権限は出力時も再照合する。 */
    public static function clubs(PDO $db,int $actor):array
    {
        $query=$db->prepare("SELECT DISTINCT cy.id,cy.year,c.name_full,cy.display_code
            FROM portal_user_role_grants g
            JOIN portal_roles r ON r.id=g.role_id AND r.code='CLUB_REP'
            JOIN portal_role_permissions p ON p.role_id=r.id AND p.permission_code='club.members.read'
            JOIN portal_clubs c ON c.id=g.scope_club_id AND c.status='active'
            JOIN portal_club_years cy ON cy.club_id=c.id AND cy.status='approved' AND cy.shortfall_suspended_at IS NULL
            JOIN portal_club_categories cc ON cc.category_digit=cy.category_digit AND cc.enabled=1
            JOIN portal_years y ON y.year=cy.year AND y.source_mode='portal'
            WHERE g.user_id=? AND g.scope_type='club' AND g.status='active' AND g.revoked_at IS NULL
              AND (g.approved_by IS NOT NULL OR g.bootstrap_approval_ref IS NOT NULL)
              AND g.valid_from<=UTC_TIMESTAMP(6) AND (g.valid_until IS NULL OR g.valid_until>UTC_TIMESTAMP(6))
              AND y.member_self_open_at<=UTC_TIMESTAMP(6) AND UTC_TIMESTAMP(6)<y.valid_until
            ORDER BY cy.year DESC,cy.id");
        $query->execute([$actor]);
        return $query->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
    }

    /** 掲載判定と本人情報の読出しを同じ取引で行う。入金状況や会員証の有効性は条件にしない。 */
    public function read(int $actor,int $clubYear,string $format):array
    {
        if(!in_array($format,['screen','csv','xlsx'],true)){throw new HttpFailure(422,'保存形式を選び直してください。');}
        $this->db->beginTransaction();
        try{
            $club=self::clubs($this->db,$actor)[$clubYear]??throw new HttpFailure(403,'このクラブの名簿は開けません。');
            // 変更申請中は元の所属を保ち、承認後は有効な変更先だけに表示する。Temporaryの主催者は所属先ではない。
            $s=$this->db->prepare("SELECT m.id,m.user_id,i.id AS license,i.value_cipher,d.registered_name_cipher
                FROM portal_affiliations f JOIN portal_memberships m ON m.id=f.membership_id AND m.year=f.year
                JOIN portal_applications a ON a.id=m.application_id AND a.year=m.year AND a.applicant_user_id=m.user_id
                JOIN portal_identifiers i ON i.id=m.general_license_identifier_id AND i.user_id=m.user_id AND i.kind=m.general_license_kind
                LEFT JOIN portal_license_details d ON d.identifier_id=i.id
                WHERE f.club_year_id=? AND f.year=? AND f.status='approved' AND f.valid_until IS NULL
                  AND f.valid_from<=UTC_TIMESTAMP(6) AND a.status='approved' AND a.kind='general' AND m.member_type='general'
                ORDER BY m.id");
            $s->execute([$clubYear,$club['year']]);
            $profile=new MemberProfile($this->db,$this->config);
            $box=new SecretBox($this->config['data_key']??null);
            $rows=[];
            foreach($s->fetchAll(PDO::FETCH_ASSOC) as $m){
                // 所有者IDと申請IDは上の照合結果だけを使う。本人が訂正した最新版を取り出す。
                $current=$profile->own((int)$m['user_id'],(int)$m['id']);
                if(!$current){throw new HttpFailure(409,'登録内容を確認できない方がいます。事務局にご連絡ください。');}
                $fields=$current['fields'];
                $fields['name']=$fields['last_name'].' '.$fields['first_name'];
                $fields['jaf_number']=$box->open($m['value_cipher'],'jmrc:identifier:v1:'.$m['license']);
                $fields['registered_name']=$m['registered_name_cipher']===null?'':$box->open($m['registered_name_cipher'],'jmrc:license-name:v1:'.$m['license']);
                $rows[]=ClubMemberView::project($fields);
            }
            $file=match($format){
                'csv'=>ClubMemberView::csv($rows),
                'xlsx'=>AccountingWorkbook::build([array_values(ClubMemberView::FIELDS),...array_map(
                    static fn(array $row)=>array_map(static fn($key)=>$row[$key]??'',array_keys(ClubMemberView::FIELDS)),$rows)]),
                default=>null,
            };
            // 監査には操作の種類・対象クラブ年度と件数だけを残し、氏名、住所、受取人やファイルは残さない。
            $log=$this->db->prepare("INSERT INTO portal_audit_events(actor_user_id,action,entity_type,entity_id,request_id,changes_redacted,occurred_at)
                VALUES(?,?,'club_year',?,?,?,UTC_TIMESTAMP(6))");
            $log->execute([$actor,'CLUB_MEMBERS_'.strtoupper($format),$clubYear,bin2hex(random_bytes(16)),json_encode(['count'=>count($rows)],JSON_THROW_ON_ERROR)]);
            $this->db->commit();
            return compact('club','rows','file');
        }catch(\Throwable $error){
            if($this->db->inTransaction()){$this->db->rollBack();}
            throw $error;
        }
    }
}
