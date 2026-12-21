-- Path: design/phase2/032_registered_organization_fees_2027.sql
-- 031適用後の2027年度の公認団体・加盟団体だけを、準加盟団体と同じ登録団体の年会費に戻す。
-- 入会金、既存の申請と請求、他年度、他の金額に変更された行には触れない。
UPDATE portal_club_fee_profiles
SET annual_yen = 20000
WHERE year = 2027 AND membership_kind IN ('regular','supporting')
  AND enabled = 1 AND joining_yen = 10000
  AND ((jaf_kind = 'official_org' AND annual_yen = 50000)
    OR (jaf_kind = 'organization' AND annual_yen = 30000));
