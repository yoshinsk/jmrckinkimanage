-- Path: design/phase2/031_club_organization_annual_2027.sql
-- 2027年度の公認団体・加盟団体の正会員と賛助会員が対象。018の後に適用し、既存の申請・請求は保持する。
UPDATE portal_club_fee_profiles
SET annual_yen = CASE jaf_kind WHEN 'official_org' THEN 50000 WHEN 'organization' THEN 30000 END
WHERE year = 2027 AND jaf_kind IN ('official_org','organization')
  AND membership_kind IN ('regular','supporting')
  AND enabled = 1 AND joining_yen = 10000 AND annual_yen = 20000;
