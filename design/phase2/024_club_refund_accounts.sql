-- Path: design/phase2/024_club_refund_accounts.sql
-- 機能: 返金ごとの口座依頼と確認を記録。返金の承認、送金、完了は既存の返金記録で管理する。
CREATE TABLE portal_club_refund_accounts (
  refund_id BIGINT UNSIGNED PRIMARY KEY,
  club_year_id BIGINT UNSIGNED NOT NULL,
  representative_id BIGINT UNSIGNED NOT NULL,
  grant_id BIGINT UNSIGNED NOT NULL,
  requested_by BIGINT UNSIGNED NOT NULL,
  requested_at DATETIME(6) NOT NULL,
  account_cipher MEDIUMBLOB NULL,
  confirmed_at DATETIME(6) NULL,
  FOREIGN KEY (refund_id) REFERENCES portal_refunds(id),
  FOREIGN KEY (club_year_id) REFERENCES portal_club_years(id),
  FOREIGN KEY (representative_id) REFERENCES users(id),
  FOREIGN KEY (grant_id) REFERENCES portal_user_role_grants(id),
  FOREIGN KEY (requested_by) REFERENCES users(id),
  CHECK ((confirmed_at IS NULL) = (account_cipher IS NULL)),
  INDEX (representative_id, refund_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
