<?php
// Path: src/Mail/ClubReturnNotice.php
// 機能: 差し戻しを確定した直後だけ本人と事務局に案内し、宛先・本文を含まない結果を残す。
declare(strict_types=1);
namespace Jmrc\Mail;
require_once __DIR__.'/PortalMailer.php';

final class ClubReturnNotice
{
    private const SUPPORT='support@jmrc-kinki.com';
    public function __construct(private readonly \PDO $db){}

    /** テストでは実在する番号へのリンクを作らない。 */
    public static function message(?int $id):array
    {
        $url=PortalMailer::link('club') . ($id===null?'':'?id='.$id);
        $id??='（テスト）';
        $body="クラブ登録の申請番号 {$id} について、訂正をお願いします。\n"
            ."申請したアカウントでサインインし、「訂正のお願い」をご確認ください。\n"
            ."訂正後、画面下の「訂正して再申請する」を押してください。\n{$url}\n\n"
            ."お問い合わせ先　".self::SUPPORT;
        $subject='JMRC近畿 クラブ登録の訂正のお願い';
        return [$subject,$body];
    }

    /** 承認済みの送信先だけを使う。差し戻しの理由はログイン後の本人画面に限定する。 */
    public function notify(int $actor,array $record,PortalMailer $mailer):string
    {
        $id=(int)$record['id'];
        $version=(int)$record['row_version'];
        $result='FAILED';
        try{
            $q=$this->db->prepare("SELECT u.email FROM portal_club_intakes t JOIN users u ON u.id=t.applicant_user_id
                WHERE t.id=? AND t.review_state='returned' AND t.application_id NOT IN (SELECT id FROM portal_applications WHERE status='cancelled') AND t.row_version=? AND u.email_verified=1");
            $q->execute([$id,$version]);
            $to=$q->fetchColumn();
            if(is_string($to)&&$to!==''){
                [$subject,$body]=self::message($id);
                $mailer->send($to,$subject,$body);
                $result='SENT';
                // 本人宛てと控えの受け付け結果を区別する。控えに宛先アドレスは転記しない。
                if(strcasecmp($to,self::SUPPORT)!==0){
                    $mailer->send(self::SUPPORT,'【控え】'.$subject,$body);
                }
                $result='BOTH';
            }
        }catch(\Throwable){
            // 通信失敗後の自動再送や、確定した差し戻しの取り消しをしない。
        }
        try{
            $s=$this->db->prepare("INSERT INTO portal_audit_events(actor_user_id,action,entity_type,entity_id,request_id,changes_redacted,occurred_at)
                VALUES(?,?,'club_intake',?,?,'{}',UTC_TIMESTAMP(6))");
            $s->execute([$actor,'CLUB_RETURN_MAIL_'.$result,$id,'return-mail:'.$id.':'.$version]);
        }catch(\Throwable){error_log('Club return mail result could not be recorded');}
        return $result;
    }

    /** 過去の送信結果を別の差し戻しに表示しない。記録のない案件は手動連絡を促す。 */
    public function status(array $record):string
    {
        $q=$this->db->prepare("SELECT action FROM portal_audit_events WHERE entity_type='club_intake' AND entity_id=? AND request_id=? ORDER BY id DESC LIMIT 1");
        $q->execute([$record['id'],'return-mail:'.$record['id'].':'.$record['row_version']]);
        return match($q->fetchColumn()){
            'CLUB_RETURN_MAIL_BOTH'=>'申請者宛てと事務局の控えをメールサーバーが受け付けました。受信の確認はできません。',
            'CLUB_RETURN_MAIL_SENT'=>'申請者宛ては送信を受け付けました。事務局の控えは送信を確認できません。',
            'CLUB_RETURN_MAIL_FAILED'=>'申請者への送信を確認できません。事務局から個別に連絡してください。',
            default=>'この差し戻しにはメールの送信記録がありません。事務局から個別に連絡してください。'
        };
    }
}
