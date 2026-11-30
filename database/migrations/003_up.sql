-- 003_up.sql — record Terms of Service / Privacy Policy acceptance on user accounts (registration consent proof).
-- Backward compatible: nullable columns only.
SET time_zone = '+08:00';

ALTER TABLE users
  ADD COLUMN terms_version VARCHAR(20) NULL AFTER password_changed_at,
  ADD COLUMN terms_accepted_at DATETIME NULL AFTER terms_version,
  ADD COLUMN terms_accepted_ip VARCHAR(45) NULL AFTER terms_accepted_at;
