-- Path: design/phase2/025_club_refund_reviews.sql
-- 機能: 返金先の照合と再依頼・振込結果を追記で保存。口座や氏名を照合記録に転記しない。
CREATE TABLE portal_club_refund_reviews (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  refund_id BIGINT UNSIGNED NOT NULL,
  step VARCHAR(16) NOT NULL,
  payment_id BIGINT UNSIGNED NOT NULL,
  club_year_id BIGINT UNSIGNED NOT NULL,
  invoice_id BIGINT UNSIGNED NOT NULL,
  representative_id BIGINT UNSIGNED NULL,
  actor_id BIGINT UNSIGNED NOT NULL,
  basis_cipher MEDIUMBLOB NULL,
  occurred_at DATETIME(6) NOT NULL,
  FOREIGN KEY (refund_id) REFERENCES portal_refunds(id),
  FOREIGN KEY (payment_id) REFERENCES portal_payments(id),
  FOREIGN KEY (club_year_id) REFERENCES portal_club_years(id),
  FOREIGN KEY (invoice_id) REFERENCES portal_invoices(id),
  FOREIGN KEY (representative_id) REFERENCES users(id),
  FOREIGN KEY (actor_id) REFERENCES users(id),
  CHECK (step IN ('match','verify','retry','paid')),
  INDEX (refund_id,step,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 全般の役職がない場合は、この返金の本人確認記録を必須とする。
ALTER TABLE portal_club_refund_accounts MODIFY grant_id BIGINT UNSIGNED NULL;
