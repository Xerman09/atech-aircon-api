-- 003_down.sql — rollback of 003_up.sql.
ALTER TABLE users
  DROP COLUMN terms_accepted_ip,
  DROP COLUMN terms_accepted_at,
  DROP COLUMN terms_version;
