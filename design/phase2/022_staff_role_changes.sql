-- Path: design/phase2/022_staff_role_changes.sql
-- 機能: 担当者が申請した役職の登録・解除と決定を保存。既存の権限は書き換えない。
CREATE TABLE portal_staff_role_changes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  subject_id BIGINT UNSIGNED NOT NULL,
  role_id BIGINT UNSIGNED NOT NULL,
  operation ENUM('register','revoke') NOT NULL,
  requested_by BIGINT UNSIGNED NOT NULL,
  requested_at DATETIME(6) NOT NULL,
  reason VARCHAR(300) NOT NULL,
  term_until DATETIME(6) NULL,
  grant_id BIGINT UNSIGNED NULL,
  grant_version BIGINT UNSIGNED NULL,
  previous_grant JSON NULL,
  status ENUM('pending','approved','declined','withdrawn') NOT NULL DEFAULT 'pending',
  decided_by BIGINT UNSIGNED NULL,
  decided_at DATETIME(6) NULL,
  -- 同じ人・役職の未決申請を一つに絞り、決定後の履歴は残す。
  pending_key TINYINT AS (IF(status='pending',1,NULL)) PERSISTENT,
  UNIQUE (subject_id,role_id,pending_key),
  INDEX (status,id),
  FOREIGN KEY (subject_id) REFERENCES users(id),
  FOREIGN KEY (role_id) REFERENCES portal_roles(id),
  FOREIGN KEY (requested_by) REFERENCES users(id),
  FOREIGN KEY (decided_by) REFERENCES users(id),
  FOREIGN KEY (grant_id) REFERENCES portal_user_role_grants(id),
  CHECK (requested_by<>subject_id),
  CHECK (operation='register' OR (term_until IS NULL AND grant_id IS NOT NULL)),
  CHECK ((status='pending' AND decided_by IS NULL AND decided_at IS NULL)
      OR (status<>'pending' AND decided_by IS NOT NULL AND decided_at IS NOT NULL)),
  CHECK (status<>'approved' OR (decided_by<>subject_id AND decided_by<>requested_by))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
