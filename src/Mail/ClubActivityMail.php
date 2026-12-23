<?php
// Path: src/Mail/ClubActivityMail.php
// 機能: クラブの手続きが確定した後に、申請者への案内・事務局控えと承認者への年度承認依頼を送り、送信結果を記録する。
declare(strict_types=1);
namespace Jmrc\Mail;

use Jmrc\Club\ClubDuties;
use Jmrc\Club\ClubEligibility;
use Jmrc\Club\ClubFeePolicy;
use Jmrc\Club\ClubIntakePolicy;
use PDO;
require_once __DIR__.'/PortalMailer.php';

final class ClubActivityMail
{
    private const COPY='support@jmrc-kinki.com';
    private const LABELS=['received'=>'申請受付','corrected'=>'訂正再申請','invoice'=>'請求書発行','payment'=>'入金確認','approval'=>'年度承認'];
    private static ?PortalMailer $mailer=null;

    /** 送信を有効にしたWeb環境だけで設定する。CLIでの移行や過去データの読込では配信しない。 */
    public static function enable(PortalMailer $mailer):void
    {
        self::$mailer=$mailer;
    }

    /** 件名、本文と確認先を組み立てる。口座・住所・名義・連絡先・訂正内容をメールに転記しない。 */
    public static function message(string $event,array $row):array
    {
        $intake=(int)($row['intake_id']??0);
        $number=$intake?'申請番号 '.$intake:'年度登録番号 '.(int)$row['year_id'];
        $page=$intake?'/manage/club-register.php?id='.$intake:'/manage/clubs.php?id='.(int)$row['year_id'];
        $bill=(int)($row['invoice_id']??0);
        if($bill){
            $charge=isset($row['refund_id'])?'refund-'.(int)$row['refund_id']:(!empty($row['joining'])?'joining':'annual');
            $page=$intake?'/manage/club-finance.php?intake='.$intake.'&charge='.$charge:'/manage/billing.php?invoice='.$bill;
        }
        $text=match($event){
            'received'=>'クラブ登録の申請を受け付けました。事務局が内容を確認します。年度承認はまだ完了していません。',
            'corrected'=>'訂正したクラブ登録の申請を受け付けました。事務局が内容を確認します。同じ申請を再度提出する必要はありません。',
            'invoice'=>'請求書を発行しました。ポータルで請求番号、金額、振込先をご確認ください。すでに振り込んだ場合は、再度振り込まずに事務局にお問い合わせください。',
            'payment'=>'入金を確認しました。ポータルで今回の入金と請求の残額をご確認ください。残額がある場合は、その金額のみお支払いください。年度承認は別の手続きです。',
            'approval'=>'クラブの年度登録を承認しました。ポータルで登録状況をご確認ください。年度開始前の承認では、年度が始まるまで資格は有効になりません。',
        };
        if($event==='invoice'&&isset($row['refund_id'],$row['due_at'])){
            $deadline=(new \DateTimeImmutable($row['due_at'],new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Asia/Tokyo'));
            $text.="\n返金後の年会費不足分の支払期限は".$deadline->format('Y年n月j日')."（日本時間）です。";
        }
        $url=PortalMailer::ORIGIN.$page;
        return ['JMRC近畿 クラブ登録の'.self::LABELS[$event],
            "JMRC近畿　".(int)$row['year']."年度　{$number}\n\n{$text}\n\n申請したアカウントでサインインしてください。\n{$url}\n\nお問い合わせ先　".self::COPY];
    }

    /** 宛先は共通アカウントから再取得する。入力欄の連絡先や操作した事務局のアドレスは使わない。 */
    public static function target(PDO $db,string $type,int $id,int $invoice):array|false
    {
        if($type==='intake'){
            $sql="SELECT t.id intake_id,t.year,t.applicant_user_id FROM portal_club_intakes t WHERE t.id=? AND t.application_id NOT IN (SELECT id FROM portal_applications WHERE status='cancelled')";
            $args=[$id];
        }else{
            $sql="SELECT t.id intake_id,cy.id year_id,cy.year,a.applicant_user_id,i.id invoice_id,
                    i.status invoice_status,i.due_at,a.status approval_status,cy.status year_status,
                    s.refund_id,j.invoice_id joining
                FROM portal_club_years cy JOIN portal_applications a ON a.id=cy.application_id AND a.kind='club' AND a.year=cy.year
                LEFT JOIN portal_club_intakes t ON t.club_year_id=cy.id AND t.application_id=a.id AND t.review_state='linked'
                LEFT JOIN portal_invoices i ON i.id=? AND i.payer_club_year_id=cy.id AND i.application_id=a.id
                LEFT JOIN portal_refund_shortfalls s ON s.invoice_id=i.id
                LEFT JOIN portal_club_joining_charges j ON j.invoice_id=i.id
                WHERE cy.id=? AND (t.id IS NULL OR t.applicant_user_id=a.applicant_user_id)";
            $args=[$invoice,$id];
        }
        $q=$db->prepare("SELECT r.*,u.email FROM ($sql) r JOIN users u ON u.id=r.applicant_user_id
            JOIN portal_account_controls c ON c.user_id=u.id WHERE u.email_verified=1 AND c.status='active'");
        $q->execute($args);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        return count($rows)===1 && (int)($rows[0]['invoice_id']??0)===$invoice?$rows[0]:false;
    }

    /** 入金確定後の最新状態を年度承認と同じ条件で判定し、満額になった充当ごとに一度だけ依頼する。 */
    private static function requestApproval(PDO $db,int $actor,int $id):void
    {
        try{
            // 年度行で同時入金を直列化する。入金の訂正後に再び満額になれば別の充当番号になる。
            $db->beginTransaction();
            $q=$db->prepare("SELECT cy.year,cy.category_digit,a.applicant_user_id,t.id AS intake_id
                FROM portal_club_years cy JOIN portal_applications a ON a.id=cy.application_id AND a.kind='club' AND a.year=cy.year
                JOIN portal_club_categories cc ON cc.category_digit=cy.category_digit AND cc.enabled=1
                LEFT JOIN portal_club_intakes t ON t.club_year_id=cy.id AND t.application_id=a.id AND t.review_state='linked'
                WHERE cy.id=? AND cy.status='pending' AND a.status='submitted' FOR UPDATE");
            $q->execute([$id]);
            $row=$q->fetch(PDO::FETCH_ASSOC);
            if(!$row || !(new ClubEligibility($db))->evaluate($id)['paid']){$db->rollBack();return;}
            ClubFeePolicy::requireRegistrationCategory((int)$row['year'],$row['category_digit']);
            ClubIntakePolicy::requireClubStarted($db,$id);
            $q=$db->prepare("SELECT MAX(al.id) FROM portal_invoice_charge_targets ch
                JOIN portal_allocations al ON al.invoice_line_id=ch.invoice_line_id AND al.amount_yen>0
                JOIN portal_payments p ON p.id=al.payment_id AND p.status='confirmed' WHERE ch.club_year_id=?");
            $q->execute([$id]);
            $allocation=$q->fetchColumn();
            if(!$allocation){$db->rollBack();return;}
            $key='club:request:'.$id.':'.$allocation;
            $q=$db->prepare("SELECT id FROM portal_audit_events WHERE entity_type='club_approval_mail' AND entity_id=? AND request_id=? LIMIT 1");
            $q->execute([$id,$key]);
            if($q->fetchColumn()){$db->rollBack();return;}
            $log=$db->prepare("INSERT INTO portal_audit_events(actor_user_id,action,entity_type,entity_id,request_id,changes_redacted,occurred_at)
                VALUES(?,?,'club_approval_mail',?,?,'{}',UTC_TIMESTAMP(6))");
            $log->execute([$actor,'STARTED',$id,$key]);
            $db->commit();

            // 申請者本人は自己承認不可。兼務や権限の重複があっても、同じアドレスには個別に1通だけ送る。
            $recipients=[];
            $address=$db->prepare('SELECT email FROM users WHERE id=?');
            foreach((new ClubDuties($db))->actors('approve') as $user){
                if($user===(int)$row['applicant_user_id']){continue;}
                $address->execute([$user]);
                $email=trim((string)$address->fetchColumn());
                $recipients[strtolower($email)]=$email;
            }
            $intake=(int)$row['intake_id'];
            $number=$intake?'申請番号 '.$intake:'年度登録番号 '.$id;
            $url=PortalMailer::ORIGIN.($intake?'/manage/club-finance.php?intake='.$intake:'/manage/clubs.php?id='.$id);
            $title='【承認依頼】JMRC近畿 クラブ登録の年度承認（'.$row['year'].'年度・'.$number.'）';
            $button=$intake?'年度登録を承認する':'入金確認済みの年度登録を承認';
            $body="クラブ会費の入金確認が完了しました。\n{$row['year']}年度　{$number}\n\n"
                ."承認者のアカウントでサインインし、申請内容と入金額をご確認ください。\n"
                .($intake?"画面下の「年度登録の承認」で確認欄にチェックを入れてください。\n":'')
                ."問題がなければ「{$button}」を押してください。\n{$url}\n\n"
                ."すでに別の担当者が承認した場合は、操作は不要です。";
            $sent=0;
            foreach($recipients as $email){
                try{self::$mailer->send($email,$title,$body);$sent++;}catch(\Throwable){}
            }
            $result=match(true){
                !$recipients=>'NO_RECIPIENT',
                !$sent=>'FAILED',
                $sent<count($recipients)=>'PARTIAL',
                default=>'ACCEPTED',
            };
            $log->execute([$actor,$result,$id,$key]);
        }catch(\Throwable){
            // 入金はすでに確定している。通知失敗で入金をやり直させたり、申請者への案内を止めたりしない。
            try{if($db->inTransaction()){$db->rollBack();}}catch(\Throwable){}
            error_log('Club approval mail incomplete: '.$id);
        }
    }

    /** 送信は各サービスの新規確定分に限る。版・請求・入金ごとに送信開始を残し、失敗や応答不明でも自動再送しない。 */
    public static function send(PDO $db,int $actor,string $event,string $type,int $id,int $sequence,int $invoice=0):void
    {
        if(!self::$mailer || $db->inTransaction()){return;}
        if($type==='year'&&in_array($event,['payment','allocation'],true)){
            self::requestApproval($db,$actor,$id);
            if($event==='allocation'){return;}
        }
        try{
            $entity='club_mail_'.$type;
            $key='club:'.$event.':'.$id.':'.$sequence;
            $log=$db->prepare("INSERT INTO portal_audit_events(actor_user_id,action,entity_type,entity_id,request_id,changes_redacted,occurred_at)
                VALUES(?,?,?,?,?,'{}',UTC_TIMESTAMP(6))");
            // 申請単位で送信の予約だけを直列化し、配送中に業務行のロックを保持しない。
            $db->beginTransaction();
            $table=$type==='intake'?'portal_club_intakes':'portal_club_years';
            $lock=$db->prepare("SELECT id FROM $table WHERE id=? FOR UPDATE");
            $lock->execute([$id]);
            $check=$db->prepare('SELECT id FROM portal_audit_events WHERE entity_type=? AND entity_id=? AND request_id=? LIMIT 1');
            $check->execute([$entity,$id,$key]);
            if(!$lock->fetchColumn() || $check->fetchColumn()){$db->rollBack();return;}
            $log->execute([$actor,'STARTED',$entity,$id,$key]);
            $db->commit();
            $row=self::target($db,$type,$id,$invoice);
            $result='FAILED';
            if($row){
                [$title,$body]=self::message($event,$row);
                $accepted=false;
                try{self::$mailer->send($row['email'],$title,$body);$accepted=true;}catch(\Throwable){}
                $copy=$accepted;
                if(strcasecmp($row['email'],self::COPY)!==0){
                    $copy=false;
                    try{self::$mailer->send(self::COPY,'【控え】'.$title,$body);$copy=true;}catch(\Throwable){}
                }
                $result=$accepted?($copy?'BOTH':'APPLICANT'):($copy?'COPY':'FAILED');
            }
            $log->execute([$actor,$result,$entity,$id,$key]);
        }catch(\Throwable){
            try{if($db->inTransaction()){$db->rollBack();}}catch(\Throwable){}
            error_log('Club mail processing incomplete: '.$key);
        }
    }

    /** 元の送信と再送を同じキーでまとめる。再送を重ねても古い通知や担当者の記録を隠さない。 */
    public static function history(PDO $db,string $type,int $id,bool $details=false):array
    {
        $sql="SELECT id,entity_type,action,actor_user_id,request_id,occurred_at FROM portal_audit_events
              WHERE entity_id=? AND (entity_type IN (?,?)";
        if($type==='intake'){
            $sql.=" OR (entity_type='club_intake' AND action IN ('CLUB_RETURN_MAIL_SENT','CLUB_RETURN_MAIL_BOTH','CLUB_RETURN_MAIL_FAILED'))";
        }
        if($type==='year'){$sql.=" OR entity_type='club_approval_mail'";}
        $q=$db->prepare($sql.') ORDER BY id DESC');
        $q->execute([$id,'club_mail_'.$type,'club_resend_'.$type]);
        $groups=[];
        foreach($q as $r){
            $key=$r['request_id'];
            $time=(new \DateTimeImmutable($r['occurred_at'],new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Asia/Tokyo'));
            $when=$time->format('Y/m/d H:i:s');
            $action=$r['action'];
            $g=&$groups[$key];
            $g['latest']??=(int)$r['id'];
            if($r['entity_type']==='club_resend_'.$type){
                $g['pending']??=$action==='RESEND_STARTED';
                // 1回につき予約と結果の2行。結果がない場合だけ予約行を表示する。
                if($action==='RESEND_STARTED'&&($g['paired']??false)){$g['paired']=false;continue;}
                $g['paired']=$action!=='RESEND_STARTED';
                $status=match($action){
                    'RESEND_ACCEPTED'=>'メールサーバーが受け付けました',
                    'RESEND_FAILED'=>'送信未確認。配送記録を確認してください',
                    default=>'送信結果を確認中。再送はできません',
                };
                $g['attempts'][]=$when.'　再送　担当者ID '.$r['actor_user_id'].'　'.$status;
                continue;
            }
            if(isset($g['summary'])){continue;}
            // 担当者宛ての依頼を申請者への再送候補にしない。
            if($r['entity_type']==='club_approval_mail'){
                $status=match($action){
                    'ACCEPTED'=>'送信受付',
                    'PARTIAL'=>'一部の送信が未確認です。配送記録を確認してください',
                    'NO_RECIPIENT'=>'送信できる承認者がいません。担当者の権限を確認してください',
                    'FAILED'=>'送信未確認。配送記録を確認してください',
                    default=>'送信結果を確認中',
                };
                $g+=['summary'=>$when.'　承認者への年度承認依頼　'.$status,'time'=>$when,'available'=>false,'key'=>$key];
                continue;
            }
            $returned=$r['entity_type']==='club_intake';
            $label=$returned?'差し戻し':(self::LABELS[explode(':',$key)[1]??'']??'通知');
            $status=match($action){
                'BOTH','CLUB_RETURN_MAIL_BOTH'=>'申請者宛てと事務局の控えを送信受付',
                'APPLICANT','CLUB_RETURN_MAIL_SENT'=>'申請者宛てのみ送信受付。控えは送信未確認',
                'COPY'=>'控えのみ送信受付。申請者宛ては送信未確認',
                'FAILED','CLUB_RETURN_MAIL_FAILED'=>'送信未確認。配送記録を確認してください',
                default=>'送信結果を確認中',
            };
            $g['summary']=$when.'　'.$label.'　'.$status;
            $g['time']=$when;
            $g['available']=!($g['pending']??false)&&$action!=='STARTED';
            $g['key']=$key;
        }
        unset($g);
        $rows=array_filter($groups,static fn($row)=>isset($row['summary']));
        return $details?array_values($rows):array_column($rows,'summary');
    }
}
