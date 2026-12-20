-- Path: design/phase2/027_club_office_records.sql
-- N64～N67。既存行を補完せず、事務局の入力と停止の根拠を保存する。権限・受付設定は変更しない。
ALTER TABLE portal_club_intakes
 ADD jaf_current_on DATE NULL,
 ADD jaf_first_on DATE NULL,
 ADD jaf_revision INT UNSIGNED NOT NULL DEFAULT 0,
 ALGORITHM=INSTANT, LOCK=NONE;
ALTER TABLE portal_club_years
 ADD office_note_cipher MEDIUMBLOB NULL,
 ADD note_revision INT UNSIGNED NOT NULL DEFAULT 0,
 ADD shortfall_suspended_at DATETIME(6) NULL,
 ADD suspension_invoice_id BIGINT UNSIGNED NULL,
 ADD suspended_by BIGINT UNSIGNED NULL,
 ALGORITHM=INSTANT, LOCK=NONE;
ALTER TABLE portal_payments
 ADD passbook_on DATE NULL,
 ADD date_history MEDIUMTEXT NULL,
 ALGORITHM=INSTANT, LOCK=NONE;
