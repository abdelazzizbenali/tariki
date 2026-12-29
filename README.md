# Tariki (طريقي)

Tariki is a server-backed intercity transport booking application for Algeria. It provides four browser interfaces:

- **Customer site** — search trips, choose seats, book, view tickets, manage a profile, and contact support.
- **Agency dashboard** — manage agency trip rules and inspect or update bookings.
- **Station interface** — check references, record cash collection, and confirm boarding.
- **Administration dashboard** — manage users, agencies, staff, trips, payments, routes, complaints, reports, and settings.

The interface is in Arabic. PHP sessions and PostgreSQL are authoritative for accounts, sessions, trips, and bookings. Browser storage contains display hints only; it is not a login credential or booking database.

## Project layout

```text
.
├── fly.toml                       # Fly.io application configuration
├── Dockerfile                     # PHP 8.3/Apache image used by Fly.io
├── .dockerignore                  # Docker build exclusions
├── .htaccess                      # Apache access and security rules
├── index.html                     # Main entry point
├── 404.html                       # Error page
├── api/                           # Public PHP HTTP wrappers
├── customer/                      # Customer pages and assets
├── agency/                        # Agency pages and assets
├── station/                       # Station pages and assets
├── admin/                         # Administration pages and assets
├── shared/                        # Shared browser helpers, fonts, and icons
├── src/api/                       # Server-only PHP implementation
├── database/
│   ├── full/                      # Standalone PostgreSQL installation dump
│   └── modular/                   # Ordered PostgreSQL installation files
├── scripts/bootstrap-admin.php    # CLI-only first-administrator setup
└── docker/apache-entrypoint.sh    # Container startup script
```

Do not serve the repository root with a generic static server. The public web root contains `index.html`, `404.html`, `api/`, `customer/`, `agency/`, `station/`, `admin/`, and `shared/`. Keep `src/`, `database/`, and `scripts/` outside that web root. The supplied Dockerfile performs this separation for Fly.io.

## Requirements

- PHP 8.3 or newer with `pdo_pgsql`, `mbstring`, `json`, and `session` enabled.
- PostgreSQL 15 or newer (Supabase PostgreSQL is supported).
- Apache with PHP for the supplied `.htaccess` configuration, or an equivalent PHP-FPM setup.
- Fly CLI for deploying with `fly.toml` and `Dockerfile`.

## Database setup

Back up the target database first. Choose **one** installation path; do not import both into the same database.

### Ordered modular installation

Run these files in order through the database provider or `psql`:

```bash
psql "$DATABASE_URL" -v ON_ERROR_STOP=1 -f database/modular/01-transit_db.sql
psql "$DATABASE_URL" -v ON_ERROR_STOP=1 -f database/modular/02-agency_extension.sql
psql "$DATABASE_URL" -v ON_ERROR_STOP=1 -f database/modular/03-management_extension.sql
psql "$DATABASE_URL" -v ON_ERROR_STOP=1 -f database/modular/04-security_migration.sql
```

### Standalone full installation

```bash
psql "$DATABASE_URL" -v ON_ERROR_STOP=1 -f database/full/transit_db_full.sql
```

Both directories are retained as alternative installation paths. They are not a migration sequence and must not be combined.

## Configuration

Provide database credentials through the deployment environment, never in Git, JavaScript, HTML, SQL, or chat:

| Variable | Purpose |
| --- | --- |
| `TARIQI_DB_HOST` | PostgreSQL host |
| `TARIQI_DB_PORT` | PostgreSQL port, normally `5432` |
| `TARIQI_DB_NAME` | Database name |
| `TARIQI_DB_USER` | Database user |
| `TARIQI_DB_PASS` | Database password |
| `TARIQI_DB_SSLMODE` | TLS mode, such as `require` or `verify-full` |
| `TARIQI_PUBLIC_URL` | Public base URL used for account and recovery links |

The Dockerfile sets `TARIQI_APP_ROOT` for the public API wrappers. Do not commit real credentials or connection strings.

## Fly.io deployment

The required deployment files are `fly.toml`, `Dockerfile`, `.dockerignore`, `.htaccess`, and `docker/apache-entrypoint.sh`.

1. Import one database installation path.
2. Add the database environment variables and `TARIQI_PUBLIC_URL` in the Fly.io dashboard.
3. From the repository root, with the Fly CLI authenticated, run:

```bash
fly deploy
```

The image keeps the PHP implementation in `/var/www/app` and serves public files from `/var/www/html`. Database import and administrator creation are separate steps; deployment does not import SQL automatically.

## First administrator

After importing the database, run the CLI setup script with a strong temporary password supplied through the environment:

```bash
export TARIQI_BOOTSTRAP_PASSWORD='replace-with-a-strong-password'
php scripts/bootstrap-admin.php admin@example.com
```

The script refuses duplicate or reserved account emails and does not write the password to a file. Log in through the unified login page afterward.

## Security and data behavior

- Customer, agency, administrator, and station sessions have distinct server-side roles.
- Booking reads and mutations enforce ownership and use database transactions and row locks.
- Passenger manifests are not stored in browser booking storage.
- Owner-only card payment saves payment state, reference, timestamp, and at most the last four digits. The full card number and security code are not persisted.
- Activation and recovery tokens are single-use, expire, and are stored as hashes.

## Checks

With Node.js and PHP CLI available:

```bash
find customer agency station admin shared -name '*.js' -print0 | xargs -0 -n1 node --check
find api src scripts -type f -name '*.php' -print0 | xargs -0 -n1 php -l
git diff --check
```

For integration testing, use a separate PostgreSQL database and exercise registration, login roles, booking creation, ownership, payment, station boarding, and account recovery flows.
