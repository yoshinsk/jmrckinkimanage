-- Path: design/phase2/026_club_refund_followup.sql
-- N62 原本は残し、差し戻しと再提出の理由を暗号化して追記する。
CREATE TABLE portal_refund_revisions (
  refund_id BIGINT UNSIGNED NOT NULL,
  club_year_id BIGINT UNSIGNED NOT NULL,
  FOREIGN KEY (club_year_id) REFERENCES portal_club_years(id),
  step VARCHAR(12) NOT NULL,
  successor_id BIGINT UNSIGNED NULL UNIQUE,
  actor_id BIGINT UNSIGNED NOT NULL,
  basis_cipher MEDIUMBLOB NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY(refund_id,step),
  FOREIGN KEY (refund_id) REFERENCES portal_refunds(id),
  FOREIGN KEY (successor_id) REFERENCES portal_refunds(id),
  FOREIGN KEY (actor_id) REFERENCES users(id),
  CHECK ((step='return' AND successor_id IS NULL) OR (step='correct' AND successor_id IS NOT NULL AND successor_id<>refund_id))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- N63 年会費に充当した返金だけを確認する。0円は不足なし。期限・資格の自動停止は設定しない。
CREATE TABLE portal_refund_shortfalls (
  refund_id BIGINT UNSIGNED PRIMARY KEY,
  club_year_id BIGINT UNSIGNED NOT NULL,
  actor_id BIGINT UNSIGNED NOT NULL,
  amount_yen BIGINT NOT NULL,
  invoice_id BIGINT UNSIGNED NULL UNIQUE,
  invoice_line_id BIGINT UNSIGNED NULL UNIQUE,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  FOREIGN KEY (refund_id) REFERENCES portal_refunds(id),
  FOREIGN KEY (club_year_id) REFERENCES portal_club_charges(club_year_id),
  FOREIGN KEY (actor_id) REFERENCES users(id),
  FOREIGN KEY (invoice_line_id,invoice_id,club_year_id) REFERENCES portal_invoice_lines(id,invoice_id,club_year_id),
  CHECK ((amount_yen=0 AND invoice_id IS NULL AND invoice_line_id IS NULL)
    OR (amount_yen>0 AND invoice_id IS NOT NULL AND invoice_line_id IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
