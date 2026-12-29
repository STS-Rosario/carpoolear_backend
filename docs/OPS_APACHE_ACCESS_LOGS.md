# Apache access logs (Laravel / carpoolear.com.ar)

## Paths

| Log | Notes |
|-----|--------|
| `/var/log/apache2/laravel-access.log` | Current access log |
| `/var/log/apache2/laravel-access.log.*.gz` | Rotated (logrotate **rotate 14**; total size often ~400 MB) |

## Read rotated logs without unpacking the archive in place

```bash
sudo zcat /var/log/apache2/laravel-access.log.3.gz | less
# or extract a copy:
sudo zcat /var/log/apache2/laravel-access.log.3.gz > /tmp/laravel-access.3.log
```

Do **not** `gunzip` the `.gz` in `/var/log/apache2/` unless you intend to remove the compressed archive (logrotate expects it).

## Laravel application logs

`storage/logs/laravel-YYYY-MM-DD.log` on the app server (stack traces for 500s; correlate timestamp with access log UTC ↔ ART).

## Post-incident note (25–26 Dec 2026)

Spike of **500** on `GET /api/trips` with malicious `page` / `page_size` was mostly automated fuzzing (`213.5.130.216`), not a general login outage. Fix: validate pagination query params (422 instead of 500).