# Contributing

Thanks for your interest in meb-log!

## Reporting bugs and requesting features

Please use the issue templates. For bugs, include your PHP version,
database (MySQL/MariaDB + version), hosting type (shared/VPS, Apache/nginx),
car model, and the relevant log lines from `logs/` with any secrets removed.

## Pull requests

- Keep changes small and focused; one topic per PR.
- The project is plain PHP 8.3 with no runtime dependencies — please keep it that way.
- Run the offline self-test before submitting: `php cron.php --self-test`
- Never commit `config.php`, tokens, session data, logs, or personal trip/charging data.
- UI strings live in `app/lang/` — if you add a string, add it to all languages
  (en, cs, de) or at least to `en.php`.

## Security

See [SECURITY.md](SECURITY.md) — please report vulnerabilities privately.
