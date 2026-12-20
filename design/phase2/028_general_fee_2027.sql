-- Path: design/phase2/028_general_fee_2027.sql
-- 2027年度Generalの年会費だけを登録する。時刻はUTC。本人受付と正本は変更しない。
-- 年度設定が計画どおりで、無効な行を含めて同じ区分が未登録の場合だけ追加する。
-- 実行側で年度行をロックし、追加後の件数・期間・金額を検証してから確定する。
INSERT INTO portal_fee_rules(year,purpose_code,member_type,amount_yen,charge_unit,valid_from,valid_until,enabled)
SELECT y.year,'membership_fee','general',2000,'year',y.valid_from,y.valid_until,1
FROM portal_years y
WHERE y.year=2027 AND y.source_mode='shadow'
  AND y.member_self_open_at=y.valid_from AND y.valid_from='2026-12-31 15:00:00'
  AND y.valid_until='2027-12-31 15:00:00'
  AND NOT EXISTS (SELECT 1 FROM portal_fee_rules f
    WHERE f.year=y.year AND f.purpose_code='membership_fee' AND f.member_type='general');
