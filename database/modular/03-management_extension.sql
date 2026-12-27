-- Tariki database schema for Supabase / PostgreSQL.
-- Converted from the MySQL source; this is a fresh-install schema, not a
-- database-creation or destructive upgrade script. Choose exactly one
-- installation path: the modular files OR the standalone full dump.


CREATE TABLE IF NOT EXISTS staff_accounts (
  staff_id VARCHAR(40) PRIMARY KEY,
  email VARCHAR(190) NOT NULL UNIQUE,
  name VARCHAR(160) NOT NULL,
  role VARCHAR(20) NOT NULL,
  city VARCHAR(40) NULL,
  password_hash VARCHAR(255) NULL,
  recovery_hash CHAR(64) NULL,
  recovery_salt CHAR(32) NULL,
  active BOOLEAN NOT NULL DEFAULT TRUE,
  CONSTRAINT ck_staff_accounts_role_enum CHECK (role IN ('admin', 'station'))
);

CREATE TABLE IF NOT EXISTS management_records (
  record_key VARCHAR(50) PRIMARY KEY,
  payload JSONB NOT NULL,
  updated_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP
);

CREATE OR REPLACE FUNCTION set_management_records_updated_at() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  NEW.updated_at = CURRENT_TIMESTAMP;
  RETURN NEW;
END;
$$;
DROP TRIGGER IF EXISTS trg_management_records_updated_at ON management_records;
CREATE TRIGGER trg_management_records_updated_at
BEFORE UPDATE ON management_records
FOR EACH ROW EXECUTE FUNCTION set_management_records_updated_at();

INSERT INTO staff_accounts(staff_id,email,name,role,city) VALUES
 ('admin','admin@example.invalid','مدير المنصة','admin',NULL),
 ('station-alger','station-alger@example.invalid','محطة الجزائر العاصمة','station','alger'),
 ('station-oran','station-oran@example.invalid','محطة وهران','station','oran') ON CONFLICT DO NOTHING;
