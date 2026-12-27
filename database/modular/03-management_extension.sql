-- Run after 01-transit_db.sql and 02-agency_extension.sql.
-- Staff start without passwords. Create the first administrator with the CLI
-- setup script documented in README.md; no credential is embedded in SQL.
USE transit_db;
CREATE TABLE IF NOT EXISTS staff_accounts (
  staff_id VARCHAR(40) PRIMARY KEY,
  email VARCHAR(190) NOT NULL UNIQUE,
  name VARCHAR(160) NOT NULL,
  role ENUM('admin','station') NOT NULL,
  city VARCHAR(40) NULL,
  password_hash VARCHAR(255) NULL,
  recovery_hash CHAR(64) NULL,
  recovery_salt CHAR(32) NULL,
  active BOOLEAN NOT NULL DEFAULT TRUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS management_records (
  record_key VARCHAR(50) PRIMARY KEY,
  payload JSON NOT NULL,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO staff_accounts(staff_id,email,name,role,city) VALUES
 ('admin','admin@example.invalid','مدير المنصة','admin',NULL),
 ('station-alger','station-alger@example.invalid','محطة الجزائر العاصمة','station','alger'),
 ('station-oran','station-oran@example.invalid','محطة وهران','station','oran');
