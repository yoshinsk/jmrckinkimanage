-- Path: design/phase2/checks/fee_receipts.sql
-- 機能: N33の会計連携前に確認済み入金の内訳を照合する。台帳への書込みや承認は行わない。
-- 同一の入金を手動とCSVの両方で確認した場合も、照合済みの入金番号を一つだけ返す。
WITH bank_days AS (
    SELECT COALESCE(payment_id, duplicate_payment_id) AS payment_id,
           MIN(reviewed_date) AS first_day, MAX(reviewed_date) AS last_day
    FROM portal_yucho_rows
    WHERE status IN ('confirmed', 'duplicate')
    GROUP BY COALESCE(payment_id, duplicate_payment_id)
), allocations AS (
    -- 元の充当と取消の両方を確認対象に残す。締め後の訂正を新たな収入とみなさない。
    SELECT payment_id, COUNT(*) AS parts, MIN(invoice_line_id) AS line_id,
           SUM(amount_yen) AS applied, COUNT(reverses_id) AS corrections
    FROM portal_allocations
    GROUP BY payment_id
), receipts AS (
    SELECT p.id AS payment_id, p.amount_yen, p.source_type,
           -- 旧手入力で確認日時しかない場合や、明細の日付が食い違う場合は日付を補わない。
           CASE WHEN b.first_day <> b.last_day OR
                     (p.source_type='manual' AND p.received_at=p.confirmed_at AND b.first_day IS NULL)
                THEN NULL ELSE COALESCE(b.first_day, DATE(p.received_at + INTERVAL 9 HOUR)) END AS paid_on,
           p.confirmed_at + INTERVAL 9 HOUR AS confirmed_jst,
           CASE
             WHEN EXISTS (SELECT 1 FROM portal_refunds f WHERE f.payment_id=p.id
                          AND f.status IN ('requested','approved','paid')) THEN 'review_refund'
             WHEN a.corrections > 0 THEN 'review_correction'
             WHEN a.parts IS NULL OR a.parts <> 1 OR a.applied <> p.amount_yen THEN 'review_allocation'
             WHEN i.id IS NULL OR i.account_id <> p.account_id OR i.status NOT IN ('issued','finalized')
               OR a.applied > l.amount_yen THEN 'review_invoice'
             WHEN m.invoice_line_id IS NOT NULL AND l.purpose_code='membership_fee'
               AND i.payer_user_id IS NOT NULL AND i.payer_club_year_id IS NULL THEN 'member_fee'
             -- 入会金の別請求も請求上の用途はclub_fee。年会費に混ぜない。
             WHEN j.invoice_line_id IS NOT NULL THEN 'review_joining'
             WHEN c.invoice_line_id IS NOT NULL AND l.purpose_code='club_fee'
               AND i.payer_club_year_id=c.club_year_id AND i.payer_user_id IS NULL THEN
               CASE WHEN t.club_year_id IS NULL THEN 'review_legacy'
                    WHEN t.joining_yen > 0 THEN 'review_combined'
                    WHEN t.annual_yen=l.amount_yen THEN 'club_fee'
                    ELSE 'review_invoice' END
             ELSE 'review_other'
           END AS category
    FROM portal_payments p
    LEFT JOIN bank_days b ON b.payment_id=p.id
    LEFT JOIN allocations a ON a.payment_id=p.id
    LEFT JOIN portal_invoice_lines l ON l.id=a.line_id
    LEFT JOIN portal_invoices i ON i.id=l.invoice_id
    LEFT JOIN portal_membership_charges m ON m.invoice_line_id=l.id AND m.invoice_id=i.id AND m.membership_id=l.membership_id
    LEFT JOIN portal_club_charges c ON c.invoice_line_id=l.id AND c.invoice_id=i.id AND c.club_year_id=l.club_year_id
    LEFT JOIN portal_club_joining_charges j ON j.invoice_line_id=l.id AND j.invoice_id=i.id
    LEFT JOIN portal_club_intakes t ON t.club_year_id=c.club_year_id AND t.review_state='linked'
    WHERE p.status='confirmed'
)
-- 1入金1行。会員年度に関係なく実入金日を使用。年月の矛盾は自動判断しない。
SELECT payment_id, source_type, amount_yen, paid_on, confirmed_jst,
       CASE WHEN paid_on IS NULL OR confirmed_jst IS NULL OR paid_on > DATE(confirmed_jst) THEN 'review_date' ELSE category END AS classification
FROM receipts
ORDER BY payment_id;
