# Tariki (طريقي)

**Intercity transport booking for Algeria — simple and Arabic-first.**

Tariki is a server-backed web application for searching trips, choosing seats, making bookings, and managing tickets. It includes dedicated customer, agency, station, and administration interfaces.

**Live demo:** [https://tariki.run.place](https://tariki.run.place)

*The public homepage is online and loads correctly.*

## Features

- Search trips and compare train, bus, and shared taxi options.
- Choose seats and create bookings.
- View tickets and manage bookings.
- Use separate customer, agency, station, and administration dashboards.

## Technologies Used

| Layer | Technology |
| --- | --- |
| Frontend | HTML, CSS, JavaScript |
| Backend | PHP 8.3+ |
| Database | PostgreSQL 15+ (Supabase-compatible) |
| Server | Apache with PHP |
| Containers and deployment | Docker and Fly.io |

## Setup and Execution

### Requirements

- PHP 8.3+ with `pdo_pgsql`, `mbstring`, `json`, and `session` enabled.
- PostgreSQL 15+.
- Docker, or Apache with PHP.

### 1. Create the database

Back up the target database first. Set `DATABASE_URL` to your PostgreSQL connection string, then choose **one** installation option — do not import both.

**Full installation:**

```bash
psql "$DATABASE_URL" -v ON_ERROR_STOP=1 -f database/full/transit_db_full.sql
```

**Or modular installation, in this order:**

```bash
psql "$DATABASE_URL" -v ON_ERROR_STOP=1 -f database/modular/01-transit_db.sql
psql "$DATABASE_URL" -v ON_ERROR_STOP=1 -f database/modular/02-agency_extension.sql
psql "$DATABASE_URL" -v ON_ERROR_STOP=1 -f database/modular/03-management_extension.sql
psql "$DATABASE_URL" -v ON_ERROR_STOP=1 -f database/modular/04-security_migration.sql
```

### 2. Configure the application

Set these environment variables. Never commit real credentials.

| Variable | Purpose |
| --- | --- |
| `TARIQI_DB_HOST` | PostgreSQL host |
| `TARIQI_DB_PORT` | PostgreSQL port, normally `5432` |
| `TARIQI_DB_NAME` | Database name |
| `TARIQI_DB_USER` | Database user |
| `TARIQI_DB_PASS` | Database password |
| `TARIQI_DB_SSLMODE` | TLS mode, such as `prefer` or `require` |
| `TARIQI_PUBLIC_URL` | Public base URL, such as `http://localhost:8080` locally |

### 3. Run locally with Docker

Export the variables above in your shell, then build and start the application:

```bash
docker build -t tariki .
docker run --rm -p 8080:8080 \
  -e TARIQI_DB_HOST \
  -e TARIQI_DB_PORT \
  -e TARIQI_DB_NAME \
  -e TARIQI_DB_USER \
  -e TARIQI_DB_PASS \
  -e TARIQI_DB_SSLMODE \
  -e TARIQI_PUBLIC_URL \
  tariki
```

Open [http://localhost:8080](http://localhost:8080). Use Apache/PHP or the supplied Docker setup rather than a generic static server, because the booking API requires PHP.

### 4. Create the first administrator (optional)

From a PHP CLI environment with the database variables configured:

```bash
TARIQI_BOOTSTRAP_PASSWORD='choose-a-strong-password' php scripts/bootstrap-admin.php admin@example.com
```

Replace the email and password with your own values.

## Deploy with Fly.io

Import one database installation, add the configuration variables as Fly.io secrets, and run:

```bash
fly deploy
```

PHP sessions and PostgreSQL hold the authoritative account and booking data; browser storage is not the booking database.
