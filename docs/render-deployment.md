# Render deployment

The root `render.yaml` is a Docker Blueprint for the application and its database. It tracks `main`, not the feature branch.

The repository-root `index.html` is the main entry point. Other pages are HTML files directly inside `customer/`, `agency/`, `station/`, and `admin/`. The Dockerfile copies only `index.html`, `404.html`, `api/`, those four section folders, and `shared/` into `/var/www/html`; `src/`, `config/`, `database/`, and `scripts/` remain outside the public web root.

## Services and plans

| Service | Configuration |
| --- | --- |
| `tariki` | Public PHP 8.3/Apache web service, free plan, branch `main`, clean `/var/www/html` document root built from the root browser files |
| `tariki-mysql` | Private MySQL 8 Docker service, paid `1c-2g` plan, branch `main`, 10 GB persistent disk mounted at `/var/lib/mysql` |

Both services use the `oregon` region so they can communicate over Render's private network. Render requires a paid private-service plan for a persistent disk; the MySQL compute and disk can incur charges. Review the plan and billing settings before approving the Blueprint. Free web services can send private-network requests to the paid database, but they spin down after inactivity and do not provide Render Shell or one-off jobs.

The Blueprint does **not** import SQL or create an administrator automatically.

## Deploy from the Blueprint

1. Connect `abdelazzizbenali/tariki` to your Render account. Do not paste database passwords, Render API keys, SMTP passwords, or other secrets into chat or source files.
2. In the Render dashboard, choose **New > Blueprint** and select this repository and the `main` branch.
3. Confirm that Render uses the root `render.yaml`, review the two services and the paid MySQL plan, and approve the deployment.
4. Wait for both services to become available. The web service's database variables reference `tariki-mysql`; its public URL is initially `https://tariki.onrender.com`. If you use a custom domain or change the service name, update `TARIQI_PUBLIC_URL` in the web service's **Environment** page and redeploy. If the web service starts before MySQL is ready, run a Blueprint sync/redeploy after MySQL is live so the service references are resolved.

For subsequent application deploys, push to `main`. The MySQL service has automatic deploys disabled so an application commit does not restart the database; Blueprint changes can still be reviewed and synced deliberately.

## Environment variables

The Blueprint supplies the database connection without committing credentials:

| Web variable | Source |
| --- | --- |
| `TARIQI_DB_HOST` | `fromService` reference to the private MySQL hostname |
| `TARIQI_DB_PORT` | `3306`, the MySQL listener configured in `docker/mysql/config/user.cnf` |
| `TARIQI_DB_NAME` | The MySQL service's `MYSQL_DATABASE` value (`transit_db`) |
| `TARIQI_DB_USER` | The MySQL service's `MYSQL_USER` value (`tariki`) |
| `TARIQI_DB_PASS` | The MySQL service's generated `MYSQL_PASSWORD` secret |
| `TARIQI_PUBLIC_URL` | `https://tariki.onrender.com`; change it if your public URL differs |

Render generates `MYSQL_PASSWORD` and `MYSQL_ROOT_PASSWORD` with `generateValue: true`. They remain in Render's environment/secret settings and are not written to Git. The application uses the non-root `tariki` account; the root password is for database administration only.

Optional Gmail delivery uses these variables on the **tariki** web service:

| Variable | Purpose |
| --- | --- |
| `TARIQI_SMTP_USER` | Gmail address |
| `TARIQI_SMTP_APP_PASSWORD` | Google App Password, entered as a secret |
| `TARIQI_MAIL_FROM_NAME` | Optional sender display name |

These optional variables are intentionally not prompted for during Blueprint creation. Add them manually under **Environment** only if you want email. The application supports them without a `config/mail.php` file. If they are absent, the existing no-mail fallback remains in place.

## Initialize the database

The new MySQL service starts with an empty application database. Back up any existing data before importing. The MySQL image contains the repository's non-secret SQL files under `/opt/tariki/database` so a one-time import can be run from the paid MySQL service's **Shell**.

Choose **one** installation path. Do not combine the modular and full dumps.

### Ordered modular installation

For a new, empty test database, run these commands in the **tariki-mysql** Shell. The first file deliberately drops and recreates `transit_db`:

```bash
mysql -u root -p < /opt/tariki/database/modular/01-transit_db.sql
mysql -u root -p transit_db < /opt/tariki/database/modular/02-agency_extension.sql
mysql -u root -p transit_db < /opt/tariki/database/modular/03-management_extension.sql
mysql -u root -p transit_db < /opt/tariki/database/modular/04-security_migration.sql
```

Enter the generated root password at the interactive `mysql` prompt; do not put it in chat, Git, or a saved script. The modular order is base schema, agency extension, management extension, then security migration.

### Complete dump alternative

For an intentionally empty database where the dump is compatible with your MySQL version, use only:

```bash
mysql -u root -p transit_db < /opt/tariki/database/full/transit_db_full.sql
```

The complete dump already includes the security tables. Do not run the modular files afterward. The full dump was originally produced with MariaDB, so review compatibility before using it on MySQL; the modular path is the default for a new MySQL 8 installation.

After importing, verify connectivity with the application account from the MySQL Shell:

```bash
mysql -h 127.0.0.1 -P 3306 -u tariki -p transit_db -e 'SELECT 1'
```

Enter the application password interactively when prompted. Do not use the public Internet hostname for the private database.

## Create the first administrator

The CLI-only setup remains `scripts/bootstrap-admin.php`; it is not exposed through Apache. Because the selected web service is free, Render does not provide Shell or one-off jobs for it. To run the setup inside Render, use a paid web plan/one-off job or another environment with access to the private database. The command is:

```bash
php scripts/bootstrap-admin.php admin@example.com
```

Supply a strong password through your password manager and the provider's secret mechanism, not through chat or Git. The script reuses the SQL placeholder administrator when present and refuses to take over an existing customer, agency, or non-administrator staff email.

## Email and final checks

Email is optional. To enable it, add the three optional variables above to the web service and redeploy. Never commit `config/mail.php` or its credentials.

After deployment and database initialization, check:

- `/`
- `/customer/home.html`
- `/customer/login.html`
- `/admin/dashboard.html`
- `/station/scan.html`
- `/api/network.php` (the response depends on the initialized database)

The free web plan is suitable for evaluation but may sleep or restart. Choose a paid web plan deliberately for a production service. Render logs and the PHP error log are the first places to inspect if the service returns 500 or 502.

## Manual service creation alternative

If you do not use a Blueprint, create the web service with `./Dockerfile` and the private MySQL service with `./docker/mysql/Dockerfile`, both from this repository and in the same region. Attach the MySQL disk at `/var/lib/mysql`, set the same `MYSQL_*` variables, and copy the private host, port, database, user, and password into the web service's environment through the Render dashboard. Blueprint `fromService` references are only needed when using the Blueprint.
