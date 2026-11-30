-- 002_up.sql — rate limiting buckets for login / registration / inquiry endpoints.
-- Ephemeral operational data (no PII: bucket_key is a SHA-256 of the limiter key), so no soft-delete columns.
SET time_zone = '+08:00';

CREATE TABLE rate_limits (
  bucket_key CHAR(64) NOT NULL,
  window_start DATETIME NOT NULL,
  hits INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (bucket_key),
  KEY idx_rate_limits_window (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
