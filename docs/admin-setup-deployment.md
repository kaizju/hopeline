# HopeLine deployment notes

## Fresh install (new, empty database)

1. Create an empty MySQL/MariaDB database and a **dedicated database user** (not `root`) with access to only that database. On shared hosting this is done in the hosting panel, and names are usually prefixed (for example `u123456789_hopeline`).
2. Import `db/schema.sql` into that database (phpMyAdmin → select the database → Import). The schema creates all tables, the default settings, and the fleet units.
   - If your host does not allow `CREATE DATABASE`, remove the `CREATE DATABASE` and `USE` lines at the top of the file before importing.
3. **Do not import `db/seed-demo.sql`** on a real deployment. It creates an admin account with a known password, and an existing admin locks the setup wizard.
4. Create the private secrets file (see below), upload the application, and open the site to run the first-run wizard.

## Private secrets file

`config/config.php` loads `private/hopeline-secrets.php` (inside the site folder) unless `HOPELINE_SECRETS_FILE` points elsewhere. Use this layout when your host only gives you access to the web root (for example FTP-only access):

```text
private/
├── .htaccess                 contains: Require all denied
└── hopeline-secrets.php      real credentials (never commit this file)
```

Copy `config/config.example.php` to `private/hopeline-secrets.php` and replace every placeholder:

- Database host, name, user, and password (the user must not be `root`)
- `$baseUrl`: the exact public URL, with `https://` and no trailing slash. Add `/hopeline` only if the app is in a subfolder.
- `OPENWEATHER_API_KEY`
- `HOPELINE_SETUP_KEY`: a long, random, one-time value. Never reuse the example value.

Set the file permissions to `640`. After uploading, open `https://your-domain/private/hopeline-secrets.php` in a browser. It must return **403 Forbidden** (a blank page is also safe). If you can see the file's contents, delete it immediately and fix the `.htaccess` before continuing.

If you control a folder above the web root, you can place the file there instead and set `HOPELINE_SECRETS_FILE` to its absolute path.

## Upload checklist

Upload the application files only. Do **not** upload:

- `db/`, `docs/`, `.git/`, `README.md`, or any `.sql`, `.csv`, `.env`, or log files
- `private/hopeline-secrets.php` from a repository checkout (create it on the server or upload your own copy separately)

Make sure the folder used for uploaded incident photos is writable by the web server and does not execute PHP.

## Host requirements

- **PHP 8.1 or newer.** The code uses `array_is_list()`.
- PHP extensions: `pdo_mysql`, `mbstring`, `curl` or `openssl`, `exif`, and `fileinfo`.
- MariaDB 10.4+ or MySQL 8+ (the schema uses a stored generated column).
- A valid SSL certificate with HTTPS forced. Session cookies are `Secure`, and browser geolocation requires HTTPS.

## Deployment checklist

- Serve the site over HTTPS and redirect HTTP to HTTPS at Apache or the hosting proxy. HopeLine session cookies use `Secure`, `HttpOnly`, and `SameSite=Lax`.
- Set `HOPELINE_ENV=production`. If TLS ends at a trusted proxy or CDN, also set `HOPELINE_TRUST_PROXY=1` and have that proxy overwrite `X-Forwarded-Proto`. Without this, the HTTPS redirect can loop.
- Set `HOPELINE_SETUP_KEY` to a long, one-time value in the server environment or the private secrets file.
- Use a dedicated MySQL account with only the privileges the application needs. The application refuses to start in production as `root`.
- Keep `display_errors` off in production and route PHP errors to a protected server log (`HOPELINE_ERROR_LOG`).
- Keep all real credentials, API keys, setup keys, `.env` files, CSV exports, and uploaded photos out of the repository.
- Schedule and periodically verify database backups.
- Behind a proxy or CDN, all visitors can appear to share one IP address, which makes the login throttle lock out everyone after a few failures. Resolve the real client IP before relying on the throttle.

## First-run setup

1. Open the site. While no admin exists and `settings.setup_completed` is absent, the login page redirects to `app/account/setup.php`.
2. Enter the setup key, then create the admin, manager, and responder accounts.
3. Export the accounts CSV immediately. Passwords are shown only once. Store the file safely and delete it from Downloads.
4. After setup, **delete `app/account/setup.php` from the server** and remove the setup key from the secrets file. The server also locks the wizard when any admin exists or `settings.setup_completed` is present.

## Upgrading an existing database

Back up first:

```sh
mysqldump -u root hopeline > hopeline_backup_YYYYMMDD.sql
```

Test any change on a copy of the database first. Never re-import `db/schema.sql` into an installation that already has data. Apply only the files in `db/migrations/` that your database is missing.

For the admin-setup migration (`2026_12_03_admin_setup.sql`), the script intentionally prints duplicate phone values before adding the unique key. Fix any duplicates manually, then run the migration once against the live database. It does not delete or re-number records.

`db/seed-demo.sql` is only for an empty local database. Change any demo account passwords (such as `Admin@123`) that still exist in real data.

## Admin password recovery

Do not add a public password-recovery page. Use an authorized server operator and an offline CLI procedure: prompt for a new password in a PHP script outside the web root, generate its hash with `password_hash($password, PASSWORD_DEFAULT)`, and update the selected admin row with a PDO prepared statement constrained by `id` and `role = 'admin'`. Never put the plaintext password in SQL history or logs. Verify the account with the admin through a separate trusted channel, then remove the temporary recovery script.