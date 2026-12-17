# Tier B metrics analyst access (`carpoolear_metrics`)

Analytics users read a separate MySQL database **`carpoolear_metrics`** that contains **views only** (same table names as production). The Laravel app does not use this schema at runtime.

Source data lives in the main application database (Laravel `DB_DATABASE`, typically `carpoolear`). Sensitive columns are omitted from views; see `STS\Database\CarpoolearMetricsViews` and `database/sql/carpoolear_metrics_views.up.sql`.

## Schema contents (high level)

- Trip, route, geo, ratings, badges, campaign, and donation analytics tables.
- **Sellado / checkout data** is in **`payment_attempts`**, not `payments` (legacy name; table was renamed in 2025).
- **Not exposed:** `users`, `messages`, `conversations*`, trip-alert `subscriptions`, `cars`, phone/identity/verification, support, admin, devices, friends, `social_accounts`, `pulse_*`, `jobs`, `cache`, etc.

## Provision views (operators)

**Laravel migration** (uses live `config('database.connections.mysql.database')` as the source DB):

```bash
php artisan migrate --path=database/migrations/2026_12_17_180000_create_carpoolear_metrics_views.php
```

**Standalone SQL** (same end state; source DB defaults to `carpoolear`, override with `@CARPOOLEAR_SOURCE_DB`):

```bash
mysql -u ADMIN_USER -p carpoolear < database/sql/carpoolear_metrics_views.up.sql
```

Teardown:

```bash
mysql -u ADMIN_USER -p < database/sql/carpoolear_metrics_views.down.sql
```

Create a dedicated MySQL user with **only** `carpoolear_metrics` privileges (never grant `carpoolear` to analysts). Store the analyst password in your team secret manager; **do not commit passwords or SSH private keys** to this repository.

## SSH tunnel (example)

From the analyst machine, forward a local port to MySQL on the server (adjust host, port, and key path; use your org’s bastion if applicable):

```bash
ssh -N -L 3307:127.0.0.1:3306 -p 2200 ANALYST_SSH_USER@PRODUCTION_HOST
```

Then connect to the metrics schema through the tunnel:

```bash
mysql -h 127.0.0.1 -P 3307 -u CARPOOLEAR_METRICS_USER -p carpoolear_metrics
```

Example query:

```sql
SELECT payment_status, COUNT(*) FROM payment_attempts GROUP BY payment_status;
```

## Revoke access

1. On MySQL: `DROP USER IF EXISTS 'CARPOOLEAR_METRICS_USER'@'%';` (and any host-specific variants).
2. `FLUSH PRIVILEGES;`
3. Rotate or remove the analyst SSH account / key on the server if tunnel access is no longer needed.
4. Optional: run `database/sql/carpoolear_metrics_views.down.sql` if the Tier B schema should be removed entirely.

## Refresh after deploys

Re-run the migration or `carpoolear_metrics_views.up.sql` after production schema changes so new passthrough columns appear automatically (`INFORMATION_SCHEMA`-driven column lists).