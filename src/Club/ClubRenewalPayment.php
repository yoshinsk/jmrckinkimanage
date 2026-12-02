<?php
// Path: src/Club/ClubRenewalPayment.php
// 機能: N29・N30の全額入金確認期限と追加入会金を読み取りだけで判定する。請求・入金を変更しない。
declare(strict_types=1);
namespace Jmrc\Club;
use PDO;
use DateTimeImmutable;
use DateTimeZone;
use Jmrc\Auth\HttpFailure;
final class ClubRenewalPayment
{
    public function __construct(private readonly PDO $db){}
    /** 期限は日本時間4月1日0時の直前まで。銀行の入金日ではなく、確認・充当を完了した時刻で判定する。 */
    public function evaluate(int $clubYear,?DateTimeImmutable $at=null):array
    {
        $s=$this->db->prepare("SELECT cy.year,i.registration_kind,i.joining_yen,i.jaf_kind,ch.invoice_line_id,ch.amount_yen,
            f.joining_yen AS normal_joining FROM portal_club_years cy
            LEFT JOIN portal_club_intakes i ON i.club_year_id=cy.id AND i.review_state='linked'
            LEFT JOIN portal_club_charges ch ON ch.club_year_id=cy.id
            LEFT JOIN portal_club_fee_profiles f ON f.year=i.year AND f.jaf_kind=i.jaf_kind AND f.membership_kind=i.membership_kind AND f.enabled=1 WHERE cy.id=?");
        $s->execute([$clubYear]);$r=$s->fetch(PDO::FETCH_ASSOC)?:throw new HttpFailure(404,'年度クラブがありません');
        $s=$this->db->prepare("SELECT c.*,v.status,COALESCE((SELECT SUM(a.amount_yen) FROM portal_allocations a JOIN portal_payments p ON p.id=a.payment_id WHERE a.invoice_line_id=c.invoice_line_id AND p.status='confirmed'),0) AS paid_yen FROM portal_club_joining_charges c JOIN portal_invoices v ON v.id=c.invoice_id WHERE c.club_year_id=?");$s->execute([$clubYear]);$extra=$s->fetch(PDO::FETCH_ASSOC);
        $due=0;$timely=null;$cutoff=null;$review=false;
        // 確定した2027年度の更新だけを対象とする。新規・旧台帳だけの年度・別年度へ遡及しない。
        if((int)$r['year']===2027&&$r['registration_kind']==='renewal'&&(int)$r['joining_yen']===0&&($r['normal_joining']===null||(int)$r['normal_joining']>0)){
            $cutoff=new DateTimeImmutable('2027-04-01T00:00:00+09:00');
            $stamp=$cutoff->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
            $s=$this->db->prepare("SELECT COALESCE(SUM(a.amount_yen),0) FROM portal_allocations a JOIN portal_payments p ON p.id=a.payment_id WHERE a.invoice_line_id=? AND a.created_at<? AND p.confirmed_at<? AND p.status='confirmed'");$s->execute([$r['invoice_line_id'],$stamp,$stamp]);
            $timely=$r['amount_yen']!==null&&(int)$s->fetchColumn()>=(int)$r['amount_yen'];
            if($timely&&($at??new DateTimeImmutable('now',new DateTimeZone('UTC'))) >= $cutoff){
                // N37回答待ち: 期限内の満額確認後に取消がある場合、免除の維持・取消を推測しない。
                $s=$this->db->prepare('SELECT COUNT(*) FROM portal_allocations WHERE invoice_line_id=? AND amount_yen<0 AND created_at>=?');$s->execute([$r['invoice_line_id'],$stamp]);$review=(int)$s->fetchColumn()>0;
            }
            if(($at??new DateTimeImmutable('now',new DateTimeZone('UTC'))) >= $cutoff&&!$timely){
                if($r['normal_joining']===null){throw new HttpFailure(503,'更新期限後の入会金マスターを確認してください');}
                $due=(int)$r['normal_joining'];
            }
        }
        // 発行済みの追加請求は、後日のマスター変更や任意時計で消さない。原請求との相殺もしない。
        $required=max($due,(int)($extra['amount_yen']??0));$paid=(int)($extra['paid_yen']??0);
        return ['joining_required_yen'=>$required,'joining_charge_yen'=>(int)($extra['amount_yen']??0),'joining_invoice_id'=>$extra?(int)$extra['invoice_id']:null,
            'joining_paid_yen'=>$paid,'joining_paid'=>$required===0||($extra&&(int)$extra['amount_yen']===$required&&$paid===$required&&in_array($extra['status'],['issued','finalized'],true)),
            'renewal_paid_by_deadline'=>$timely,'renewal_deadline'=>$cutoff?->format(DATE_ATOM),'renewal_review_required'=>$review];
    }
}
