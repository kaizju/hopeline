-- Back up first and test this migration on a copy of the database.
-- mysqldump -u root hopeline > hopeline_backup_YYYYMMDD.sql

UPDATE users SET contact_no = NULL WHERE contact_no = '';

-- If this returns rows, fix the duplicates before continuing.
SELECT contact_no, COUNT(*) AS duplicate_count
FROM users
WHERE contact_no IS NOT NULL
GROUP BY contact_no
HAVING COUNT(*) > 1;

ALTER TABLE users
  ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0 AFTER is_verified,
  ADD UNIQUE KEY uq_users_contact (contact_no);

INSERT IGNORE INTO settings (setting_key, setting_value)
SELECT 'setup_completed', NOW() FROM users
WHERE role = 'admin' LIMIT 1;
