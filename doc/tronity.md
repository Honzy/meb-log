# Importing History from Tronity

**English** | [Česky](tronity.cs.md) | [Deutsch](tronity.de.md) · [← Back to README](../README.md)

MEB Log includes an official, zero-dependency importer for historical charging sessions and trips exported from [Tronity](https://app.tronity.io/) (`.xlsx`). It converts Tronity exports directly into native MEB Log tables (`<prefix>charge_sessions` and `<prefix>snapshots`) so historical mileage, charging costs, calendar days, statistics, charts, and AI JSON export work identically to live We Connect polls.

## 1. Export Excel Files from Tronity

> **Important:** Before exporting, switch the Tronity web interface language to **English**. The importer matches the English column headers (e.g. `Start Date`, `End Date`, `Charged (kWh)`, `Start`, `End`, `Distance (km)`, `Odometer (km)`), so exports generated in other languages will not be recognized.

1. Sign in to **[app.tronity.io](https://app.tronity.io/)** and make sure the interface language is set to **English**.
2. Export **Trips**:
   - Open **[app.tronity.io/trips](https://app.tronity.io/trips)**.
   - Set the **From** / **To** date range to cover the history you want to import.
   - Click the **Excel export (`X`)** icon in the toolbar (circled below) to download `Trips.xlsx`.
3. Export **Charges**:
   - Open **[app.tronity.io/charges](https://app.tronity.io/charges)**.
   - Set the same **From** / **To** date range.
   - Click the same **Excel export (`X`)** icon to download `Charges.xlsx`.

![Tronity Excel export button on app.tronity.io](screenshots/tronity-export.jpg)

> **Privacy note:** Personal columns from Tronity (`Start address`, `Destination address`, `Address`, `Charging point`, `Company`, `Reason for the trip`, `Tags`, `Comment`) are **ignored** and never stored in the MEB Log database.

## 2. Import via Web UI (`import.php`)

Ideal for shared PHP hosting or quick imports without SSH:

1. Open `https://your-domain.example/import.php` and unlock with `security.ui_password`.
2. Upload **`Charges.xlsx`** and/or **`Trips.xlsx`** (you can import one or both at once).
3. Choose the **Import scope**:
   - **Only records older than existing data (recommended, safe):** automatically detects the earliest timestamp already in your database and imports only strictly older records. On an empty database, all rows are imported.
   - **Only records strictly before a specific date/time:** manually limit imports to records before `YYYY-MM-DD` or `YYYY-MM-DD HH:MM`.
   - **All non-duplicate records:** imports across the entire file without a date cutoff (useful for filling gaps). Existing charging sessions (within ±2 minutes) and existing snapshot timestamps are still skipped and never overwritten.
4. *(Optional)* Check **Also import Tronity trip temperatures (`Weather (C)`)** if you want Tronity's per-trip temperatures saved into `<prefix>trip_temp_overrides`. Leave it unchecked if you prefer automatic hourly temperatures from Open-Meteo.
5. Click **Preview (dry run)** first to verify the exact counts without modifying the database, then click **Import to database**.

## 3. Import via CLI (`cron.php`)

For VPS / SSH access or scripted imports:

```bash
# Dry-run preview first (does not write to the database)
php cron.php --import-tronity \
  --charges=/path/to/Charges.xlsx \
  --trips=/path/to/Trips.xlsx \
  --dry-run

# Safe import (auto-cutoff before any existing live data, or all rows if DB is empty)
php cron.php --import-tronity \
  --charges=/path/to/Charges.xlsx \
  --trips=/path/to/Trips.xlsx
```

Available CLI options:

| Flag | Description |
| --- | --- |
| `--charges=FILE` | Path to Tronity `Charges.xlsx` export (optional if `--trips` is provided). |
| `--trips=FILE` | Path to Tronity `Trips.xlsx` export (optional if `--charges` is provided). |
| `--dry-run` | Parse files and print the JSON summary without writing to the database. |
| `--before=DATE` | Only import records strictly before `YYYY-MM-DD` or `YYYY-MM-DD HH:MM`. |
| `--all` | Ignore auto-cutoff and import all non-duplicate records (still never overwrites existing rows). |
| `--import-weather` | Also import Tronity `Weather (C)` values into `<prefix>trip_temp_overrides` (skips existing overrides). |
| `--vin=VIN` | Override the 17-character VIN written to imported rows (otherwise resolved from `config.php` or existing DB rows). |

## 4. How the Conversion Works

- **Charges → `<prefix>charge_sessions` + charging snapshots:**
  - `Charged (kWh)` is saved as `energy_kwh_est`, and `Charged total (kWh)` (when present) as `energy_kwh_manual` so MEB Log uses the exact billed kWh without applying `charging_loss_factor` twice.
  - `Charging rate` is parsed currency-agnostically (e.g. `9`, `7.9`, `0 Kč`, `10kč`, `7.5 DC`, `0.39 EUR`, `0,35 €`, `$0.28`). Free `0` sessions stay `0.00`.
  - Any currency column matching `Costs (...)` (e.g. `Costs (EUR)`, `Costs (CZK)`, `Costs (USD)`) is imported into `cost`.
  - Start (`+2 s`, `is_charging = 1`) and end (`+3 s`, `is_charging = 0`) charging snapshots are created so SoC continuity works and nearby trips separated by charging are never merged.
- **Trips → synthetic `<prefix>snapshots`:**
  - MEB Log reconstructs trips from consecutive odometer increases in `<prefix>snapshots`.
  - Each imported trip writes a start snapshot (`odometer_km - distance_km`, `start_soc_pct`) and an end snapshot (`odometer_km`, `end_soc_pct`).
  - Trips longer than 25 minutes automatically receive intermediate snapshots every 20 minutes with linearly interpolated odometer and SoC so calendar and chart reconstruction keeps long trips intact (below the 30-minute gap threshold).
  - Zero-minute trips (`Start == End`) use `+10 s` on the end snapshot so the distance delta is preserved cleanly.
- **Idempotency & safety:**
  - All writes run inside a single database transaction.
  - Re-running the same export skips already-imported charging sessions (matching `started_at` within ±2 minutes) and snapshots (matching exact `captured_at`).

## 5. Post-Import Weather Backfill (Optional)

If you use Open-Meteo (`weather.enabled = true`) and left **Import Tronity trip temperatures** unchecked, backfill historical hourly temperatures for your newly imported date range:

```bash
php cron.php --weather-sync --full
```

Or via HTTP:

```text
https://your-domain.example/cron.php?token=YOUR_CRON_TOKEN&weather_sync=1&full=1
```
