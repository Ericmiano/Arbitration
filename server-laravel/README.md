# AAK Arbitration - backend (Laravel 12, PHP 8.2)

The API for the AAK arbitration system. The React frontend lives in
`../client`; deployment is covered in `../DEPLOYMENT.md` and the schema in
`../DATABASE.md`.

## Running it locally (Windows + XAMPP)

Three things must be running. Use the PHP 8.2 binary, not XAMPP's bundled PHP:

```powershell
$php = "$env:LOCALAPPDATA\Microsoft\WinGet\Packages\PHP.PHP.8.2_Microsoft.Winget.Source_8wekyb3d8bbwe\php.exe"

# 1. MySQL - or click Start next to MySQL in the XAMPP Control Panel
Start-Process C:\xampp\mysql\bin\mysqld.exe -ArgumentList '--defaults-file=C:\xampp\mysql\bin\my.ini' -WindowStyle Hidden

# 2. Backend API -> http://127.0.0.1:8000 (from this folder; leave the window open)
& $php artisan serve --host=127.0.0.1 --port=8000

# 3. Frontend -> http://localhost:5173 (in a second window, from ../client)
npm run dev
```

Optional, in a third window: `& $php artisan queue:work` processes uploaded-document
scans as they arrive. Without it, scans wait until a worker runs.

Stop any of them with `Ctrl+C` in its window.

## Checks (the same ones CI runs)

```powershell
& $php artisan test                                          # feature + unit tests
& $php vendor/bin/pint --test                                # formatting (drop --test to fix)
& $php vendor/bin/phpstan analyse --memory-limit=1G          # static analysis
```

Tests use a separate `aak_arbitration_laravel_test` database, rebuilt on every run.

## Backups

`scripts/backup-db.sh` dumps the database and uploaded documents, keeping 14 days.
In production it runs as a cPanel cron job at 02:00. On the dev laptop, the Windows
scheduled task "AAK Arbitration nightly DB backup" runs it into
`OneDrive\Documents\AAK\aak-backups`. To restore:
`gunzip -c <dump>.sql.gz | mysql -u <user> -p <database>`.
