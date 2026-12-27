# Tariki (طريقي)

Tariki is a small, server-backed intercity transport booking application for Algeria. It provides four browser interfaces:

- **Customer site** — search trips, choose seats, book, view tickets, manage a profile, and contact support.
- **Agency dashboard** — manage agency trip rules, cancel or restore trips, and inspect bookings.
- **Station interface** — check references, record cash collection, and confirm boarding.
- **Administration dashboard** — manage users, agencies, staff, trips, payments, routes, complaints, reports, and settings.

The user interface is in Arabic. PHP sessions and MySQL are authoritative for accounts, sessions, trips, and bookings. Browser storage is only a non-authoritative display hint; it is not used as a login credential or a booking database.

## 1. Project layout

The repository-root `index.html` is the main entry point. Other pages are ordinary HTML files directly inside their section folders; there is no folder for each feature page:

```text
.
├── .htaccess                       # Apache access and security rules
├── .dockerignore                   # Docker build exclusions
├── Dockerfile                      # PHP 8.3/Apache web image
├── render.yaml                     # Render web + private MySQL Blueprint
├── index.html                      # Main entry point; redirects to customer/home.html
├── 404.html                        # Conventional error page
├── api/                            # Thin public PHP HTTP entry points
│   ├── auth.php
│   ├── agency.php
│   ├── management.php
│   └── network.php
├── customer/
│   ├── index.html                  # Redirects to home.html
│   ├── home.html
│   ├── search.html
│   ├── login.html
│   ├── register.html
│   ├── ...                         # Other customer pages as .html files
│   └── assets/                     # Customer CSS, JavaScript, and images
├── agency/
│   ├── index.html                  # Redirects to dashboard.html
│   ├── dashboard.html
│   ├── trips.html
│   ├── bookings.html
│   ├── profile.html
│   └── assets/
├── station/
│   ├── index.html                  # Redirects to scan.html
│   ├── scan.html
│   ├── departures.html
│   └── assets/
├── admin/
│   ├── index.html                  # Redirects to dashboard.html
│   ├── dashboard.html
│   ├── users.html
│   ├── agencies.html
│   ├── ...                         # Other administration pages as .html files
│   └── assets/
├── shared/
│   ├── auth/access.js              # Unified browser authentication helper
│   ├── auth/access-config.js       # Public routes and display-hint keys
│   └── js/data.js                  # Shared cities, operators, and trip helpers
├── src/api/                        # Server-only PHP implementation
│   ├── bootstrap.php               # DB, sessions, tokens, rate limits, and account links
│   ├── booking.php                 # Server-side pricing, capacity, and bookings
│   ├── auth.php
│   ├── agency.php
│   ├── management.php
│   └── network.php
├── database/                       # Server-only schema and installation files
│   ├── full/transit_db_full.sql
│   └── modular/                    # Ordered installation files
├── scripts/
│   └── bootstrap-admin.php         # CLI-only first-administrator setup
├── docker/
│   ├── apache-entrypoint.sh        # Render PORT/Apache startup
│   └── mysql/
│       ├── Dockerfile              # Private MySQL image
│       └── config/user.cnf         # Private-network listener
├── docs/
│   ├── customer-app.md
│   └── authentication-contract.md
└── README.md
```

For example, the customer home page is `customer/home.html`, and its public URL is `/customer/home.html`. The section `index.html` files are only redirects to their main pages.

**What to deploy:** use `.htaccess` (for Apache), `index.html`, `404.html`, `api/`, `customer/`, `agency/`, `station/`, `admin/`, and `shared/` as the web root. Keep `src/`, `database/`, `scripts/`, and `docs/` outside the public web root. Do not serve the whole repository with a generic static server. The supplied `.htaccess` assumes Apache with `mod_rewrite` and domain-root hosting. For Render, use the root `render.yaml` Blueprint and its `Dockerfile`; see the Render notes below.

## 2. Requirements

- PHP **8.1 or newer**, with `pdo_mysql`, `mbstring`, `json`, and `session` enabled.
- MySQL **8.0+**, or a compatible MariaDB release.
- Apache with PHP, Nginx with PHP-FPM, or PHP's built-in server for local development. Use a clean web root rather than serving the whole repository.
- Node.js is optional and is only needed for the JavaScript syntax checks.

Check the PHP extensions with:

```bash
php -m | grep -E 'pdo_mysql|mbstring|json|session'
```

## 3. Install the database

**Back up any existing data first.** The modular base file deliberately drops and recreates `transit_db`; the full dump also replaces application tables. Use a disposable database for installation or testing, never a production database without a backup.

Choose **one** installation path. Do not combine the modular and full dumps.

### Option A — ordered modular installation

```bash
# Warning: 01-transit_db.sql drops and recreates transit_db.
mysql -u root -p < database/modular/01-transit_db.sql
mysql -u root -p transit_db < database/modular/02-agency_extension.sql
mysql -u root -p transit_db < database/modular/03-management_extension.sql
mysql -u root -p transit_db < database/modular/04-security_migration.sql
```

The order matters:

1. `01-transit_db.sql` creates the base transportation schema and database.
2. `02-agency_extension.sql` adds agencies, agency accounts, and trip rules.
3. `03-management_extension.sql` adds staff accounts and management records.
4. `04-security_migration.sql` adds activation/recovery tokens, rate limits, and default management records.

### Option B — complete dump

```bash
mysql -u root -p -e "CREATE DATABASE IF NOT EXISTS transit_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
mysql -u root -p transit_db < database/full/transit_db_full.sql
```

The complete dump already contains the security tables. Do not run `04-security_migration.sql` afterward unless you intentionally need to repair an older installation.

For an existing installation, review `database/README.md` before applying only the security migration. A schema import is not a substitute for a tested backup and migration plan.

## 4. Configure PHP

The APIs read environment variables; there are no database credentials in JavaScript or HTML.

| Variable | Development default / purpose |
| --- | --- |
| `TARIQI_DB_HOST` | `localhost` |
| `TARIQI_DB_PORT` | `3306` |
| `TARIQI_DB_NAME` | `transit_db` |
| `TARIQI_DB_USER` | `root` for local development only; use a least-privilege account elsewhere |
| `TARIQI_DB_PASS` | Database password |
| `TARIQI_PUBLIC_URL` | Public base URL used in activation and recovery links, for example `http://localhost:8000` |
| `TARIQI_APP_ROOT` | Optional absolute path to the server implementation when the web root is separate |

For example:

```bash
export TARIQI_DB_HOST=127.0.0.1
export TARIQI_DB_PORT=3306
export TARIQI_DB_NAME=transit_db
export TARIQI_DB_USER=tariki_app
export TARIQI_DB_PASS='replace-with-a-database-password'
export TARIQI_PUBLIC_URL='http://localhost:8000'
```

Do not put real passwords in this README, SQL files, browser code, or Git.

## 5. Run the application

For local development, copy only the public entries into a temporary directory and point the API wrappers back to this checkout:

```bash
WEB_ROOT="$(mktemp -d)"
cp -a index.html 404.html api customer agency station admin shared "$WEB_ROOT/"
TARIQI_APP_ROOT="$PWD" php -S 0.0.0.0:8000 -t "$WEB_ROOT"
```

Then open:

| Interface | URL |
| --- | --- |
| Main entry point | `http://localhost:8000/` |
| Customer home | `http://localhost:8000/customer/home.html` |
| Unified login and registration | `http://localhost:8000/customer/login.html` |
| Agency dashboard | `http://localhost:8000/agency/dashboard.html` |
| Station ticket scanner | `http://localhost:8000/station/scan.html` |
| Administration dashboard | `http://localhost:8000/admin/dashboard.html` |

The root URL `/` redirects to `customer/home.html`. The section index files redirect to their main pages. For a deployed server, configure Apache/Nginx with the same clean web root and route `.php` requests to PHP. For Apache, place `.htaccess` at that web root; for Nginx, apply equivalent access rules in the server configuration. Do not use `php -S … -t .` or a generic static server on the repository root: that would expose `src/`, `database/`, and other server-side files.

### Render deployment

The root `render.yaml` defines two services:

- `tariki`: a free Docker web service using PHP 8.3/Apache.
- `tariki-mysql`: a private Docker MySQL service using the paid `1c-2g` plan with a 10 GB persistent disk.

Both services use the Oregon region and track `main`. Review the paid plan and disk charges before approving the Blueprint. Render generates the MySQL passwords; do not commit them to Git.

The Blueprint does **not** import SQL or create an administrator automatically. Choose one database installation path from section 3 and import it through your database administration method; do not combine the modular and full dumps. After deployment, set `TARIQI_PUBLIC_URL` to the web service's actual public URL if it differs from `https://tariki.onrender.com`.

The web image copies `src/` to `/var/www/app` and sets `TARIQI_APP_ROOT`, while public files are served from `/var/www/html`. The MySQL image keeps the SQL files under `/opt/tariki/database` for manual import but does not execute them. Free web services can sleep after inactivity; choose a paid web plan deliberately for production.

## 6. Create the first administrator

After importing either schema option, run the CLI setup script with a strong temporary password:

```bash
export TARIQI_BOOTSTRAP_PASSWORD='replace-with-a-strong-password'
php scripts/bootstrap-admin.php admin@example.com
```

You can instead set `TARIQI_BOOTSTRAP_EMAIL` and omit the email argument. The script is CLI-only, writes no password to a file, and refuses email addresses already used by customer, agency, or non-administrator staff accounts. If the SQL placeholder administrator exists, it reuses that account instead of creating a duplicate.

Log in through the unified login page. Administrators can then create agency and station accounts and issue activation links through the administration API.

## 7. Email delivery

Automatic email delivery is not included in this version. Registration, login, bookings, and server-side activation/recovery token handling do not require email configuration. Welcome, activation, and recovery messages are not sent; contact the administrator for account recovery.

## 8. HTTP API map

The browser calls the thin files in `api/`; each loads its implementation from `src/api/`.

| Public endpoint | Main responsibilities |
| --- | --- |
| `api/auth.php` | Registration, unified login, sessions, profiles, passwords, activation/recovery, and customer booking creation |
| `api/network.php` | Public network/seat data, customer bookings, cancellation, complaints, and settings |
| `api/agency.php` | Agency-owned trip rules, cancellation/restoration, and agency booking views |
| `api/management.php` | Administration and station data, account states, staff, payments, complaints, logs, and boarding |

`src/api/bootstrap.php`, `src/api/booking.php`, and the other files in `src/api/` are internal implementation files, not public endpoints. Requests use JSON and the same-origin PHP session cookie. Agency ownership, booking row locks, capacity checks, and payment transitions are enforced on the server.

## 9. Important application behavior

- PHP's HttpOnly session cookie and MySQL records are authoritative. `localStorage` values such as `transport-user` and role-specific session keys are only display hints.
- Passenger manifests are not saved in browser booking storage. Customer bookings are replaced from server responses and kept in page memory.
- The checkout browser does not collect card numbers or CVV. PHP reconstructs the trip, reference, price, and payment state.
- Cash is collected at the station. Electronic payments remain unpaid until an administrator confirms a payment reference transactionally.
- Agency users can only mutate their own trips and matching bookings. Trip cancellation/restoration and booking updates use transactions and row locks.
- Activation and recovery links are single-use, expire, and store token hashes rather than raw tokens.
- This is an educational/demo application, not a production payment gateway. Review pricing, legal terms, privacy, and deployment security before commercial use.

## 10. Checks and troubleshooting

Run the lightweight checks from the repository root:

```bash
find customer agency station admin shared -name '*.js' -print0 | xargs -0 -n1 node --check
find api src scripts -type f -name '*.php' -print0 | xargs -0 -n1 php -l
git diff --check
```

For a full integration check, use a separate test MySQL database and exercise registration, login/session roles, booking creation, agency ownership, payment confirmation, station boarding, activation/recovery token flows, and concurrent booking requests. The repository does not include a ready-made production database or a destructive-test suite.

Common problems:

- **Could not connect to MySQL / `pdo_mysql` missing:** install the PHP extension and verify the environment variables.
- **SQL errors during import:** confirm you chose one path, used the numbered order, and backed up the target database.
- **API returns HTTP 500:** check the PHP error log, database grants, and imported tables.
- **Login redirects back to login:** verify the account status and that the requested interface matches the session role.
- **Account recovery:** automatic email delivery is disabled in this version; contact the administrator.
- **A page cannot find its assets:** use the `.html` file URLs shown above; the section `index.html` files are redirects.

See [the customer app guide](docs/customer-app.md), [the authentication contract](docs/authentication-contract.md), and [the database guide](database/README.md) for more detail.
