# MEB Log

[![CI](https://github.com/Honzy/meb-log/actions/workflows/ci.yml/badge.svg)](https://github.com/Honzy/meb-log/actions/workflows/ci.yml)

**English** | [Česky](README.cs.md) | [Deutsch](README.de.md)

Self-hosted PHP 8.3 charging, trip, and consumption logger for Volkswagen EVs (MEB / We Connect). Built with pure PHP and MySQL/MariaDB — no framework and zero runtime dependencies (Composer optional), designed to run cleanly on standard shared PHP hosting or VPS.

## Features

- **Automatic polling (`cron.php`)**: fetches battery SoC, range, charging state/power, and odometer via the Volkswagen portal authproxy (cookie session with keep-alive + email OTP login).
- **Overview (`index.php`)**: live vehicle status snapshot, trips from the most recent driving day (clicking opens that day in the calendar), and the latest 5 charging sessions.
- **Charging sessions (`sessions.php`)**: full paginated session history — automatically detects charging sessions, estimates billed energy from `ΔSoC × battery_capacity_kwh × (1 + charging_loss_factor)`, and lets you override exact charger kWh and electricity price per session.
- **Monthly statistics (`stats.php`)**: SoC-corrected grid consumption (`kWh/100 km`), average charging price, total spend, mileage, and weighted driving temperature.
- **Interactive charts (`trips.php`)**: yearly, monthly, and daily Chart.js visualizations — distance driven, consumption vs. temperature, consumption by trip length (`≤ 15 km` vs. `16–50 km`) and temperature band, cost per 100 km, charging spend, and stacked price-tier breakdown.
- **Calendar view (`calendar.php`)**: monthly driving/charging markers with clickable daily trip & session breakdowns.
- **Hourly weather sync**: automatically fetches historical and current hourly temperatures from [Open-Meteo](https://open-meteo.com/) for your configured location.
- **Read-only AI JSON export (`export.php`)**: token-protected JSON feed (summary, monthly stats, merged trips, charging sessions) stripped of VIN and GPS for analysis with AI assistants.
- **Disconnect alerts**: optional SMTP email notification (sent once per outage) when the We Connect session requires re-authentication.
- **Tronity history import (`import.php` / CLI)**: zero-dependency `.xlsx` import of historical Tronity charges and trips (see [`doc/tronity.md`](doc/tronity.md)).
- **Multi-language UI**: English (`en`), Czech (`cs`), and German (`de`) in `app/lang/`, configured in `config.php`.

## Screenshots

| Overview | Charts |
| --- | --- |
| ![Overview](doc/screenshots/overview.jpg) | ![Charts](doc/screenshots/charts.jpg) |

| Calendar | Monthly Statistics |
| --- | --- |
| ![Calendar](doc/screenshots/calendar.jpg) | ![Monthly Statistics](doc/screenshots/stats.jpg) |

## Requirements

- PHP 8.3+ with `mysqli` and `curl` extensions
- MySQL 8+ or MariaDB 10.5+
- **Apache** (works out of the box via `.htaccess`) or **nginx** with PHP-FPM (see [`doc/nginx.conf.example`](doc/nginx.conf.example) for the equivalent security rules blocking `config*.php`, `composer.json`, `app/`, `data/`, `doc/`, `logs/`, and `*.md` / `*.sql` / `*.log` / `*.pem`)

## Quick Start

1. **Install the project** (no runtime Composer dependencies — pick either option):
   - **Direct download / Git:** clone or unzip into your web root, then copy the configuration template:
     ```bash
     cp config.example.php config.php
     ```
   - **Composer (optional, creates `config.php` automatically once published on Packagist):**
     ```bash
     composer create-project honzy/meb-log
     ```
2. **Edit `config.php`:**
   - Set `lang` (`'en'`, `'cs'`, or `'de'`), `app` (`name`, `vehicle_name`, `timezone`, `currency`), and `weather` coordinates.
   - Fill in `db` credentials, `weconnect` vehicle parameters (`battery_capacity_kwh`, `default_price_per_kwh`), strong random values in `security` (`ui_password`, `cron_token`, `ai_token`), and optional `mail` SMTP settings.
   - `weconnect.email` and `weconnect.password` are **optional**: leave them empty to enter your We Connect credentials interactively in `login.php` (never saved to disk), or fill them in for one-click sign-in and automatic silent session refresh.
3. **Upload to your web root** (tables are created automatically on first run via `meb_ensure_schema()` — see [`doc/database.md`](doc/database.md)).
4. **Sign in to We Connect:**
   - Open `https://your-domain.example/login.php`, unlock with `security.ui_password`, enter your We Connect credentials if you left them empty in `config.php` (or click **Sign in to We Connect** directly if saved), and enter the email OTP code if requested.
   - Or via CLI (requires `weconnect.email`/`password` in `config.php`):
     ```bash
     php cron.php --login
     php cron.php --otp 123456
     ```
5. **Schedule cron (every 5 minutes):**
   ```cron
   */5 * * * * /usr/bin/php /path/to/meb-log/cron.php >> /path/to/meb-log/logs/cron.log 2>&1
   ```
   Alternatively, trigger `https://your-domain.example/cron.php?token=YOUR_CRON_TOKEN` via HTTP GET.

## CLI Commands

```bash
php cron.php --self-test            # Offline syntax/logic/i18n checks (works with config.example.php)
php cron.php --login                # Start We Connect login (may trigger email OTP)
php cron.php --otp 123456           # Complete email OTP verification
php cron.php                        # Run one vehicle poll + periodic weather sync
php cron.php --weather-sync         # Incremental Open-Meteo sync
php cron.php --weather-sync --full  # Full historical weather backfill
php cron.php --import-tronity --charges=Charges.xlsx --trips=Trips.xlsx --dry-run
```

## Importing History from Tronity

Historical charging sessions and trips exported from Tronity (`.xlsx`) can be imported via the web UI (`import.php`) or CLI (`cron.php --import-tronity`), safely without overwriting existing live data. See [`doc/tronity.md`](doc/tronity.md) for step-by-step instructions.

## Weather & Ambient Temperature (Optional)

The Volkswagen web portal API used by `meb-log` does **not** return the vehicle's GPS location or outside ambient temperature. To still correlate EV consumption with weather, `meb-log` uses a lightweight workaround:

- **Home coordinates + Open-Meteo:** `cron.php` periodically (every 3 hours) fetches historical and current hourly temperatures from [Open-Meteo](https://open-meteo.com/) (free, no API key required) for the coordinates configured in `weather` in `config.php`.
- **Completely optional:** Weather tracking is not required for charging logs, mileage, costs, or calendar tracking. If you do not need temperature analytics, set `'weather' => ['enabled' => false]` in `config.php` — `cron.php` will skip Open-Meteo calls and temperature-dependent charts will simply stay hidden.
- **Manual override per trip:** Because home weather may not match trips driven far away (e.g., mountain or holiday trips) or departures from a heated garage, you can manually override the temperature (`°C`) for any individual trip in `calendar.php`. Clearing the field reverts that trip to Open-Meteo. Manual overrides automatically flow into monthly average driving temperatures, merged trips (`< 15 min` pauses), the consumption charts in `trips.php`, and the JSON export in `export.php`.

## AI JSON Export

Protected by `security.ai_token` via `?token=...` or `Authorization: Bearer ...`:

- `export.php?token=...` — full dataset (summary + monthly + distance/temp matrix + charges + merged trips)
- `export.php?token=...&year=2026` — filter by year
- `export.php?token=...&section=summary|trips|charges|all` — single section
- `export.php?token=...&download=1` — download as `.json` attachment

## Adding a Language

1. Copy [`app/lang/en.php`](app/lang/en.php) to `app/lang/<code>.php` (e.g. `app/lang/fr.php`).
2. Translate all values while keeping keys and `{placeholder}` names identical.
3. Add the language code to `meb_supported_langs()` in `meb_lib.php` and verify with `php cron.php --self-test`.
4. Set `'lang' => '<code>'` in `config.php`.

## Security Notes

- Always serve the dashboard and export endpoint over **HTTPS**.
- Never commit `config.php`, `data/tokens/`, `data/sessions/`, or `logs/*.log`.
- Verify that direct HTTP requests to `/config.php`, `/app/lang/en.php`, `/data/`, `/doc/`, and `/logs/` return **HTTP 403**.

## Disclaimer

This is an unofficial, independent self-hosted project for Volkswagen We Connect vehicles and is not affiliated with, endorsed by, or connected to Volkswagen AG. Use at your own risk.

## License

Released under the [MIT License](LICENSE).
