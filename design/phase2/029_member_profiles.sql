-- Path: design/phase2/029_member_profiles.sql
-- General申請の本人情報と受取人情報を分離し、訂正時も旧版の暗号文を保持する。
CREATE TABLE portal_member_profiles (
  membership_id BIGINT UNSIGNED NOT NULL,
  revision INT UNSIGNED NOT NULL,
  personal_cipher BLOB NOT NULL,
  beneficiary_cipher BLOB NOT NULL,
  recorded_at DATETIME(6) NOT NULL,
  PRIMARY KEY (membership_id,revision),
  CONSTRAINT fk_member_profile_membership FOREIGN KEY (membership_id) REFERENCES portal_memberships(id),
  CONSTRAINT chk_member_profile_revision CHECK (revision > 0)
) ENGINE=InnoDB;
