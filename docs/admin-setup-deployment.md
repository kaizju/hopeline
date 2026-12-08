## First-run setup migration notes

Back up first:

```sh
mysqldump -u root hopeline > hopeline_backup_YYYYMMDD.sql
```

Test the migration on a copy of the database first. The migration intentionally prints duplicate phone values before adding the unique key. Fix any returned duplicates manually, then run the migration once against the live database. It does not delete or re-number records. Do not import `db/schema.sql` into an installation that already has data.

`db/seed-demo.sql` is only for an empty database. Change any demo account passwords (such as `Admin@123`) that still exist in real data.

## Deployment checklist

- Serve the site over HTTPS and redirect HTTP to HTTPS at Apache or the hosting proxy. HopeLine session cookies use `Secure`, `HttpOnly`, and `SameSite=Lax`.
- Set `HOPELINE_ENV=production`; if TLS ends at a trusted proxy, set `HOPELINE_TRUST_PROXY=1` and have that proxy overwrite `X-Forwarded-Proto`.
- Set `HOPELINE_SETUP_KEY` to a long, one-time value in the server environment or a private config file outside the web root. The committed `config/config.example.php` shows the private file format; copy it outside the repository and replace every placeholder.
- Set `HOPELINE_SECRETS_FILE` when using a private config file outside the default XAMPP path. Supply database credentials and API keys through that file or environment variables.
- Use a dedicated MySQL account with only the privileges the application needs. Do not run the web app as MySQL `root`.
- Keep `display_errors` off in production and route PHP errors to a protected server log.
- Keep all real credentials, API keys, setup keys, `.env` files, CSV exports, and uploaded photos out of the repository.
- Schedule and periodically verify database backups.
- After first setup, remove or disable `app/account/setup.php` and unset the setup key. The server also locks the wizard when any admin exists or `settings.setup_completed` is present.

## Admin password recovery

Do not add a public password-recovery page. Use an authorized server operator and an offline CLI procedure: prompt for a new password in a PHP script outside the web root, generate its hash with `password_hash($password, PASSWORD_DEFAULT)`, and update the selected admin row with a PDO prepared statement constrained by `id` and `role = 'admin'`. Never put the plaintext password in SQL history or logs. Verify the account with the admin through a separate trusted channel, then remove the temporary recovery script.
