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
│   ├── bootstrap.php               # DB, sessions, tokens, rate limits, mail links
│   ├── booking.php                 # Server-side pricing, capacity, and bookings
│   ├── auth.php
│   ├── agency.php
│   ├── management.php
│   ├── network.php
│   └── mailer.php                  # Optional PHPMailer/Gmail helper
├── config/
│   └── mail.php.example            # Copy to mail.php; never commit credentials
├── database/                       # Server-only schema and installation files
├── scripts/
│   └── bootstrap-admin.php         # CLI-only first-administrator setup
├── docs/
│   ├── customer-app.md
│   ├── authentication-contract.md
│   └── render-deployment.md
├── docker/
│   ├── apache-entrypoint.sh        # Dynamic Render port startup
│   └── mysql/                      # Private MySQL image and listener config
├── Dockerfile                      # Builds a clean Apache web root
├── render.yaml                     # Render web + private MySQL Blueprint
├── composer.json                   # PHP and PHPMailer requirements
└── README.md
```

For example, the customer home page is `customer/home.html`, and its public URL is `/customer/home.html`. The section `index.html` files are only redirects to their main pages.

**What to deploy:** use `index.html`, `404.html`, `api/`, `customer/`, `agency/`, `station/`, `admin/`, and `shared/` as the web root. The supplied `Dockerfile` copies exactly those entries into `/var/www/html`. Keep `src/`, `config/`, `database/`, `scripts/`, `docs/`, and `docker/` outside the public web root. Do not serve the whole repository with a generic static server.

## 2. Requirements

- PHP **8.1 or newer**, with `pdo_mysql`, `mbstring`, `json`, and `session` enabled.
- MySQL **8.0+**, or a compatible MariaDB release.
- Composer 2 for installing PHPMailer. The application can run without mail delivery, but `composer install` is recommended.
- Apache with PHP, Nginx with PHP-FPM, or the supplied Docker/Apache image. Use a clean web root rather than serving the whole repository.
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
| `TARIQI_PUBLIC_URL` | Public base URL used in activation and recovery emails, for example `http://localhost:8000` |
| `TARIQI_MAIL_CONFIG` | Optional absolute path to a mail configuration file |
| `TARIQI_SMTP_USER` | Optional Gmail address; alternative to `smtp_user` in the mail config file |
| `TARIQI_SMTP_APP_PASSWORD` | Optional Google App Password; alternative to `smtp_app_password` |
| `TARIQI_MAIL_FROM_NAME` | Optional sender display name |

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

Use the supplied Docker/Apache image so the deployed web root contains only browser files and public API wrappers:

```bash
docker build -t tariki .
docker run --rm -p 8080:8080 -e PORT=8080 tariki
```

Then open:

| Interface | URL |
| --- | --- |
| Main entry point | `http://localhost:8080/` |
| Customer home | `http://localhost:8080/customer/home.html` |
| Unified login and registration | `http://localhost:8080/customer/login.html` |
| Agency dashboard | `http://localhost:8080/agency/dashboard.html` |
| Station ticket scanner | `http://localhost:8080/station/scan.html` |
| Administration dashboard | `http://localhost:8080/admin/dashboard.html` |

The root URL `/` redirects to `customer/home.html`. The section index files redirect to their main pages. Enable `index.html` as the directory index and route `.php` requests to PHP.

For a non-Docker server, configure Apache/Nginx to serve only the browser entries listed above and route API requests to PHP. Do not use `php -S … -t .` or a generic static server on the repository root: that would expose `src/`, `database/`, `config/`, and other server-side files.

### Render hosting

The repository includes `Dockerfile` and `render.yaml` for a Docker-based Render web service and a private MySQL service, both tracking `main`. The web service uses the free plan; the MySQL service uses a paid plan with a persistent disk because Render requires paid private services for disks. See the [Render deployment guide](docs/render-deployment.md) for plan costs, repository connection, database initialization, environment variables, and final checks. Database credentials and mail secrets must be supplied through Render's dashboard, never committed to Git.

## 6. Create the first administrator

After importing either schema option, run the CLI setup script with a strong temporary password:

```bash
export TARIQI_BOOTSTRAP_PASSWORD='replace-with-a-strong-password'
php scripts/bootstrap-admin.php admin@example.com
```

You can instead set `TARIQI_BOOTSTRAP_EMAIL` and omit the email argument. The script is CLI-only, writes no password to a file, and refuses email addresses already used by customer, agency, or non-administrator staff accounts. If the SQL placeholder administrator exists, it reuses that account instead of creating a duplicate.

Log in through the unified login page. Administrators can then create agency and station accounts and send activation links from the administration interface.

## 7. Optional email delivery

Registration, login, and booking do not require SMTP. Activation, recovery, and welcome messages require both Composer dependencies and a mail configuration.

```bash
composer install
cp config/mail.php.example config/mail.php
```

Edit `config/mail.php` with a Gmail address and a **Google App Password** (not the normal Gmail account password):

```php
<?php
return [
    'smtp_user' => 'your-address@gmail.com',
    'smtp_app_password' => 'your-16-character-google-app-password',
    'from_name' => 'طريقي',
];
```

`config/mail.php` is ignored by Git and is outside the deployed web root. You can set `TARIQI_MAIL_CONFIG` to use a different absolute path. On Render, instead set `TARIQI_SMTP_USER` and `TARIQI_SMTP_APP_PASSWORD` as secret environment variables in the web service's **Environment** page; `TARIQI_MAIL_FROM_NAME` is optional. No mail config file is needed in that case. Without a valid configuration, the APIs return a false mail result and log the failure; account operations can still complete, but the user will not receive the message. Check the PHP error log and Gmail app-password requirements when troubleshooting SMTP.

## 8. HTTP API map

The browser calls the thin files in `api/`; each loads its implementation from `src/api/`.

| Public endpoint | Main responsibilities |
| --- | --- |
| `api/auth.php` | Registration, unified login, sessions, profiles, passwords, activation/recovery, and customer booking creation |
| `api/network.php` | Public network/seat data, customer bookings, cancellation, complaints, and settings |
| `api/agency.php` | Agency-owned trip rules, cancellation/restoration, and agency booking views |
| `api/management.php` | Administration and station data, account states, staff, payments, complaints, logs, and boarding |

`src/api/bootstrap.php`, `src/api/booking.php`, and `src/api/mailer.php` are internal implementation files, not public endpoints. Requests use JSON and the same-origin PHP session cookie. Agency ownership, booking row locks, capacity checks, and payment transitions are enforced on the server.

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
find api src scripts config -type f \( -name '*.php' -o -name '*.php.example' \) -print0 | xargs -0 -n1 php -l
git diff --check
```

For a full integration check, use a separate test MySQL database and exercise registration, login/session roles, booking creation, agency ownership, payment confirmation, station boarding, activation/recovery, SMTP, and concurrent booking requests. The repository does not include a ready-made production database or a destructive-test suite.

Common problems:

- **Could not connect to MySQL / `pdo_mysql` missing:** install the PHP extension and verify the environment variables.
- **SQL errors during import:** confirm you chose one path, used the numbered order, and backed up the target database.
- **API returns HTTP 500:** check the PHP error log, database grants, and imported tables.
- **Login redirects back to login:** verify the account status and that the requested interface matches the session role.
- **Email links are wrong:** set `TARIQI_PUBLIC_URL` to the externally reachable public base URL.
- **No activation/recovery email:** run `composer install`, configure `TARIQI_SMTP_USER` and `TARIQI_SMTP_APP_PASSWORD` (or create the ignored `config/mail.php`), and inspect the PHP mail log.
- **A page cannot find its assets:** use the `.html` file URLs shown above; the section `index.html` files are redirects.

See [the customer app guide](docs/customer-app.md), [the authentication contract](docs/authentication-contract.md), and [the database guide](database/README.md) for more detail.
