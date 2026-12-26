-- Path: design/phase2/033_club_fee_parts.sql
-- 機能: N61。入金時に事務局が指定した年会費と入会金の内訳を保持する。適用は隔離試験のみ。
-- 権限設定と正式な台帳への転記は別工程。入金、請求、充当を作成・更新しない。
CREATE TABLE portal_club_fee_parts (
  payment_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  allocation_id BIGINT UNSIGNED NOT NULL UNIQUE,
  invoice_line_id BIGINT UNSIGNED NOT NULL,
  paid_on DATE NOT NULL,
  received_yen BIGINT NOT NULL,
  annual_yen BIGINT NOT NULL,
  joining_yen BIGINT NOT NULL,
  recorded_by BIGINT UNSIGNED NOT NULL,
  recorded_at DATETIME(6) NOT NULL,
  FOREIGN KEY (payment_id) REFERENCES portal_payments(id) ON DELETE RESTRICT,
  FOREIGN KEY (allocation_id) REFERENCES portal_allocations(id) ON DELETE RESTRICT,
  FOREIGN KEY (invoice_line_id) REFERENCES portal_invoice_lines(id) ON DELETE RESTRICT,
  FOREIGN KEY (recorded_by) REFERENCES users(id) ON DELETE RESTRICT,
  CHECK (received_yen>0 AND annual_yen>=0 AND joining_yen>=0 AND annual_yen+joining_yen=received_yen)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
