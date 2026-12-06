-- 004_up.sql — configurable SaaS plan definitions and per-module tenant entitlements.
SET time_zone = '+08:00';

CREATE TABLE IF NOT EXISTS plan_definitions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  plan_key VARCHAR(32) NOT NULL,
  name VARCHAR(80) NOT NULL,
  tagline VARCHAR(200) NOT NULL DEFAULT '',
  monthly_price_php DECIMAL(10,2) NULL,
  max_users INT UNSIGNED NULL,
  allow_custom_branding TINYINT(1) NOT NULL DEFAULT 0,
  allow_subdomain TINYINT(1) NOT NULL DEFAULT 0,
  modules_json LONGTEXT NOT NULL,
  sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  is_deleted TINYINT(1) NOT NULL DEFAULT 0,
  deleted_at DATETIME NULL,
  deleted_by INT UNSIGNED NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_by INT UNSIGNED NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uk_plan_definitions_key (plan_key),
  KEY idx_plan_definitions_active_sort (is_deleted, is_active, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO plan_definitions (plan_key, name, tagline, monthly_price_php, max_users, allow_custom_branding, allow_subdomain, modules_json, sort_order) VALUES
('free', 'Free', 'For solo technicians getting started', NULL, 1, 0, 0, '{"public_storefront":true,"inquiry_queue":true,"customer_crm":true,"ac_registry":true,"service_history":false,"invoicing":false,"ar_payments":false,"brand_customizer":false,"expense_tracker":false,"financial_reports":false,"subdomain_routing":false}', 1),
('starter', 'Starter', 'For small shops with a few technicians', NULL, 5, 0, 0, '{"public_storefront":true,"inquiry_queue":true,"customer_crm":true,"ac_registry":true,"service_history":true,"invoicing":true,"ar_payments":true,"brand_customizer":false,"expense_tracker":false,"financial_reports":false,"subdomain_routing":false}', 2),
('pro', 'Pro', 'For growing businesses that sell and service', NULL, 15, 1, 1, '{"public_storefront":true,"inquiry_queue":true,"customer_crm":true,"ac_registry":true,"service_history":true,"invoicing":true,"ar_payments":true,"brand_customizer":true,"expense_tracker":true,"financial_reports":true,"subdomain_routing":true}', 3),
('enterprise', 'Enterprise', 'For multi-branch operations', NULL, NULL, 1, 1, '{"public_storefront":true,"inquiry_queue":true,"customer_crm":true,"ac_registry":true,"service_history":true,"invoicing":true,"ar_payments":true,"brand_customizer":true,"expense_tracker":true,"financial_reports":true,"subdomain_routing":true}', 4)
ON DUPLICATE KEY UPDATE sort_order = VALUES(sort_order);
