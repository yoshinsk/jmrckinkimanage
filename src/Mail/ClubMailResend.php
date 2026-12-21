<?php
// Path: src/Mail/ClubMailResend.php
// 機能: クラブの送信履歴から元の通知を特定し、確認済みの申請者だけに一度ずつ再送する。
declare(strict_types=1);
namespace Jmrc\Mail;

use PDO;
use Jmrc\Auth\HttpFailure;
use Jmrc\Club\ClubDuties;
require_once __DIR__.'/ClubReturnNotice.php';

final class ClubMailResend
{
    public function __construct(private PDO $db,private array $config){}

    /** 送信履歴の最新行IDを照合する。申請番号だけの指定や別の申請の履歴は受け付けない。 */
    public function preview(int $actor,string $type,int $intake,int $latest):array
    {
        (new ClubDuties($this->db))->requireDuty($actor,'review');
        if(!in_array($type,['intake','year'],true)){throw new HttpFailure(422,'履歴の種類を確認してください。');}
        $q=$this->db->prepare("SELECT id,club_year_id,review_state,row_version FROM portal_club_intakes WHERE id=? AND application_id NOT IN (SELECT id FROM portal_applications WHERE status='cancelled')");
        $q->execute([$intake]);
        $form=$q->fetch(PDO::FETCH_ASSOC);
        $id=(int)($form[$type==='year'?'club_year_id':'id']??0);
        if(!$id){throw new HttpFailure(404,'対象の申請が見つかりません。');}

        $record=null;
        foreach(ClubActivityMail::history($this->db,$type,$id,true) as $item){
            if($item['latest']===$latest&&$item['available']){$record=$item;break;}
        }
        if(!$record){throw new HttpFailure(409,'送信履歴が変わったか、送信結果を確認中です。最新の履歴を確認してください。');}
        $key=$record['key'];
        if($type==='intake'&&preg_match('/^return-mail:'.$id.':([0-9]+)$/D',$key,$m)){
            $event='return';
            if($form['review_state']!=='returned'||(int)$form['row_version']!==(int)$m[1]){
                throw new HttpFailure(409,'この差し戻しはすでに終了しています。');
            }
        }elseif(preg_match('/^club:(received|corrected|invoice|payment|approval):'.$id.':([0-9]+)$/D',$key,$m)
            &&($type==='intake')===in_array($m[1],['received','corrected'],true)){
            $event=$m[1];
        }else{throw new HttpFailure(409,'元の通知を確認できません。');}
        $flag=$event==='return'?'club_return_mail_enabled':'club_activity_mail_enabled';
        if(($this->config[$flag]??false)!==true){throw new HttpFailure(503,'メールの送信を停止しています。');}

        $sequence=(int)end($m);
        $invoice=match($event){
            'invoice'=>$sequence,
            'payment'=>$this->originalInvoice($sequence),
            default=>0,
        };
        $row=ClubActivityMail::target($this->db,$type,$id,$invoice);
        if(!$row||(int)$row['intake_id']!==$intake||!filter_var($row['email'],FILTER_VALIDATE_EMAIL)){
            throw new HttpFailure(409,'申請者の登録アドレスまたは請求を確認できません。');
        }
        if($invoice&&!in_array($row['invoice_status'],['issued','finalized'],true)){
            throw new HttpFailure(409,'現在、この請求の案内は送れません。');
        }
        if($event==='approval'&&($row['approval_status']!=='approved'||$row['year_status']!=='approved')){
            throw new HttpFailure(409,'現在の年度登録は承認済みではありません。');
        }
        [$subject,$body]=$event==='return'?ClubReturnNotice::message($intake):ClubActivityMail::message($event,$row);
        $to=$row['email'];
        $summary=$record['summary'];
        $last=$record['attempts'][0]??'';
        // 当時の通知と現在の状態を混同しないよう、元の送信日時を明示する。
        $subject='【再送】'.$subject;
        $body=$record['time']."（日本時間）のご案内を再送します。\n最新の状況はポータルでご確認ください。\n\n".$body;
        return compact('actor','type','intake','latest','id','key','subject','body','to','summary','last');
    }

    /** 追加の充当ではなく、元の入金時の請求だけを特定する。取り消した入金通知は再送しない。 */
    private function originalInvoice(int $payment):int
    {
        $q=$this->db->prepare("SELECT l.invoice_id,r.id reversal,p.status FROM portal_allocations a
            JOIN portal_payments p ON p.id=a.payment_id JOIN portal_invoice_lines l ON l.id=a.invoice_line_id
            LEFT JOIN portal_allocations r ON r.reverses_id=a.id WHERE a.payment_id=? ORDER BY a.id LIMIT 1");
        $q->execute([$payment]);
        $first=$q->fetch(PDO::FETCH_ASSOC);
        if(!$first||$first['reversal']!==null||$first['status']!=='confirmed'){
            throw new HttpFailure(409,'元の入金が訂正されたか、入金確認の記録がありません。');
        }
        return (int)$first['invoice_id'];
    }

    /** 申請行のロック取得後に初めて履歴を読む。他の担当者が送信中・送信済みなら古い確認を無効にする。 */
    public function confirm(int $actor,array $ticket,PortalMailer $mailer):bool
    {
        $this->db->beginTransaction();
        try{
            $lock=$this->db->prepare('SELECT id FROM portal_club_intakes WHERE id=? FOR UPDATE');
            $lock->execute([$ticket['intake']]);
            if(!$lock->fetchColumn()){throw new HttpFailure(404,'申請が見つかりません。');}
            $mail=$this->preview($actor,$ticket['type'],$ticket['intake'],$ticket['latest']);
            if(!hash_equals($ticket['digest'],hash('sha256',serialize($mail)))){
                throw new HttpFailure(409,'確認後に宛先または通知内容が変わりました。送信履歴からやり直してください。');
            }
            $log=$this->db->prepare("INSERT INTO portal_audit_events(actor_user_id,action,entity_type,entity_id,request_id,changes_redacted,occurred_at)
                VALUES(?,?,?,?,?,'{}',UTC_TIMESTAMP(6))");
            $args=['club_resend_'.$mail['type'],$mail['id'],$mail['key']];
            $log->execute([$actor,'RESEND_STARTED',...$args]);
            $this->db->commit();
        }catch(\Throwable $e){
            if($this->db->inTransaction()){$this->db->rollBack();}
            throw $e;
        }
        // 送信中は業務データをロックしない。結果の記録に失敗したら予約を残し、自動では再送しない。
        try{
            $mailer->send($mail['to'],$mail['subject'],$mail['body']);
            $accepted=true;
        }catch(\Throwable){$accepted=false;}
        try{$log->execute([$actor,$accepted?'RESEND_ACCEPTED':'RESEND_FAILED',...$args]);}
        catch(\Throwable){throw new HttpFailure(503,'送信結果を記録できませんでした。再送せずに配送記録を確認してください。');}
        return $accepted;
    }
}
