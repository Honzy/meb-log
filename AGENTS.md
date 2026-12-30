# AGENTS.md — AI Assistant Guide

Instructions for AI coding assistants working on **meb-log**, a self-hosted PHP 8.3 EV charging & trip logger for Volkswagen vehicles (We Connect portal authproxy + email OTP).

## Architecture

- **Pure PHP 8.3**, zero frameworks, zero runtime Composer dependencies.
- **Data collection (`cron.php` + `vw_portal.php`)**: polls the vehicle periodically (every ~5 min) via the Volkswagen web portal authproxy (cookie session + email OTP login in `login.php`), stores state snapshots in `<prefix>snapshots` (default `meb_snapshots`, configured via `db.prefix`), and opens/closes charging sessions in `<prefix>charge_sessions`.
- **Derived analytics (`meb_lib.php`)**:
  - **Billed energy**: manual kWh from charger if entered, otherwise `ΔSoC × battery_capacity_kwh × (1 + charging_loss_factor)`.
  - **Trips**: reconstructed on the fly from consecutive odometer increases in `<prefix>snapshots` (`meb_trips_from_readings()`, merged across `< 15 min` pauses without charging in `meb_merge_nearby_trips()`).
  - **Weather**: hourly temperatures fetched from Open-Meteo into `<prefix>weather_hourly` (`meb_weather_sync_if_due()`).
  - **AI JSON export (`export.php`)**: token-protected read-only summary, monthly breakdown, distance × temperature matrix, charges, and merged trips — strictly without VIN, GPS, or credentials.

## Key Files

| Path | Role |
| --- | --- |
| `config.example.php` | Public configuration template (copy to `config.php`; never commit `config.php`). |
| `meb_lib.php` | Core library: DB schema, config/i18n helpers, analytics, weather, AI export, self-tests. |
| `vw_portal.php` | VW portal HTTP client, domain-isolated cookie jar, OTP flow, vehicle poller. |
| `meb_ui.php` | Shared session auth (`ui_password`), CSRF protection, CSS, and navigation. |
| `meb_mail.php` | Minimal SMTPS (port 465) plain-text alert client. |
| `meb_tronity.php` | Zero-dependency Tronity `.xlsx` parser & idempotent DB importer. |
| `cron.php` | CLI & token/IP-gated HTTP entrypoint (`--self-test`, `--login`, `--otp`, `--weather-sync`, `--import-tronity`). |
| `index.php` | Overview: latest snapshot, most recent driving day trips (linking to `calendar.php`), and latest 5 charging sessions. |
| `sessions.php` | Full paginated charging sessions list with manual kWh & electricity price editing. |
| `login.php` | Web wizard for We Connect login and email OTP verification. |
| `stats.php` | Monthly charging & consumption statistics with month detail view. |
| `trips.php` | Chart.js dashboards (distance, consumption vs. temp, distance × temp, cost/100 km, spend, price tiers). |
| `calendar.php` | Monthly driving/charging calendar and daily trip/charge breakdown. |
| `logs.php` | Latest 100 cron log entries (paginated by 10). |
| `import.php` | Web UI for previewing and importing Tronity `Charges.xlsx` and `Trips.xlsx` exports. |
| `export.php` | Read-only JSON export endpoint (`?token=` or `Authorization: Bearer`). |
| `app/lang/{en,cs,de}.php` | Language packs (flat PHP arrays; configured via `lang` in `config.php`). |

## Conventions

- **Git workflow**:
  - **Default target branch is `dev`**: commit and push all changes to `dev` unless the user explicitly instructs otherwise (e.g. merging/pushing to `main`).
  - Pushing to `dev` runs CI and (when configured) deploys to the staging/testing site for user review before merging into `main`.
- **Code & docs language**: write new code, identifiers, public documentation, and commit messages in **English**.
- **UI & Theming**:
  - Every UI page must include `meb_ui_theme_init_script()` in `<head>` and `meb_ui_brand_bar($appName)` at the top of `<main>` so the light/dark mode toggle (`localStorage` key `meb_theme`) works consistently without FOUC.
  - Use CSS custom properties (`--bg`, `--card`, `--ink`, `--muted`, `--line`, `--accent`, etc.) instead of hardcoded light-only colors.
- **Localization (`app/lang/`)**:
  - Never hardcode user-facing text, brand names (`meb_app_name()`), currencies (`meb_currency()`), or timezones (`meb_tz()` / `meb_timezone()`) in UI pages.
  - Use `meb_t()`, `meb_tp()` (for plurals), `meb_lang_list()`, and `meb_fmt_num()`.
  - Keep **100% key and placeholder parity** across `app/lang/en.php`, `cs.php`, and `de.php` (enforced by `--self-test`).
  - Pass `JSON_HEX_TAG` whenever embedding JSON inside `<script>` tags.
- **Database changes**:
  - `meb_ensure_schema()` creates missing tables/columns idempotently.
  - Keep schema documentation in `doc/database.md` in sync with `meb_ensure_schema()`.
  - Never commit personal SQL dumps or personal trip/invoice data.
- **Security**:
  - Never commit `config.php`, passwords, API tokens, cookies, session files, VINs, or personal hostnames/IPs.
  - Never print secrets in chat, logs, error responses, or commit messages.
  - Any new internal directory in the web root must include `.htaccess` with `Require all denied`.
  - Keep `data/tokens/`, `data/sessions/`, and `logs/*.log` gitignored.

## Verification

Run before committing any change:

```bash
for f in *.php app/lang/*.php; do php -l "$f" || exit 1; done
php cron.php --self-test
```

`php cron.php --self-test` runs offline without a database and falls back to `config.example.php` when `config.php` is not present.
