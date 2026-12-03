-- Path: design/phase2/021_club_identity.sql
-- 機能: JAF番号の重複を許し、クラブの同一性は内部ID・旧台帳ID・明示照合した名簿参照で保持する。
-- 001～020適用後に実行する。年度の6桁コード一意制約・外部キー・既存値は変更しない。
ALTER TABLE portal_clubs
  DROP INDEX fixed_code,
  ADD INDEX ix_portal_clubs_jaf_number (fixed_code),
  ADD COLUMN roster2026_code CHAR(6) CHARACTER SET ascii COLLATE ascii_bin NULL,
  ADD UNIQUE KEY uq_portal_clubs_roster2026 (roster2026_code),
  ADD CONSTRAINT chk_portal_clubs_roster2026 CHECK (roster2026_code IS NULL OR roster2026_code REGEXP '^[1-9][0-9]{5}$');
