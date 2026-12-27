# Database Schema

All tables are created automatically and idempotently on first run by `meb_ensure_schema()` in `meb_lib.php`. No manual SQL setup is required for a fresh installation.

Table names use the configurable `db.prefix` setting in `config.php` (default: `meb_`). Set `'prefix' => 'id7_'` if connecting to an existing legacy database.

> **Security:** Direct HTTP access to `*.sql` files is blocked via `.htaccess` (`Require all denied`).

## Tables

### `meb_snapshots` (`<prefix>snapshots`)

Periodic vehicle status snapshots recorded by `cron.php` whenever any tracked field changes (SoC, range, charging state/power, plug status, or odometer).

Key columns:
- `vin` — 17-character vehicle identification number
- `captured_at` — local recording timestamp (`app.timezone`)
- `car_timestamp` — `carCapturedTimestamp` reported by the vehicle (converted to `app.timezone`)
- `soc_pct`, `range_km`, `target_soc_pct`, `odometer_km`
- `charging_state`, `charge_power_kw`, `charge_rate_kmph`, `remaining_minutes`
- `plug_connection`, `plug_lock`, `external_power`, `is_charging`, `is_plugged`
- `latitude`, `longitude` — optional/nullable (the VW web portal API does not return vehicle GPS coordinates)
- `raw_json`

Trips and daily mileage in `calendar.php`, `trips.php`, and `export.php` are derived from consecutive odometer deltas in this table.

### `meb_charge_sessions` (`<prefix>charge_sessions`)

Charging sessions opened when `is_charging` transitions to active and closed once charging stops.

Key columns:
- `vin`, `started_at`, `ended_at`, `status` (`open` | `closed`), `updated_at`
- `start_soc_pct`, `end_soc_pct`, `start_odometer_km`, `end_odometer_km`, `max_power_kw`
- `energy_kwh_est` — net battery estimate `ΔSoC × battery_capacity_kwh` (without losses)
- `energy_kwh_manual` — optional exact kWh read from the charger/invoice (overrides estimate and skips loss factor)
- `price_per_kwh` — unit electricity price (defaults to `weconnect.default_price_per_kwh`)
- `cost` — billed session cost (`billed_kwh × price_per_kwh`, stored in your configured currency; legacy `cost_czk` column is renamed automatically on first run)

### `meb_weather_hourly` (`<prefix>weather_hourly`)

Hourly weather observations downloaded from Open-Meteo for the configured home location (`weather.location_key`, `weather.latitude`, `weather.longitude`). If optional/imported snapshot GPS coordinates are present and farther than `weather.nearby_km` from home, rounded remote GPS buckets are supported too.

Key columns:
- `location_key`, `hour_at` (`UNIQUE`)
- `latitude`, `longitude`
- `temp_c`, `apparent_temp_c`, `precipitation_mm`, `wind_kmh`, `weather_code`
- `source` (`archive` | `forecast`), `updated_at`

### `meb_trip_temp_overrides` (`<prefix>trip_temp_overrides`)

Optional manual ambient temperature overrides entered per individual trip in `calendar.php`. Clearing a value deletes the row and reverts to `meb_weather_hourly`.

Key columns:
- `trip_end_at` (`PRIMARY KEY`) — exact end timestamp (`end_at`) of the reconstructed trip in `app.timezone`
- `temp_c` — manual temperature override in °C (`-50.0` to `60.0`)
- `updated_at` — last modification timestamp in `app.timezone`

### `meb_meta` (`<prefix>meta`)

Simple key-value store (`meta_key`, `meta_value`, `updated_at`) used for last cron status (`last_cron_run`), weather sync timestamp (`weather_last_sync`), disconnect alert deduplication (`weconnect_disconnect_alert_sent`), and one-time migration flags.

### `meb_logs` (`<prefix>logs`)

Cron execution log (`created_at`, `ok`, `message`). Consecutive identical messages are deduplicated; opening `logs.php` prunes records beyond the latest 100 entries.
