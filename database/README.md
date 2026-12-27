# Database installation — Supabase / PostgreSQL

Tariki's SQL files target **Supabase PostgreSQL** (PostgreSQL 15 or newer) and use the `public` schema. They contain UTF-8 text, `JSONB`, PostgreSQL identity columns, enum-equivalent `CHECK` constraints, views, indexes, and PL/pgSQL triggers. `stop_times` uses `INTERVAL` so after-midnight values above 24:00 remain valid. The files do not contain `CREATE DATABASE`, `USE`, MySQL dump directives, or database credentials.

Back up the target database before importing. These are fresh-install schemas, not an automatic upgrade for an existing MySQL database.

## Choose one installation path

Do **not** import both paths into the same database. They are alternatives and are not equivalent: the modular path includes the complete booking/core schema, while the standalone full dump contains a different 35-table subset plus the agency, management, and security tables.

### Modular installation (recommended)

Run these files in this exact order in the Supabase SQL editor or through a PostgreSQL migration runner:

1. `modular/01-transit_db.sql` — base transportation schema, views, triggers, and reference data.
2. `modular/02-agency_extension.sql` — agencies, agency accounts, trip rules/blocks, and bookings.
3. `modular/03-management_extension.sql` — staff accounts and management JSON records.
4. `modular/04-security_migration.sql` — activation/recovery tokens, rate limits, and safe management defaults.

For a local PostgreSQL client, the equivalent commands are:

```bash
psql "$DATABASE_URL" -v ON_ERROR_STOP=1 -f database/modular/01-transit_db.sql
psql "$DATABASE_URL" -v ON_ERROR_STOP=1 -f database/modular/02-agency_extension.sql
psql "$DATABASE_URL" -v ON_ERROR_STOP=1 -f database/modular/03-management_extension.sql
psql "$DATABASE_URL" -v ON_ERROR_STOP=1 -f database/modular/04-security_migration.sql
```

`DATABASE_URL` is supplied by the local environment; do not write its password to Git or chat. In Supabase, use the project's SQL editor/migration facility instead of exposing a connection string.

### Standalone full dump

```bash
psql "$DATABASE_URL" -v ON_ERROR_STOP=1 -f database/full/transit_db_full.sql
```

The full file is a separate complete installation path for its original 35-table schema. It already includes the agency, management, and security tables. Do not run the modular files afterward unless you intentionally want a different schema migration.

## Existing installations

Inspect and back up an existing database first. Do not run the base file as an upgrade: it uses `CREATE TABLE IF NOT EXISTS` and does not alter or drop existing tables. If an older PostgreSQL installation only lacks the token/rate-limit tables, review `modular/04-security_migration.sql` separately and verify that `management_records` and bookings are preserved.

## PHP runtime connection

The PHP API and `scripts/bootstrap-admin.php` use `pdo_pgsql` and the shared helper in `src/api/database.php`. Configure these environment variables on the server:

| Variable | Default / purpose |
| --- | --- |
| `TARIQI_DB_HOST` | `localhost`; use the Supabase database host |
| `TARIQI_DB_PORT` | `5432` |
| `TARIQI_DB_NAME` | `postgres` |
| `TARIQI_DB_USER` | `postgres`; use a least-privilege role where appropriate |
| `TARIQI_DB_PASS` | Database password, supplied only through the environment |
| `TARIQI_DB_SSLMODE` | `prefer`; use `require` or `verify-full` when required by the provider |

The helper translates the application's `?` placeholders to PostgreSQL numbered parameters without interpolating values. No database password belongs in SQL, JavaScript, HTML, or Git.

Automatic email delivery remains disabled; no mail credentials are required by the database installation.
