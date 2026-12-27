-- Idempotent security schema for the PHP APIs.
-- Canonical modular import: run after 01-transit_db.sql, 02-agency_extension.sql
-- and 03-management_extension.sql. The full dump already contains these tables;
-- do not import both installation paths into the same database.
USE transit_db;
CREATE TABLE IF NOT EXISTS account_activation_tokens (
  token_hash CHAR(64) NOT NULL,
  account_type ENUM('customer','agency','staff') NOT NULL,
  account_id VARCHAR(80) NOT NULL,
  purpose ENUM('activation','recovery') NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (token_hash),
  KEY idx_account_token (account_type, account_id, purpose, used_at),
  KEY idx_token_expiry (purpose, expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS api_rate_limits (
  bucket CHAR(64) NOT NULL,
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  window_start DATETIME NOT NULL,
  PRIMARY KEY (bucket),
  KEY idx_rate_window (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Safe defaults. serviceFee is a percentage. If an older installation has no
-- settings record, the APIs retain their legacy 50 DZD-per-ticket fallback.
INSERT IGNORE INTO management_records(record_key,payload) VALUES
 ('settings', '{"serviceFee":3,"cancelPolicy":"flexible","cancelWindowHours":24,"payments":{"cash":true,"cib":true,"edahabia":true}}'),
 ('complaints', '[]'),
 ('routes', '[]'),
 ('cities', '[]'),
 ('agency_meta', '{}'),
 ('log', '[]');
