-- Path: design/phase2/023_staff_invitations.sql
-- 機能: 招待専用の共通アカウント種別と受領記録。既存種別と競合した場合は中止する。
INSERT INTO roles(id,name) VALUES(4,'PORTAL_STAFF');
CREATE TABLE portal_staff_invitations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  email VARCHAR(190) NOT NULL,
  role_code VARCHAR(40) NOT NULL,
  invited_by BIGINT UNSIGNED NOT NULL,
  reason VARCHAR(300) NOT NULL,
  term_until DATETIME(6) NULL,
  token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
  created_at DATETIME(6) NOT NULL,
  expires_at DATETIME(6) NOT NULL,
  status ENUM('sending','sent','failed','cancelled','accepted','expired') NOT NULL,
  resolved_at DATETIME(6) NULL,
  accepted_by BIGINT UNSIGNED NULL,
  open_email VARCHAR(190) AS (IF(status IN ('sending','sent'),email,NULL)) PERSISTENT UNIQUE,
  FOREIGN KEY (invited_by) REFERENCES users(id),
  FOREIGN KEY (accepted_by) REFERENCES users(id),
  FOREIGN KEY (role_code) REFERENCES portal_roles(code),
  CHECK (role_code IN ('OFFICE','COMMITTEE','APPROVER')),
  CHECK ((status='accepted')=(accepted_by IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
