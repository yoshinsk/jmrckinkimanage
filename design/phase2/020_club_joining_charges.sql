-- Path: design/phase2/020_club_joining_charges.sql
-- 機能: N29・N30の期限超過入会金を元の年会費請求と分けて一度だけ保存する。
CREATE TABLE portal_club_joining_charges (
  club_year_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  invoice_id BIGINT UNSIGNED NOT NULL UNIQUE,
  invoice_line_id BIGINT UNSIGNED NOT NULL UNIQUE,
  amount_yen BIGINT NOT NULL CHECK (amount_yen>0),
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  FOREIGN KEY (club_year_id) REFERENCES portal_club_charges(club_year_id) ON DELETE RESTRICT,
  FOREIGN KEY (invoice_line_id,invoice_id,club_year_id) REFERENCES portal_invoice_lines(id,invoice_id,club_year_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE OR REPLACE VIEW portal_invoice_charge_targets AS
  SELECT invoice_id,invoice_line_id,amount_yen,membership_id,NULL AS club_year_id FROM portal_membership_charges
  UNION ALL SELECT invoice_id,invoice_line_id,amount_yen,NULL AS membership_id,club_year_id FROM portal_club_charges
  UNION ALL SELECT invoice_id,invoice_line_id,amount_yen,NULL AS membership_id,club_year_id FROM portal_club_joining_charges;
