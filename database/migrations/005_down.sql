-- 005_down.sql — roll back platform SaaS subscription billing tables.
DROP TABLE IF EXISTS subscription_payments;
DROP TABLE IF EXISTS subscription_invoices;
