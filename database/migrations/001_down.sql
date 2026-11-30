-- 001_down.sql — rollback of 001_up.sql (drops all core tables, child tables first).
-- DESTRUCTIVE: only run against development/test databases or after a verified backup.
ALTER TABLE inquiries DROP FOREIGN KEY fk_inquiries_customer;
DROP TABLE IF EXISTS audit_logs;
DROP TABLE IF EXISTS expenses;
DROP TABLE IF EXISTS payments;
DROP TABLE IF EXISTS invoice_items;
DROP TABLE IF EXISTS service_logs;
DROP TABLE IF EXISTS invoices;
DROP TABLE IF EXISTS customer_units;
DROP TABLE IF EXISTS customers;
DROP TABLE IF EXISTS inquiries;
DROP TABLE IF EXISTS user_tokens;
DROP TABLE IF EXISTS users;
DROP TABLE IF EXISTS businesses;
