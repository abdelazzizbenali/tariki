-- Tariki database schema for Supabase / PostgreSQL.
-- Converted from the MySQL source; this is a fresh-install schema, not a
-- database-creation or destructive upgrade script. Choose exactly one
-- installation path: the modular files OR the standalone full dump.


CREATE TABLE IF NOT EXISTS account_activation_tokens (
  token_hash CHAR(64) NOT NULL,
  account_type VARCHAR(20) NOT NULL,
  account_id VARCHAR(80) NOT NULL,
  purpose VARCHAR(20) NOT NULL,
  expires_at TIMESTAMPTZ NOT NULL,
  used_at TIMESTAMPTZ NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (token_hash),
  CONSTRAINT ck_account_activation_tokens_account_type_enum CHECK (account_type IN ('customer', 'agency', 'staff')),
  CONSTRAINT ck_account_activation_tokens_purpose_enum CHECK (purpose IN ('activation', 'recovery'))
);

CREATE TABLE IF NOT EXISTS api_rate_limits (
  bucket CHAR(64) NOT NULL,
  attempts BIGINT NOT NULL DEFAULT 0,
  window_start TIMESTAMPTZ NOT NULL,
  PRIMARY KEY (bucket)
);

CREATE INDEX IF NOT EXISTS idx_account_activation_tokens_idx_account_token ON account_activation_tokens (account_type, account_id, purpose, used_at);

CREATE INDEX IF NOT EXISTS idx_account_activation_tokens_idx_token_expiry ON account_activation_tokens (purpose, expires_at);

CREATE INDEX IF NOT EXISTS idx_api_rate_limits_idx_rate_window ON api_rate_limits (window_start);

INSERT INTO management_records(record_key,payload) VALUES
 ('settings', '{"serviceFee":3,"cancelPolicy":"flexible","cancelWindowHours":24,"payments":{"cash":true,"cib":true,"edahabia":true}}'),
 ('complaints', '[]'),
 ('routes', '[]'),
 ('cities', '[]'),
 ('agency_meta', '{}'),
 ('log', '[]') ON CONFLICT DO NOTHING;
