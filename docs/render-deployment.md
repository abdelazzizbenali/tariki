# Render deployment

The repository includes a Docker-based Render configuration because Render uses Docker for PHP applications. The web service builds `Dockerfile`, serves `public/` through Apache, and listens on the `PORT` supplied by Render.

## Before deploying

1. Merge PR #1 into `main` after reviewing and confirming it. `render.yaml` intentionally tracks `main`, not the feature branch.
2. Create or select a MySQL 8.0+ database. Back it up before importing anything. The Blueprint does **not** create a database or run destructive SQL automatically.
3. Connect `abdelazzizbenali/tariki` to your Render account. Do not paste database passwords, Render API keys, or other secrets into chat or source files.

## Deploy from the Blueprint

1. In the Render dashboard, choose **New > Blueprint** and connect the GitHub repository.
2. Select `main` and confirm that Render uses the root `render.yaml`.
3. During the initial Blueprint setup, provide the prompted values:

| Variable | Value |
| --- | --- |
| `TARIQI_DB_HOST` | MySQL hostname |
| `TARIQI_DB_PORT` | `3306` (already supplied by the Blueprint) |
| `TARIQI_DB_NAME` | `transit_db` (already supplied by the Blueprint) |
| `TARIQI_DB_USER` | A least-privilege MySQL user |
| `TARIQI_DB_PASS` | That user's password, entered as a secret |
| `TARIQI_PUBLIC_URL` | The public Render service URL, normally `https://<service-name>.onrender.com` |

If you create the service manually instead of using the Blueprint, choose **Docker**, use `./Dockerfile` as the Dockerfile path, select `main`, and add the same environment variables under **Environment**.

## Initialize the database

Use one installation path from the root README. For a new test database, the modular order is:

```bash
mysql -u root -p < database/modular/01-transit_db.sql
mysql -u root -p transit_db < database/modular/02-agency_extension.sql
mysql -u root -p transit_db < database/modular/03-management_extension.sql
mysql -u root -p transit_db < database/modular/04-security_migration.sql
```

**Warning:** `01-transit_db.sql` drops and recreates `transit_db`. Use the complete dump instead only when you intentionally want that installation path. Do not run both paths against the same database.

After the database is initialized, create the first administrator using `scripts/bootstrap-admin.php` with the same database environment variables. Do not expose that CLI script through the web server.

## Email and final checks

Email is optional. To enable it, provide `config/mail.php` through Render's secret-file mechanism or set `TARIQI_MAIL_CONFIG` to a secure file path supported by your deployment. Never commit `config/mail.php`.

After deployment, check:

- `/customer/pages/home/`
- `/customer/pages/login/`
- `/admin/pages/dashboard/`
- `/station/pages/scan/`
- `/api/network.php` (the response depends on the initialized database)

The free plan is suitable for evaluation but may sleep or restart. Choose a paid plan deliberately for a production service. Render logs and the PHP error log are the first places to inspect if the service returns 500 or 502.
