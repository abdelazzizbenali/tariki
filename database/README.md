# Database installation

Tariki uses MySQL 8.0+ or a compatible MariaDB server and the `utf8mb4` character set. Back up the target database before importing anything.

## Choose one installation path

### Modular installation (recommended for a new test installation)

Run these commands in this exact order from the repository root:

```bash
# Warning: this file drops and recreates the transit_db database.
mysql -u root -p < database/modular/01-transit_db.sql
mysql -u root -p transit_db < database/modular/02-agency_extension.sql
mysql -u root -p transit_db < database/modular/03-management_extension.sql
mysql -u root -p transit_db < database/modular/04-security_migration.sql
```

| File | Purpose |
| --- | --- |
| `01-transit_db.sql` | Creates/recreates `transit_db` and the base transportation tables |
| `02-agency_extension.sql` | Adds agencies, agency accounts, and agency trip rules |
| `03-management_extension.sql` | Adds staff accounts and management JSON records |
| `04-security_migration.sql` | Adds token/rate-limit tables and default management records |

### Complete dump

```bash
mysql -u root -p -e "CREATE DATABASE IF NOT EXISTS transit_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
mysql -u root -p transit_db < database/full/transit_db_full.sql
```

The full dump is a separate complete installation path and already includes the security tables. Do not import the modular files into the same database afterward.

## Existing installations

For an older database, inspect the differences first. If the required application tables already exist and you only need the token/rate-limit security tables, the security file can be applied separately:

```bash
mysql -u root -p transit_db < database/modular/04-security_migration.sql
```

Do not run the base dump as an upgrade. Test the complete migration on a copy of the database and verify that `management_records` and existing bookings are preserved.

## Runtime connection

The PHP APIs use `TARIQI_DB_HOST`, `TARIQI_DB_PORT`, `TARIQI_DB_NAME`, `TARIQI_DB_USER`, and `TARIQI_DB_PASS`. The first administrator is created separately with `scripts/bootstrap-admin.php`; see the root README.
