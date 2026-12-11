-- 007_up.sql — store the account owner's name in parts (first, middle, last, suffix) alongside full_name.
SET time_zone = '+08:00';

ALTER TABLE users
  ADD COLUMN first_name VARCHAR(60) NULL AFTER full_name,
  ADD COLUMN middle_name VARCHAR(60) NULL AFTER first_name,
  ADD COLUMN last_name VARCHAR(60) NULL AFTER middle_name,
  ADD COLUMN name_suffix VARCHAR(10) NULL AFTER last_name;
