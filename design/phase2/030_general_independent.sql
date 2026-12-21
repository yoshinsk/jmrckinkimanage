-- Path: design/phase2/030_general_independent.sql
-- N72・N73。未所属は外部キーを空にする。照会用の登録名と新しい任意名を混ぜない。
ALTER TABLE portal_member_numbers MODIFY COLUMN club_year_id BIGINT UNSIGNED NULL;
ALTER TABLE portal_license_details ADD COLUMN jaf_entry_name_cipher MEDIUMBLOB NULL;
