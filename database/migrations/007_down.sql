-- 007_down.sql — remove the name-part columns; full_name keeps the whole name.
ALTER TABLE users
  DROP COLUMN name_suffix,
  DROP COLUMN last_name,
  DROP COLUMN middle_name,
  DROP COLUMN first_name;
