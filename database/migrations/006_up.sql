-- 006_up.sql — log of subscription payment reminder emails sent to client businesses.
SET time_zone = '+08:00';

CREATE TABLE IF NOT EXISTS subscription_reminders (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  subscription_invoice_id BIGINT UNSIGNED NOT NULL,
  business_id BIGINT UNSIGNED NOT NULL,
  kind ENUM('due_soon','due_today','overdue') NOT NULL,
  trigger_source ENUM('manual','scheduled') NOT NULL,
  status ENUM('sent','failed') NOT NULL,
  recipient_emails VARCHAR(1000) NOT NULL,
  due_date DATE NOT NULL,
  balance_due DECIMAL(12,2) NOT NULL,
  error_message VARCHAR(255) NULL,
  sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  is_deleted TINYINT(1) NOT NULL DEFAULT 0,
  deleted_at DATETIME NULL,
  deleted_by INT UNSIGNED NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_by INT UNSIGNED NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_sub_reminders_invoice_sent (subscription_invoice_id, is_deleted, status, sent_at),
  KEY idx_sub_reminders_biz_sent (business_id, is_deleted, sent_at),
  CONSTRAINT fk_sub_reminders_invoice FOREIGN KEY (subscription_invoice_id) REFERENCES subscription_invoices(id) ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT fk_sub_reminders_business FOREIGN KEY (business_id) REFERENCES businesses(id) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
