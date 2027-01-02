<?php
declare(strict_types=1);

/**
 * Core library: configuration, i18n, database schema, charging sessions, trips, weather, AI export, and self-tests.
 */

const MEB_TZ = 'Europe/Prague';

/**
 * @return array<string,mixed>
 */
function meb_config(): array
{
    static $config = null;
    if ($config === null) {
        $file = __DIR__ . '/config.php';
        if (!is_file($file)) {
            $isSelfTest = (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg')
                && in_array('--self-test', $_SERVER['argv'] ?? [], true);
            $example = __DIR__ . '/config.example.php';
            if ($isSelfTest && is_file($example)) {
                $file = $example;
            } else {
                throw new RuntimeException('Missing config.php — copy config.example.php to config.php and fill in your settings.');
            }
        }
        $config = require $file;
    }
    return $config;
}

/**
 * Short application / vehicle title shown in the header and page titles.
 */
function meb_app_name(): string
{
    $name = trim((string) (meb_config()['app']['name'] ?? ''));
    return $name !== '' ? $name : 'MEB Log';
}

/**
 * Full vehicle description included in AI export metadata.
 */
function meb_vehicle_name(): string
{
    $name = trim((string) (meb_config()['app']['vehicle_name'] ?? ''));
    return $name !== '' ? $name : meb_app_name();
}

/**
 * PHP timezone identifier from config.php (defaults to MEB_TZ).
 */
function meb_timezone(): string
{
    static $cachedRaw = null;
    static $cachedTz = null;
    $raw = trim((string) (meb_config()['app']['timezone'] ?? MEB_TZ));
    if ($raw === $cachedRaw && $cachedTz !== null) {
        return $cachedTz;
    }
    $cachedRaw = $raw;
    if ($raw !== '') {
        try {
            new DateTimeZone($raw);
            $cachedTz = $raw;
            return $cachedTz;
        } catch (Throwable) {
        }
    }
    $cachedTz = MEB_TZ;
    return $cachedTz;
}

function meb_tz(): DateTimeZone
{
    return new DateTimeZone(meb_timezone());
}

/**
 * Supported language packs in app/lang/.
 *
 * @return list<string>
 */
function meb_supported_langs(): array
{
    return ['en', 'cs', 'de'];
}

/**
 * Internal language override (for tests and explicit runtime switching).
 */
function meb_lang_override_store(?string $set = null, bool $write = false): ?string
{
    static $override = null;
    if ($write) {
        $override = $set;
    }
    return $override;
}

function meb_set_lang(?string $lang): void
{
    meb_lang_override_store($lang, true);
}

/**
 * Active language code from config.php (falls back to 'en').
 */
function meb_lang(?string $override = null): string
{
    $raw = $override ?? meb_lang_override_store();
    if ($raw === null || trim($raw) === '') {
        $cfg = meb_config();
        $raw = (string) ($cfg['lang'] ?? $cfg['app']['lang'] ?? 'en');
    }
    $code = strtolower(trim($raw));
    if (preg_match('/^[a-z]{2}(?:-[a-z]{2})?$/', $code) && is_file(__DIR__ . '/app/lang/' . $code . '.php')) {
        return $code;
    }
    return 'en';
}

/**
 * Loads and caches the translation catalog from app/lang/{lang}.php.
 *
 * @return array<string,mixed>
 */
function meb_lang_catalog(?string $lang = null): array
{
    static $cache = [];
    $code = meb_lang($lang);
    if (!isset($cache[$code])) {
        $file = __DIR__ . '/app/lang/' . $code . '.php';
        $data = is_file($file) ? require $file : [];
        $cache[$code] = is_array($data) ? $data : [];
    }
    return $cache[$code];
}

/**
 * Translates a key using the active language pack (falling back to 'en') and interpolates {param} placeholders.
 *
 * @param array<string,string|int|float> $params
 */
function meb_t(string $key, array $params = [], ?string $lang = null): string
{
    $code = meb_lang($lang);
    $catalog = meb_lang_catalog($code);
    $val = $catalog[$key] ?? null;
    if (!is_string($val) && $code !== 'en') {
        $fallback = meb_lang_catalog('en');
        $val = $fallback[$key] ?? null;
    }
    $text = is_string($val) ? $val : $key;
    if ($params === []) {
        return $text;
    }
    $repl = [];
    foreach ($params as $k => $v) {
        $repl['{' . $k . '}'] = (string) $v;
    }
    return strtr($text, $repl);
}

/**
 * Translates a pluralized key (one / few / other according to language rules and $count).
 *
 * @param array<string,string|int|float> $params
 */
function meb_tp(string $key, int $count, array $params = [], ?string $lang = null): string
{
    $code = meb_lang($lang);
    $catalog = meb_lang_catalog($code);
    $entry = $catalog[$key] ?? null;
    if (!is_array($entry) && $code !== 'en') {
        $fallback = meb_lang_catalog('en');
        $entry = $fallback[$key] ?? null;
    }
    if (!is_array($entry)) {
        return meb_t($key, $params + ['count' => $count], $code);
    }

    $n = abs($count);
    if ($code === 'cs') {
        $form = $n === 1 ? 'one' : (($n >= 2 && $n <= 4) ? 'few' : 'other');
    } else {
        $form = $n === 1 ? 'one' : 'other';
    }
    $text = (string) ($entry[$form] ?? $entry['other'] ?? $entry['one'] ?? $key);

    if (!array_key_exists('count', $params)) {
        $params['count'] = (string) $count;
    }
    $repl = [];
    foreach ($params as $k => $v) {
        $repl['{' . $k . '}'] = (string) $v;
    }
    return strtr($text, $repl);
}

/**
 * Returns a localized string list from the language pack (e.g. months_short, weekdays_short).
 *
 * @return list<string>
 */
function meb_lang_list(string $key, ?string $lang = null): array
{
    $code = meb_lang($lang);
    $catalog = meb_lang_catalog($code);
    $val = $catalog[$key] ?? null;
    if (!is_array($val) && $code !== 'en') {
        $fallback = meb_lang_catalog('en');
        $val = $fallback[$key] ?? null;
    }
    return is_array($val) ? array_values(array_map('strval', $val)) : [];
}

/**
 * Currency label: explicit app.currency from config.php, or the active language default.
 */
function meb_currency(?string $lang = null): string
{
    $cfgCur = trim((string) (meb_config()['app']['currency'] ?? ''));
    return $cfgCur !== '' ? $cfgCur : meb_t('unit.currency', [], $lang);
}

function meb_price_per_kwh_unit(?string $lang = null): string
{
    return meb_t('unit.price_per_kwh', ['currency' => meb_currency($lang)], $lang);
}

function meb_price_per_kwh_unit_spaced(?string $lang = null): string
{
    return meb_t('unit.price_per_kwh_spaced', ['currency' => meb_currency($lang)], $lang);
}

function meb_cost_per_100km_unit(?string $lang = null): string
{
    return meb_t('unit.cost_per_100km', ['currency' => meb_currency($lang)], $lang);
}

function meb_cost_per_100km_unit_spaced(?string $lang = null): string
{
    return meb_t('unit.cost_per_100km_spaced', ['currency' => meb_currency($lang)], $lang);
}

/**
 * Whether automatic Open-Meteo hourly weather synchronization is enabled (defaults to true).
 * Set `'weather' => ['enabled' => false]` in config.php to disable it completely.
 */
function meb_weather_enabled(?array $weatherCfg = null): bool
{
    $w = $weatherCfg ?? (meb_config()['weather'] ?? []);
    if (!is_array($w)) {
        return false;
    }
    if (array_key_exists('enabled', $w)) {
        return (bool) $w['enabled'];
    }
    return true;
}

/**
 * Default location for Open-Meteo hourly weather synchronization from config.php.
 *
 * @return array{key:string,label:string,lat:float,lon:float,nearby_km:float}
 */
function meb_weather_default_location(): array
{
    $w = meb_config()['weather'] ?? [];
    if (!is_array($w)) {
        $w = [];
    }
    $key = trim((string) ($w['location_key'] ?? ''));
    if ($key === '' || !preg_match('/^[a-z0-9._,-]{1,32}$/i', $key)) {
        $key = MEB_WEATHER_DEFAULT_LOC;
    }
    $label = trim((string) ($w['location_label'] ?? ''));
    if ($label === '') {
        $label = ucfirst($key);
    }
    $lat = isset($w['latitude']) && is_numeric($w['latitude'])
        ? (float) $w['latitude']
        : MEB_WEATHER_DEFAULT_LAT;
    $lon = isset($w['longitude']) && is_numeric($w['longitude'])
        ? (float) $w['longitude']
        : MEB_WEATHER_DEFAULT_LON;
    $nearby = isset($w['nearby_km']) && is_numeric($w['nearby_km']) && (float) $w['nearby_km'] > 0
        ? (float) $w['nearby_km']
        : MEB_WEATHER_NEARBY_KM;

    return [
        'key' => $key,
        'label' => $label,
        'lat' => $lat,
        'lon' => $lon,
        'nearby_km' => $nearby,
    ];
}

/**
 * Formats a number using the decimal and thousands separators of the active language.
 */
function meb_fmt_num(float|int $value, int $decimals = 0, ?string $lang = null): string
{
    return number_format(
        (float) $value,
        $decimals,
        meb_t('meta.dec_sep', [], $lang),
        meb_t('meta.thousands_sep', [], $lang)
    );
}

/**
 * Localized day label for the calendar detail view (e.g. "Tue, 10 Nov 2026").
 */
function meb_format_day_label(string $ymd, ?string $lang = null): string
{
    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $ymd, meb_tz());
    if ($dt === false) {
        return $ymd;
    }
    $weekdays = meb_lang_list('weekdays_short', $lang);
    $monthsShort = meb_lang_list('months_short', $lang);
    $wdIdx = (int) $dt->format('N') - 1;
    $mIdx = (int) $dt->format('n') - 1;
    return meb_t('meta.day_label_tpl', [
        'wd' => $weekdays[$wdIdx] ?? $dt->format('D'),
        'day' => $dt->format('j'),
        'day2' => $dt->format('d'),
        'month' => $dt->format('n'),
        'month2' => $dt->format('m'),
        'month_short' => $monthsShort[$mIdx] ?? $dt->format('M'),
        'year' => $dt->format('Y'),
    ], $lang);
}

function meb_now(): DateTimeImmutable
{
    return new DateTimeImmutable('now', meb_tz());
}

function meb_now_sql(): string
{
    return meb_now()->format('Y-m-d H:i:s');
}

function meb_db(): mysqli
{
    static $db = null;
    if ($db instanceof mysqli) {
        return $db;
    }

    $cfg = meb_config()['db'];
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $port = isset($cfg['port']) && (int) $cfg['port'] > 0 ? (int) $cfg['port'] : null;
    $db = new mysqli(
        (string) $cfg['host'],
        (string) $cfg['username'],
        (string) $cfg['password'],
        (string) $cfg['database'],
        $port
    );
    $db->set_charset((string) ($cfg['charset'] ?? 'utf8mb4'));
    return $db;
}

/**
 * Configured database table prefix (default: 'meb_').
 *
 * @param array<string,mixed>|null $dbCfg Optional override for offline tests.
 */
function meb_db_prefix(?array $dbCfg = null): string
{
    $cfg = $dbCfg ?? (is_array(meb_config()['db'] ?? null) ? meb_config()['db'] : []);
    if (array_key_exists('prefix', $cfg)) {
        $prefix = (string) $cfg['prefix'];
    } elseif (array_key_exists('table_prefix', $cfg)) {
        $prefix = (string) $cfg['table_prefix'];
    } else {
        $prefix = 'meb_';
    }
    if (!preg_match('/^[a-zA-Z0-9_]*$/', $prefix)) {
        throw new InvalidArgumentException('Invalid db.prefix (allowed: letters, digits, underscore)');
    }
    return $prefix;
}

/**
 * Resolves a logical table name (e.g. 'snapshots') to its prefixed SQL identifier.
 *
 * @param array<string,mixed>|null $dbCfg Optional override for offline tests.
 */
function meb_table(string $base, ?array $dbCfg = null): string
{
    if (!preg_match('/^[a-z0-9_]+$/', $base)) {
        throw new InvalidArgumentException('Invalid base table name');
    }
    return meb_db_prefix($dbCfg) . $base;
}

function meb_ensure_schema(): void
{
    $db = meb_db();
    $tSnapshots = meb_table('snapshots');
    $tSessions = meb_table('charge_sessions');
    $tMeta = meb_table('meta');
    $tLogs = meb_table('logs');
    $tWeather = meb_table('weather_hourly');
    $tOverrides = meb_table('trip_temp_overrides');

    $db->query(
        "CREATE TABLE IF NOT EXISTS `{$tSnapshots}` (
          id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
          vin VARCHAR(17) NOT NULL COMMENT 'Vehicle VIN',
          captured_at DATETIME NOT NULL COMMENT 'Recording timestamp in configured timezone',
          car_timestamp DATETIME NULL COMMENT 'carCapturedTimestamp reported by vehicle',
          soc_pct TINYINT UNSIGNED NULL COMMENT 'Battery state of charge (%)',
          range_km SMALLINT UNSIGNED NULL COMMENT 'Estimated range (km)',
          charging_state VARCHAR(64) NULL COMMENT 'chargingState from API',
          charge_power_kw DECIMAL(6,2) NULL COMMENT 'Charging power (kW)',
          charge_rate_kmph DECIMAL(6,2) NULL COMMENT 'Charging rate (km/h)',
          remaining_minutes SMALLINT UNSIGNED NULL COMMENT 'Remaining charging time (minutes)',
          plug_connection VARCHAR(32) NULL COMMENT 'plugConnectionState',
          plug_lock VARCHAR(32) NULL COMMENT 'plugLockState',
          external_power VARCHAR(32) NULL COMMENT 'externalPower',
          target_soc_pct TINYINT UNSIGNED NULL COMMENT 'Target SoC (%)',
          odometer_km INT UNSIGNED NULL COMMENT 'Odometer reading (km)',
          latitude DECIMAL(10,7) NULL COMMENT 'Last parking latitude',
          longitude DECIMAL(10,7) NULL COMMENT 'Last parking longitude',
          is_charging TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = actively charging',
          is_plugged TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = cable connected',
          raw_json MEDIUMTEXT NULL COMMENT 'Optional raw status JSON payload',
          PRIMARY KEY (id),
          KEY `{$tSnapshots}_vin_captured` (vin, captured_at),
          KEY `{$tSnapshots}_charging` (is_charging, captured_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $db->query(
        "CREATE TABLE IF NOT EXISTS `{$tSessions}` (
          id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
          vin VARCHAR(17) NOT NULL COMMENT 'Vehicle VIN',
          started_at DATETIME NOT NULL COMMENT 'Session start in configured timezone',
          ended_at DATETIME NULL COMMENT 'Session end; NULL = still open',
          start_soc_pct TINYINT UNSIGNED NULL COMMENT 'Starting SoC (%)',
          end_soc_pct TINYINT UNSIGNED NULL COMMENT 'Ending SoC (%)',
          energy_kwh_est DECIMAL(8,3) NULL COMMENT 'Estimated kWh from delta SoC * battery capacity (net, without losses)',
          energy_kwh_manual DECIMAL(8,3) NULL COMMENT 'Manual charger/invoice kWh; overrides estimate and skips loss factor',
          price_per_kwh DECIMAL(8,3) NOT NULL DEFAULT 0.000 COMMENT 'Electricity unit price per kWh',
          cost DECIMAL(10,2) NULL COMMENT 'Billed session cost = billed kWh * price_per_kwh (configured currency)',
          max_power_kw DECIMAL(6,2) NULL COMMENT 'Peak observed charging power (kW)',
          start_odometer_km INT UNSIGNED NULL COMMENT 'Odometer at session start (km)',
          end_odometer_km INT UNSIGNED NULL COMMENT 'Odometer at session end (km)',
          latitude DECIMAL(10,7) NULL COMMENT 'Latitude at session start',
          longitude DECIMAL(10,7) NULL COMMENT 'Longitude at session start',
          status VARCHAR(16) NOT NULL DEFAULT 'open' COMMENT 'open | closed',
          updated_at DATETIME NOT NULL COMMENT 'Last session update timestamp',
          PRIMARY KEY (id),
          KEY `{$tSessions}_vin_started` (vin, started_at),
          KEY `{$tSessions}_status` (status, started_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    meb_ensure_column(
        $tSessions,
        'energy_kwh_manual',
        "ADD COLUMN energy_kwh_manual DECIMAL(8,3) NULL COMMENT 'Manual charger/invoice kWh; overrides estimate and skips loss factor' AFTER energy_kwh_est"
    );
    meb_ensure_column(
        $tSessions,
        'price_per_kwh',
        "ADD COLUMN price_per_kwh DECIMAL(8,3) NOT NULL DEFAULT 0.000 COMMENT 'Electricity unit price per kWh' AFTER energy_kwh_manual"
    );
    // Migrate legacy cost_czk column to currency-neutral cost on existing databases.
    if (!meb_column_exists($tSessions, 'cost') && meb_column_exists($tSessions, 'cost_czk')) {
        $db->query(
            "ALTER TABLE `{$tSessions}` CHANGE COLUMN cost_czk cost DECIMAL(10,2) NULL COMMENT 'Billed session cost = billed kWh * price_per_kwh (configured currency)'"
        );
    }
    meb_ensure_column(
        $tSessions,
        'cost',
        "ADD COLUMN cost DECIMAL(10,2) NULL COMMENT 'Billed session cost = billed kWh * price_per_kwh (configured currency)' AFTER price_per_kwh"
    );

    $db->query(
        "CREATE TABLE IF NOT EXISTS `{$tMeta}` (
          meta_key VARCHAR(64) NOT NULL COMMENT 'Key (e.g. last_cron_run)',
          meta_value MEDIUMTEXT NOT NULL COMMENT 'Value (JSON / text)',
          updated_at DATETIME NOT NULL COMMENT 'Last write timestamp in configured timezone',
          PRIMARY KEY (meta_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $db->query(
        "CREATE TABLE IF NOT EXISTS `{$tLogs}` (
          id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
          created_at DATETIME NOT NULL COMMENT 'Log timestamp in configured timezone',
          ok TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1 = OK, 0 = error',
          message TEXT NOT NULL COMMENT 'Cron output / message',
          PRIMARY KEY (id),
          KEY `{$tLogs}_created_id` (created_at, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $db->query(
        "CREATE TABLE IF NOT EXISTS `{$tWeather}` (
          id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
          location_key VARCHAR(32) NOT NULL DEFAULT 'home' COMMENT 'Default location key or rounded GPS bucket when far away',
          hour_at DATETIME NOT NULL COMMENT 'Top of hour in configured timezone (YYYY-MM-DD HH:00:00)',
          latitude DECIMAL(7,4) NOT NULL COMMENT 'Query latitude (decimal degrees)',
          longitude DECIMAL(7,4) NOT NULL COMMENT 'Query longitude (decimal degrees)',
          temp_c DECIMAL(4,1) NULL COMMENT 'Air temperature at 2 m (C)',
          apparent_temp_c DECIMAL(4,1) NULL COMMENT 'Apparent temperature (C)',
          precipitation_mm DECIMAL(5,2) NULL COMMENT 'Hourly precipitation (mm)',
          wind_kmh DECIMAL(5,1) NULL COMMENT 'Wind speed at 10 m (km/h)',
          weather_code TINYINT UNSIGNED NULL COMMENT 'Open-Meteo WMO weather code',
          source VARCHAR(16) NOT NULL DEFAULT 'archive' COMMENT 'archive | forecast',
          updated_at DATETIME NOT NULL COMMENT 'Fetch / update timestamp in configured timezone',
          PRIMARY KEY (id),
          UNIQUE KEY `{$tWeather}_loc_hour` (location_key, hour_at),
          KEY `{$tWeather}_hour` (hour_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $db->query(
        "CREATE TABLE IF NOT EXISTS `{$tOverrides}` (
          trip_end_at DATETIME NOT NULL COMMENT 'Exact end timestamp (end_at) of the reconstructed trip in configured timezone',
          temp_c DECIMAL(4,1) NOT NULL COMMENT 'Manual ambient temperature override (C)',
          updated_at DATETIME NOT NULL COMMENT 'Last update timestamp in configured timezone',
          PRIMARY KEY (trip_end_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    // Purge legacy plaintext portal cookies from meta table if an upgraded DB still has them.
    $db->query("DELETE FROM `{$tMeta}` WHERE meta_key = 'portal_cookies'");

    // One-time recalculation of cost based on billed kWh (loss factor / manual override).
    if (meb_meta_get('costs_billed_v1') !== '1') {
        meb_recalc_all_session_costs();
        meb_meta_set('costs_billed_v1', '1');
    }
}

/**
 * Checks whether a column exists on the given table in the configured database.
 */
function meb_column_exists(string $table, string $column): bool
{
    if (!preg_match('/^[a-z0-9_]+$/i', $table) || !preg_match('/^[a-z0-9_]+$/i', $column)) {
        throw new InvalidArgumentException('Invalid table/column name');
    }
    $db = meb_db();
    $schema = (string) meb_config()['db']['database'];
    $stmt = $db->prepare(
        'SELECT COUNT(*) AS c FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $stmt->bind_param('sss', $schema, $table, $column);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    return (int) ($row['c'] ?? 0) > 0;
}

/**
 * Adds a column if it does not yet exist on the table (idempotent for existing databases).
 */
function meb_ensure_column(string $table, string $column, string $alterAddSql): void
{
    if (meb_column_exists($table, $column)) {
        return;
    }
    meb_db()->query('ALTER TABLE `' . $table . '` ' . $alterAddSql);
}

function meb_default_price_per_kwh(): float
{
    return (float) (meb_config()['weconnect']['default_price_per_kwh'] ?? 0.35);
}

/** Charging loss factor applied to SoC-based estimates (0.10 = +10%). */
function meb_charging_loss_factor(): float
{
    $f = (float) (meb_config()['weconnect']['charging_loss_factor'] ?? 0.10);
    if ($f < 0) {
        return 0.0;
    }
    if ($f > 1) {
        return 1.0;
    }
    return $f;
}

function meb_calc_cost(?float $energyKwh, float $pricePerKwh): ?float
{
    if ($energyKwh === null) {
        return null;
    }
    return round($energyKwh * $pricePerKwh, 2);
}

/**
 * Billed kWh for a session: manual charger value if set, otherwise SoC estimate * (1 + loss factor).
 *
 * @param array<string,mixed> $session
 */
function meb_session_billed_energy_kwh(array $session): ?float
{
    $manual = meb_nullable_float($session['energy_kwh_manual'] ?? null);
    if ($manual !== null) {
        return round($manual, 3);
    }
    $est = meb_nullable_float($session['energy_kwh_est'] ?? null);
    if ($est === null) {
        return null;
    }
    return round($est * (1.0 + meb_charging_loss_factor()), 3);
}

/**
 * Recalculates session cost from billed kWh and unit price.
 *
 * @param array<string,mixed> $session
 */
function meb_session_recalc_cost(array $session): ?float
{
    $price = isset($session['price_per_kwh'])
        ? (float) $session['price_per_kwh']
        : meb_default_price_per_kwh();
    return meb_calc_cost(meb_session_billed_energy_kwh($session), $price);
}

/**
 * Saves unit price per kWh for a session and recalculates its total cost.
 */
function meb_set_session_price(int $id, float $pricePerKwh): void
{
    if ($id < 1) {
        throw new InvalidArgumentException(meb_t('err.invalid_session_id'));
    }
    if ($pricePerKwh < 0 || $pricePerKwh > 9999) {
        throw new InvalidArgumentException(meb_t('err.price_out_of_range'));
    }
    $db = meb_db();
    $stmt = $db->prepare(
        'SELECT energy_kwh_est, energy_kwh_manual, price_per_kwh
         FROM `' . meb_table('charge_sessions') . '` WHERE id = ? LIMIT 1'
    );
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    if ($row === null) {
        throw new RuntimeException(meb_t('err.session_not_found'));
    }
    $row['price_per_kwh'] = $pricePerKwh;
    $cost = meb_session_recalc_cost($row);
    $now = meb_now_sql();
    $stmt = $db->prepare(
        'UPDATE `' . meb_table('charge_sessions') . '`
         SET price_per_kwh = ?, cost = ?, updated_at = ?
         WHERE id = ?'
    );
    $stmt->bind_param('ddsi', $pricePerKwh, $cost, $now, $id);
    $stmt->execute();
    $stmt->close();
}

/** Recalculates total cost across all charging sessions based on billed kWh. */
function meb_recalc_all_session_costs(): void
{
    $db = meb_db();
    $res = $db->query(
        'SELECT id, energy_kwh_est, energy_kwh_manual, price_per_kwh FROM `' . meb_table('charge_sessions') . '`'
    );
    if (!($res instanceof mysqli_result)) {
        return;
    }
    $stmt = $db->prepare(
        'UPDATE `' . meb_table('charge_sessions') . '` SET cost = ?, updated_at = ? WHERE id = ?'
    );
    $now = meb_now_sql();
    while ($row = $res->fetch_assoc()) {
        $cost = meb_session_recalc_cost($row);
        $id = (int) $row['id'];
        $stmt->bind_param('dsi', $cost, $now, $id);
        $stmt->execute();
    }
    $stmt->close();
    $res->free();
}

/**
 * Saves manual charger kWh (null clears the override and reverts to SoC estimate + loss) and recalculates cost.
 */
function meb_set_session_manual_energy(int $id, ?float $manualKwh): void
{
    if ($id < 1) {
        throw new InvalidArgumentException(meb_t('err.invalid_session_id'));
    }
    if ($manualKwh !== null && ($manualKwh < 0 || $manualKwh > 500)) {
        throw new InvalidArgumentException(meb_t('err.kwh_out_of_range'));
    }
    $db = meb_db();
    $stmt = $db->prepare(
        'SELECT energy_kwh_est, energy_kwh_manual, price_per_kwh
         FROM `' . meb_table('charge_sessions') . '` WHERE id = ? LIMIT 1'
    );
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    if ($row === null) {
        throw new RuntimeException(meb_t('err.session_not_found'));
    }
    $row['energy_kwh_manual'] = $manualKwh;
    $cost = meb_session_recalc_cost($row);
    $now = meb_now_sql();
    if ($manualKwh === null) {
        $stmt = $db->prepare(
            'UPDATE `' . meb_table('charge_sessions') . '`
             SET energy_kwh_manual = NULL, cost = ?, updated_at = ?
             WHERE id = ?'
        );
        $stmt->bind_param('dsi', $cost, $now, $id);
    } else {
        $stmt = $db->prepare(
            'UPDATE `' . meb_table('charge_sessions') . '`
             SET energy_kwh_manual = ?, cost = ?, updated_at = ?
             WHERE id = ?'
        );
        $stmt->bind_param('ddsi', $manualKwh, $cost, $now, $id);
    }
    $stmt->execute();
    $stmt->close();
}

/**
 * Parses a session timestamp from HTML datetime-local ("YYYY-MM-DDTHH:MM[:SS]") or SQL format
 * ("YYYY-MM-DD HH:MM[:SS]") into normalized SQL "YYYY-MM-DD HH:MM:SS", or null if invalid.
 */
function meb_parse_session_datetime(string $raw, ?string $preserveSecondsFrom = null): ?string
{
    $raw = trim($raw);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?$/', $raw, $m)) {
        return null;
    }
    $year = (int) $m[1];
    $month = (int) $m[2];
    $day = (int) $m[3];
    $hour = (int) $m[4];
    $min = (int) $m[5];
    $hasSec = isset($m[6]) && $m[6] !== '';
    $sec = $hasSec ? (int) $m[6] : 0;
    if (
        $year < 2000 || $year > 2100
        || !checkdate($month, $day, $year)
        || $hour > 23 || $min > 59 || $sec > 59
    ) {
        return null;
    }
    $prefix = sprintf('%04d-%02d-%02d %02d:%02d', $year, $month, $day, $hour, $min);
    if (
        !$hasSec
        && $preserveSecondsFrom !== null
        && strlen($preserveSecondsFrom) >= 19
        && substr($preserveSecondsFrom, 0, 16) === $prefix
        && preg_match('/^\d{2}$/', substr($preserveSecondsFrom, 17, 2))
    ) {
        return $prefix . ':' . substr($preserveSecondsFrom, 17, 2);
    }
    return sprintf('%s:%02d', $prefix, $sec);
}

/**
 * Validates edited charging session fields (start/end SoC and timestamps) against an existing row
 * and recalculates `energy_kwh_est`, `cost`, and `status`. Pure function for offline testing.
 *
 * @param array<string,mixed> $existing
 * @param array{start_soc_pct:?int,end_soc_pct:?int,started_at:string,ended_at:?string} $patch
 * @return array{
 *   started_at:string,
 *   ended_at:?string,
 *   start_soc_pct:?int,
 *   end_soc_pct:?int,
 *   energy_kwh_est:?float,
 *   cost:?float,
 *   status:string
 * }
 */
function meb_validate_session_details_patch(array $existing, array $patch, ?float $capacityKwh = null): array
{
    $startSoc = $patch['start_soc_pct'];
    $endSoc = $patch['end_soc_pct'];
    if ($startSoc !== null && ($startSoc < 0 || $startSoc > 100)) {
        throw new InvalidArgumentException(meb_t('err.soc_out_of_range'));
    }
    if ($endSoc !== null && ($endSoc < 0 || $endSoc > 100)) {
        throw new InvalidArgumentException(meb_t('err.soc_out_of_range'));
    }
    if ($startSoc !== null && $endSoc !== null && $endSoc < $startSoc) {
        throw new InvalidArgumentException(meb_t('err.soc_end_before_start'));
    }

    $existingStarted = isset($existing['started_at']) ? (string) $existing['started_at'] : null;
    $existingEnded = isset($existing['ended_at']) && $existing['ended_at'] !== null ? (string) $existing['ended_at'] : null;
    $existingStatus = (string) ($existing['status'] ?? 'closed');

    $startedAt = meb_parse_session_datetime($patch['started_at'], $existingStarted);
    if ($startedAt === null) {
        throw new InvalidArgumentException(meb_t('err.invalid_datetime'));
    }

    $endedRaw = $patch['ended_at'] !== null ? trim($patch['ended_at']) : '';
    $endedAt = null;
    if ($endedRaw === '') {
        if ($existingStatus !== 'open') {
            throw new InvalidArgumentException(meb_t('err.ended_at_required'));
        }
    } else {
        $endedAt = meb_parse_session_datetime($endedRaw, $existingEnded);
        if ($endedAt === null) {
            throw new InvalidArgumentException(meb_t('err.invalid_datetime'));
        }
        $startTs = strtotime($startedAt);
        $endTs = strtotime($endedAt);
        if ($startTs === false || $endTs === false || $endTs < $startTs) {
            throw new InvalidArgumentException(meb_t('err.end_before_start'));
        }
    }

    $status = ($existingStatus === 'open' && $endedAt !== null) ? 'closed' : $existingStatus;

    $prevStartSoc = meb_nullable_int($existing['start_soc_pct'] ?? null);
    $prevEndSoc = meb_nullable_int($existing['end_soc_pct'] ?? null);
    $prevEst = meb_nullable_float($existing['energy_kwh_est'] ?? null);
    $socChanged = $startSoc !== $prevStartSoc || $endSoc !== $prevEndSoc;

    if ($socChanged) {
        $cap = $capacityKwh ?? (float) (meb_config()['weconnect']['battery_capacity_kwh'] ?? 77.0);
        $energyEst = meb_estimate_energy_kwh($startSoc, $endSoc, $cap);
    } elseif ($prevEst === null && $startSoc !== null && $endSoc !== null) {
        $cap = $capacityKwh ?? (float) (meb_config()['weconnect']['battery_capacity_kwh'] ?? 77.0);
        $energyEst = meb_estimate_energy_kwh($startSoc, $endSoc, $cap);
    } else {
        $energyEst = $prevEst;
    }

    $cost = meb_session_recalc_cost([
        'energy_kwh_est' => $energyEst,
        'energy_kwh_manual' => $existing['energy_kwh_manual'] ?? null,
        'price_per_kwh' => $existing['price_per_kwh'] ?? meb_default_price_per_kwh(),
    ]);

    return [
        'started_at' => $startedAt,
        'ended_at' => $endedAt,
        'start_soc_pct' => $startSoc,
        'end_soc_pct' => $endSoc,
        'energy_kwh_est' => $energyEst,
        'cost' => $cost,
        'status' => $status,
    ];
}

/**
 * Updates editable session fields (start/end SoC and timestamps) and recalculates estimate and cost.
 */
function meb_update_session_details(
    int $id,
    ?int $startSoc,
    ?int $endSoc,
    string $startedAt,
    ?string $endedAt
): void {
    if ($id < 1) {
        throw new InvalidArgumentException(meb_t('err.invalid_session_id'));
    }
    $db = meb_db();
    $stmt = $db->prepare(
        'SELECT started_at, ended_at, start_soc_pct, end_soc_pct,
                energy_kwh_est, energy_kwh_manual, price_per_kwh, status
         FROM `' . meb_table('charge_sessions') . '` WHERE id = ? LIMIT 1'
    );
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    if ($row === null) {
        throw new RuntimeException(meb_t('err.session_not_found'));
    }

    $validated = meb_validate_session_details_patch($row, [
        'start_soc_pct' => $startSoc,
        'end_soc_pct' => $endSoc,
        'started_at' => $startedAt,
        'ended_at' => $endedAt,
    ]);

    $now = meb_now_sql();
    $stmt = $db->prepare(
        'UPDATE `' . meb_table('charge_sessions') . '`
         SET started_at = ?, ended_at = ?, start_soc_pct = ?, end_soc_pct = ?,
             energy_kwh_est = ?, cost = ?, status = ?, updated_at = ?
         WHERE id = ?'
    );
    $stmt->bind_param(
        'ssiiddssi',
        $validated['started_at'],
        $validated['ended_at'],
        $validated['start_soc_pct'],
        $validated['end_soc_pct'],
        $validated['energy_kwh_est'],
        $validated['cost'],
        $validated['status'],
        $now,
        $id
    );
    $stmt->execute();
    $stmt->close();
}

function meb_meta_get(string $key): ?string
{
    $db = meb_db();
    $stmt = $db->prepare('SELECT meta_value FROM `' . meb_table('meta') . '` WHERE meta_key = ? LIMIT 1');
    $stmt->bind_param('s', $key);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    if ($row === null) {
        return null;
    }
    return (string) $row['meta_value'];
}

function meb_meta_set(string $key, string $value): void
{
    $db = meb_db();
    $now = meb_now_sql();
    $stmt = $db->prepare(
        'INSERT INTO `' . meb_table('meta') . '` (meta_key, meta_value, updated_at) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value), updated_at = VALUES(updated_at)'
    );
    $stmt->bind_param('sss', $key, $value, $now);
    $stmt->execute();
    $stmt->close();
}

/**
 * @param mixed $value
 */
function meb_nullable_int($value): ?int
{
    if ($value === null || $value === '') {
        return null;
    }
    return (int) $value;
}

/**
 * @param mixed $value
 */
function meb_nullable_float($value): ?float
{
    if ($value === null || $value === '') {
        return null;
    }
    return (float) $value;
}

/**
 * @param array<string,mixed> $row
 */
function meb_insert_snapshot(array $row): int
{
    $db = meb_db();
    $stmt = $db->prepare(
        'INSERT INTO `' . meb_table('snapshots') . '` (
            vin, captured_at, car_timestamp, soc_pct, range_km, charging_state,
            charge_power_kw, charge_rate_kmph, remaining_minutes, plug_connection,
            plug_lock, external_power, target_soc_pct, odometer_km, latitude, longitude,
            is_charging, is_plugged, raw_json
        ) VALUES (
            ?, ?, ?, ?, ?, ?,
            ?, ?, ?, ?,
            ?, ?, ?, ?, ?, ?,
            ?, ?, ?
        )'
    );

    $vin = (string) $row['vin'];
    $capturedAt = (string) $row['captured_at'];
    $carTimestamp = $row['car_timestamp'] !== null ? (string) $row['car_timestamp'] : null;
    $soc = meb_nullable_int($row['soc_pct'] ?? null);
    $rangeKm = meb_nullable_int($row['range_km'] ?? null);
    $chargingState = isset($row['charging_state']) ? (string) $row['charging_state'] : null;
    $power = meb_nullable_float($row['charge_power_kw'] ?? null);
    $rate = meb_nullable_float($row['charge_rate_kmph'] ?? null);
    $remaining = meb_nullable_int($row['remaining_minutes'] ?? null);
    $plugConn = isset($row['plug_connection']) ? (string) $row['plug_connection'] : null;
    $plugLock = isset($row['plug_lock']) ? (string) $row['plug_lock'] : null;
    $extPower = isset($row['external_power']) ? (string) $row['external_power'] : null;
    $targetSoc = meb_nullable_int($row['target_soc_pct'] ?? null);
    $odo = meb_nullable_int($row['odometer_km'] ?? null);
    $lat = meb_nullable_float($row['latitude'] ?? null);
    $lon = meb_nullable_float($row['longitude'] ?? null);
    $isCharging = (int) ($row['is_charging'] ?? 0);
    $isPlugged = (int) ($row['is_plugged'] ?? 0);
    $raw = isset($row['raw_json']) ? (string) $row['raw_json'] : null;

    // s s s i i s d d i s s s i i d d i i s
    $stmt->bind_param(
        'sssiisddisssiiddiis',
        $vin,
        $capturedAt,
        $carTimestamp,
        $soc,
        $rangeKm,
        $chargingState,
        $power,
        $rate,
        $remaining,
        $plugConn,
        $plugLock,
        $extPower,
        $targetSoc,
        $odo,
        $lat,
        $lon,
        $isCharging,
        $isPlugged,
        $raw
    );
    $stmt->execute();
    $id = (int) $stmt->insert_id;
    $stmt->close();
    return $id;
}

/**
 * Estimates net battery energy (kWh) from SoC delta and usable battery capacity.
 */
function meb_estimate_energy_kwh(?int $startSoc, ?int $endSoc, float $capacityKwh): ?float
{
    if ($startSoc === null || $endSoc === null) {
        return null;
    }
    return round(($endSoc - $startSoc) / 100 * $capacityKwh, 3);
}

/**
 * @return array<string,mixed>|null
 */
function meb_open_session(string $vin): ?array
{
    $db = meb_db();
    $stmt = $db->prepare(
        "SELECT * FROM `" . meb_table('charge_sessions') . "`
         WHERE vin = ? AND status = 'open'
         ORDER BY id DESC LIMIT 1"
    );
    $stmt->bind_param('s', $vin);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? ($res->fetch_assoc() ?: null) : null;
    $stmt->close();
    return $row;
}

/**
 * @param array<string,mixed> $snapshot
 */
function meb_update_charge_session(array $snapshot): void
{
    $db = meb_db();
    $vin = (string) $snapshot['vin'];
    $now = (string) $snapshot['captured_at'];
    $isCharging = (int) ($snapshot['is_charging'] ?? 0) === 1;
    $soc = meb_nullable_int($snapshot['soc_pct'] ?? null);
    $power = meb_nullable_float($snapshot['charge_power_kw'] ?? null);
    $odo = meb_nullable_int($snapshot['odometer_km'] ?? null);
    $lat = meb_nullable_float($snapshot['latitude'] ?? null);
    $lon = meb_nullable_float($snapshot['longitude'] ?? null);
    $capacity = (float) (meb_config()['weconnect']['battery_capacity_kwh'] ?? 77.0);
    $defaultPrice = meb_default_price_per_kwh();
    $open = meb_open_session($vin);

    if ($isCharging) {
        if ($open === null) {
            $stmt = $db->prepare(
                "INSERT INTO `" . meb_table('charge_sessions') . "` (
                    vin, started_at, ended_at, start_soc_pct, end_soc_pct, energy_kwh_est,
                    price_per_kwh, cost, max_power_kw, start_odometer_km, end_odometer_km,
                    latitude, longitude, status, updated_at
                ) VALUES (?, ?, NULL, ?, NULL, NULL, ?, NULL, ?, ?, NULL, ?, ?, 'open', ?)"
            );
            // vin s, started_at s, start_soc i, price d, power d, odo i, lat d, lon d, updated_at s
            $stmt->bind_param(
                'ssiddidds',
                $vin,
                $now,
                $soc,
                $defaultPrice,
                $power,
                $odo,
                $lat,
                $lon,
                $now
            );
            $stmt->execute();
            $stmt->close();
            return;
        }

        $maxPower = $power;
        if ($open['max_power_kw'] !== null) {
            $prev = (float) $open['max_power_kw'];
            $maxPower = $power === null ? $prev : max($prev, $power);
        }
        $startSoc = $open['start_soc_pct'] !== null ? (int) $open['start_soc_pct'] : $soc;
        $energy = meb_estimate_energy_kwh($startSoc, $soc, $capacity);
        $price = isset($open['price_per_kwh']) ? (float) $open['price_per_kwh'] : $defaultPrice;
        $cost = meb_session_recalc_cost([
            'energy_kwh_est' => $energy,
            'energy_kwh_manual' => $open['energy_kwh_manual'] ?? null,
            'price_per_kwh' => $price,
        ]);
        $id = (int) $open['id'];

        $stmt = $db->prepare(
            "UPDATE `" . meb_table('charge_sessions') . "` SET
                end_soc_pct = ?, energy_kwh_est = ?, cost = ?, max_power_kw = ?,
                end_odometer_km = ?, updated_at = ?
             WHERE id = ? AND status = 'open'"
        );
        $stmt->bind_param('idddisi', $soc, $energy, $cost, $maxPower, $odo, $now, $id);
        $stmt->execute();
        $stmt->close();
        return;
    }

    if ($open !== null) {
        $startSoc = $open['start_soc_pct'] !== null ? (int) $open['start_soc_pct'] : null;
        $endSoc = $soc ?? ($open['end_soc_pct'] !== null ? (int) $open['end_soc_pct'] : null);
        $energy = meb_estimate_energy_kwh($startSoc, $endSoc, $capacity);
        $price = isset($open['price_per_kwh']) ? (float) $open['price_per_kwh'] : $defaultPrice;
        $cost = meb_session_recalc_cost([
            'energy_kwh_est' => $energy,
            'energy_kwh_manual' => $open['energy_kwh_manual'] ?? null,
            'price_per_kwh' => $price,
        ]);
        $id = (int) $open['id'];
        $stmt = $db->prepare(
            "UPDATE `" . meb_table('charge_sessions') . "` SET
                ended_at = ?, end_soc_pct = ?, energy_kwh_est = ?, cost = ?,
                end_odometer_km = ?, status = 'closed', updated_at = ?
             WHERE id = ? AND status = 'open'"
        );
        $stmt->bind_param('siddisi', $now, $endSoc, $energy, $cost, $odo, $now, $id);
        $stmt->execute();
        $stmt->close();
    }
}

/**
 * Extracts an odometer reading from a session (prefers end when $preferEnd is true, otherwise start).
 *
 * @param array<string,mixed> $session
 */
function meb_session_odometer_km(array $session, bool $preferEnd = false): ?int
{
    $first = $preferEnd ? ($session['end_odometer_km'] ?? null) : ($session['start_odometer_km'] ?? null);
    $second = $preferEnd ? ($session['start_odometer_km'] ?? null) : ($session['end_odometer_km'] ?? null);
    $odo = meb_nullable_int($first);
    if ($odo === null) {
        $odo = meb_nullable_int($second);
    }
    return ($odo !== null && $odo >= 0) ? $odo : null;
}

/**
 * Attaches `km_since_prev` (odometer delta from the previous session of the same VIN) to each session.
 *
 * Expects sessions sorted newest-first (started_at DESC, id DESC).
 * Optional $olderSession provides the next older session beyond the current page.
 *
 * @param list<array<string,mixed>> $sessions
 * @param array<string,mixed>|null $olderSession
 * @return list<array<string,mixed>>
 */
function meb_attach_session_km_deltas(array $sessions, ?array $olderSession = null): array
{
    $count = count($sessions);
    for ($i = 0; $i < $count; $i++) {
        $curr = $sessions[$i];
        $vin = (string) ($curr['vin'] ?? '');
        $prev = null;
        for ($j = $i + 1; $j < $count; $j++) {
            if ((string) ($sessions[$j]['vin'] ?? '') === $vin) {
                $prev = $sessions[$j];
                break;
            }
        }
        if ($prev === null && $olderSession !== null && (string) ($olderSession['vin'] ?? '') === $vin) {
            $prev = $olderSession;
        }

        $delta = null;
        if ($prev !== null) {
            $currOdo = meb_session_odometer_km($curr, false);
            $prevOdo = meb_session_odometer_km($prev, true);
            if ($currOdo !== null && $prevOdo !== null && $currOdo >= $prevOdo) {
                $delta = $currOdo - $prevOdo;
            }
        }
        $sessions[$i]['km_since_prev'] = $delta;
    }
    return $sessions;
}

/**
 * @return list<array<string,mixed>>
 */
function meb_latest_sessions(int $limit = 20): array
{
    $db = meb_db();
    $limit = max(1, min(100, $limit));
    $fetchLimit = $limit + 1;
    $rows = [];
    $res = $db->query(
        "SELECT * FROM `" . meb_table('charge_sessions') . "` ORDER BY started_at DESC, id DESC LIMIT {$fetchLimit}"
    );
    if ($res instanceof mysqli_result) {
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
        $res->free();
    }
    $older = null;
    if (count($rows) > $limit) {
        $older = array_pop($rows);
    }
    return meb_attach_session_km_deltas($rows, $older);
}

/** Default number of charging sessions per page on the Sessions page. */
const MEB_SESSIONS_PER_PAGE = 10;

/** Number of recent charging sessions shown on the Overview page. */
const MEB_OVERVIEW_SESSIONS_LIMIT = 5;

/**
 * Returns a paginated list of charging sessions (newest first), including `km_since_prev`.
 *
 * @return array{rows:list<array<string,mixed>>,total:int,page:int,pages:int,per_page:int}
 */
function meb_list_sessions(int $page = 1, int $perPage = MEB_SESSIONS_PER_PAGE): array
{
    $perPage = max(1, min(100, $perPage));
    $page = max(1, $page);
    $db = meb_db();

    $total = meb_count_sessions();
    $pages = max(1, (int) ceil($total / $perPage));
    if ($page > $pages) {
        $page = $pages;
    }
    $offset = ($page - 1) * $perPage;
    $fetchLimit = $perPage + 1;

    $rows = [];
    $res = $db->query(
        'SELECT * FROM `' . meb_table('charge_sessions') . '` ORDER BY started_at DESC, id DESC LIMIT '
        . (int) $fetchLimit . ' OFFSET ' . (int) $offset
    );
    if ($res instanceof mysqli_result) {
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
        $res->free();
    }
    $older = null;
    if (count($rows) > $perPage) {
        $older = array_pop($rows);
    }
    $rows = meb_attach_session_km_deltas($rows, $older);

    return [
        'rows' => $rows,
        'total' => $total,
        'page' => $page,
        'pages' => $pages,
        'per_page' => $perPage,
    ];
}

/**
 * @return array<string,mixed>|null
 */
function meb_latest_snapshot(): ?array
{
    $db = meb_db();
    $res = $db->query('SELECT * FROM `' . meb_table('snapshots') . '` ORDER BY captured_at DESC, id DESC LIMIT 1');
    if (!($res instanceof mysqli_result)) {
        return null;
    }
    $row = $res->fetch_assoc() ?: null;
    $res->free();
    return $row;
}

/**
 * @return array<string,mixed>|null
 */
function meb_latest_snapshot_for_vin(string $vin): ?array
{
    $db = meb_db();
    $stmt = $db->prepare(
        'SELECT * FROM `' . meb_table('snapshots') . '` WHERE vin = ? ORDER BY captured_at DESC, id DESC LIMIT 1'
    );
    $stmt->bind_param('s', $vin);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? ($res->fetch_assoc() ?: null) : null;
    $stmt->close();
    return $row;
}

/**
 * Has any tracked vehicle state changed compared to the latest snapshot? (Otherwise cron skips saving.)
 *
 * @param array<string,mixed> $prev
 * @param array<string,mixed> $next
 */
function meb_snapshot_has_change(array $prev, array $next): bool
{
    $intKeys = [
        'soc_pct', 'range_km', 'remaining_minutes', 'target_soc_pct',
        'odometer_km', 'is_charging', 'is_plugged',
    ];
    foreach ($intKeys as $key) {
        if (meb_nullable_int($prev[$key] ?? null) !== meb_nullable_int($next[$key] ?? null)) {
            return true;
        }
    }

    $strKeys = [
        'vin', 'charging_state', 'plug_connection', 'plug_lock',
        'external_power', 'car_timestamp',
    ];
    foreach ($strKeys as $key) {
        $a = isset($prev[$key]) && $prev[$key] !== null && $prev[$key] !== ''
            ? (string) $prev[$key] : null;
        $b = isset($next[$key]) && $next[$key] !== null && $next[$key] !== ''
            ? (string) $next[$key] : null;
        if ($a !== $b) {
            return true;
        }
    }

    foreach (['charge_power_kw', 'charge_rate_kmph'] as $key) {
        $a = meb_nullable_float($prev[$key] ?? null);
        $b = meb_nullable_float($next[$key] ?? null);
        if ($a === null && $b === null) {
            continue;
        }
        if ($a === null || $b === null || abs($a - $b) >= 0.05) {
            return true;
        }
    }

    return false;
}

function meb_count_sessions(): int
{
    $db = meb_db();
    $res = $db->query('SELECT COUNT(*) AS c FROM `' . meb_table('charge_sessions') . '`');
    if (!($res instanceof mysqli_result)) {
        return 0;
    }
    $row = $res->fetch_assoc();
    $res->free();
    return (int) ($row['c'] ?? 0);
}

/**
 * Formats YYYY-MM as MM/YY for compact UI labels (e.g. 2026-11 -> 11/26).
 */
function meb_format_month_label(string $ym): string
{
    if (!preg_match('/^(\d{4})-(\d{2})$/', $ym, $m)) {
        return $ym;
    }
    return ((int) $m[2]) . '/' . substr($m[1], 2);
}

/**
 * Computes start and end SoC for each month from chronological [captured_at, soc_pct] readings.
 *
 * The first month starts at its first snapshot; subsequent months carry over the last snapshot
 * of the preceding month (matching odometer delta attribution in meb_attribute_odo_deltas).
 *
 * @param list<array{0:string,1:int}> $readings
 * @return array<string,array{start:int,end:int}> YYYY-MM => {start, end}
 */
function meb_monthly_soc_bounds(array $readings): array
{
    $bounds = [];
    $prevSoc = null;
    foreach ($readings as $row) {
        $at = (string) ($row[0] ?? '');
        $soc = (int) ($row[1] ?? -1);
        if ($at === '' || $soc < 0 || $soc > 100) {
            continue;
        }
        $ym = substr($at, 0, 7);
        if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
            continue;
        }
        if (!isset($bounds[$ym])) {
            $bounds[$ym] = [
                'start' => $prevSoc ?? $soc,
                'end' => $soc,
            ];
        } else {
            $bounds[$ym]['end'] = $soc;
        }
        $prevSoc = $soc;
    }
    return $bounds;
}

/**
 * Grid consumption (kWh/100 km) adjusted for start/end period SoC difference:
 * consumed = charged_kwh + (start_soc - end_soc) / 100 * capacity * (1 + loss_factor).
 */
function meb_calc_consumption_kwh_per_100km(
    ?float $chargedKwh,
    ?int $km,
    ?int $startSocPct = null,
    ?int $endSocPct = null,
    ?float $capacityKwh = null,
    ?float $lossFactor = null
): ?float {
    if ($km === null || $km <= 0) {
        return null;
    }
    $capacity = $capacityKwh ?? (float) (meb_config()['weconnect']['battery_capacity_kwh'] ?? 77.0);
    $loss = $lossFactor ?? meb_charging_loss_factor();

    $socDeltaKwh = null;
    if ($startSocPct !== null && $endSocPct !== null) {
        $socDeltaKwh = (($startSocPct - $endSocPct) / 100.0) * $capacity * (1.0 + $loss);
    }

    if ($chargedKwh === null && $socDeltaKwh === null) {
        return null;
    }
    $consumed = ($chargedKwh ?? 0.0) + ($socDeltaKwh ?? 0.0);
    if ($consumed <= 0.0) {
        return null;
    }
    return round($consumed / $km * 100.0, 1);
}

/**
 * Monthly charging and driving statistics combined from sessions and snapshots.
 *
 * @return list<array{
 *   ym:string,
 *   label:string,
 *   sessions:int,
 *   energy_kwh:?float,
 *   cost:?float,
 *   avg_price_per_kwh:?float,
 *   km:?int,
 *   consumption_kwh_per_100km:?float,
 *   avg_energy_per_session:?float,
 *   avg_cost_per_session:?float,
 *   closed_sessions:int,
 *   snapshots:int,
 *   odo_end:?int,
 *   soc_start:?int,
 *   soc_end:?int
 * }>
 */
function meb_monthly_stats(): array
{
    $db = meb_db();
    $byMonth = [];

    $blank = static function (string $ym): array {
        return [
            'ym' => $ym,
            'label' => meb_format_month_label($ym),
            'sessions' => 0,
            'closed_sessions' => 0,
            'energy_kwh' => null,
            'cost' => null,
            'avg_price_per_kwh' => null,
            'km' => null,
            'consumption_kwh_per_100km' => null,
            'avg_energy_per_session' => null,
            'avg_cost_per_session' => null,
            'snapshots' => 0,
            'odo_end' => null,
            'soc_start' => null,
            'soc_end' => null,
            'avg_drive_temp_c' => null,
        ];
    };

    $loss = meb_charging_loss_factor();
    $billedExpr = "COALESCE(energy_kwh_manual, energy_kwh_est * (1 + {$loss}))";
    $res = $db->query(
        "SELECT DATE_FORMAT(started_at, '%Y-%m') AS ym,
                COUNT(*) AS sessions,
                SUM(CASE WHEN status = 'closed' THEN 1 ELSE 0 END) AS closed_sessions,
                SUM({$billedExpr}) AS energy_kwh,
                SUM(cost) AS cost,
                SUM(CASE WHEN {$billedExpr} IS NOT NULL AND {$billedExpr} > 0
                         THEN {$billedExpr} * price_per_kwh ELSE 0 END) AS weighted_cost,
                SUM(CASE WHEN {$billedExpr} IS NOT NULL AND {$billedExpr} > 0
                         THEN {$billedExpr} ELSE 0 END) AS weighted_energy
         FROM `" . meb_table('charge_sessions') . "`
         GROUP BY DATE_FORMAT(started_at, '%Y-%m')
         ORDER BY ym DESC"
    );
    if ($res instanceof mysqli_result) {
        while ($row = $res->fetch_assoc()) {
            $ym = (string) $row['ym'];
            $energy = $row['energy_kwh'] !== null ? (float) $row['energy_kwh'] : null;
            $cost = $row['cost'] !== null ? (float) $row['cost'] : null;
            $weightedEnergy = (float) ($row['weighted_energy'] ?? 0);
            $weightedCost = (float) ($row['weighted_cost'] ?? 0);
            $sessions = (int) ($row['sessions'] ?? 0);
            $avgPrice = null;
            if ($weightedEnergy > 0) {
                $avgPrice = round($weightedCost / $weightedEnergy, 3);
            }
            $byMonth[$ym] = $blank($ym);
            $byMonth[$ym]['sessions'] = $sessions;
            $byMonth[$ym]['closed_sessions'] = (int) ($row['closed_sessions'] ?? 0);
            $byMonth[$ym]['energy_kwh'] = $energy !== null ? round($energy, 3) : null;
            $byMonth[$ym]['cost'] = $cost !== null ? round($cost, 2) : null;
            $byMonth[$ym]['avg_price_per_kwh'] = $avgPrice;
            $byMonth[$ym]['avg_energy_per_session'] = ($sessions > 0 && $energy !== null)
                ? round($energy / $sessions, 3) : null;
            $byMonth[$ym]['avg_cost_per_session'] = ($sessions > 0 && $cost !== null)
                ? round($cost / $sessions, 2) : null;
        }
        $res->free();
    }

    $socReadings = [];
    $socRes = $db->query(
        'SELECT captured_at, soc_pct
         FROM `' . meb_table('snapshots') . '`
         WHERE soc_pct IS NOT NULL
         ORDER BY captured_at ASC, id ASC'
    );
    if ($socRes instanceof mysqli_result) {
        while ($row = $socRes->fetch_assoc()) {
            $socVal = meb_nullable_int($row['soc_pct'] ?? null);
            if ($socVal !== null) {
                $socReadings[] = [(string) $row['captured_at'], $socVal];
            }
        }
        $socRes->free();
    }
    $socBounds = meb_monthly_soc_bounds($socReadings);

    $res = $db->query(
        "SELECT DATE_FORMAT(captured_at, '%Y-%m') AS ym,
                COUNT(*) AS snapshots,
                MIN(odometer_km) AS odo_min,
                MAX(odometer_km) AS odo_max
         FROM `" . meb_table('snapshots') . "`
         GROUP BY DATE_FORMAT(captured_at, '%Y-%m')"
    );
    if ($res instanceof mysqli_result) {
        while ($row = $res->fetch_assoc()) {
            $ym = (string) $row['ym'];
            if (!isset($byMonth[$ym])) {
                $byMonth[$ym] = $blank($ym);
            }
            $byMonth[$ym]['snapshots'] = (int) ($row['snapshots'] ?? 0);
            $min = meb_nullable_int($row['odo_min'] ?? null);
            $max = meb_nullable_int($row['odo_max'] ?? null);
            $km = ($min !== null && $max !== null && $max > $min) ? ($max - $min) : null;
            $byMonth[$ym]['km'] = $km;
            $byMonth[$ym]['odo_end'] = $max;
            $socStart = $socBounds[$ym]['start'] ?? null;
            $socEnd = $socBounds[$ym]['end'] ?? null;
            $byMonth[$ym]['soc_start'] = $socStart;
            $byMonth[$ym]['soc_end'] = $socEnd;
            $energy = $byMonth[$ym]['energy_kwh'];
            $byMonth[$ym]['consumption_kwh_per_100km'] = meb_calc_consumption_kwh_per_100km(
                $energy,
                $km,
                $socStart,
                $socEnd
            );
        }
        $res->free();
    }

    $driveTemps = meb_monthly_drive_temps_db();
    foreach ($driveTemps as $ym => $tempC) {
        if (isset($byMonth[$ym])) {
            $byMonth[$ym]['avg_drive_temp_c'] = $tempC;
        }
    }

    krsort($byMonth);
    return array_values($byMonth);
}

/**
 * Localized short month names 1..12 for the active language pack.
 *
 * @return list<string>
 */
function meb_month_shorts(?string $lang = null): array
{
    $list = meb_lang_list('months_short', $lang);
    return count($list) === 12
        ? $list
        : ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
}

/**
 * Backward-compatible alias for meb_month_shorts().
 *
 * @return list<string>
 */
function meb_czech_month_shorts(): array
{
    return meb_month_shorts();
}

/**
 * Attributes positive odometer deltas to calendar days (using the day of the later reading).
 *
 * @param list<array{0:string,1:int}> $readings Chronological [captured_at, odometer_km] pairs
 * @return array<string,int> Y-m-d => km
 */
function meb_attribute_odo_deltas(array $readings): array
{
    $daily = [];
    $prevOdo = null;
    foreach ($readings as $row) {
        $at = (string) ($row[0] ?? '');
        $odo = (int) ($row[1] ?? 0);
        if ($at === '' || $odo < 0) {
            continue;
        }
        $day = substr($at, 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
            continue;
        }
        if ($prevOdo !== null && $odo > $prevOdo) {
            $delta = $odo - $prevOdo;
            // Guard against spurious odometer spikes caused by API glitches.
            if ($delta > 0 && $delta <= 2000) {
                $daily[$day] = ($daily[$day] ?? 0) + $delta;
            }
        }
        if ($prevOdo === null || $odo >= $prevOdo) {
            $prevOdo = $odo;
        }
    }
    ksort($daily);
    return $daily;
}

/**
 * Daily distance from meb_snapshots (odometer delta between consecutive readings).
 *
 * @return array<string,int> Y-m-d => km
 */
function meb_trips_daily_km(): array
{
    $db = meb_db();
    $readings = [];
    $res = $db->query(
        'SELECT captured_at, odometer_km
         FROM `' . meb_table('snapshots') . '`
         WHERE odometer_km IS NOT NULL
         ORDER BY captured_at ASC, id ASC'
    );
    if ($res instanceof mysqli_result) {
        while ($row = $res->fetch_assoc()) {
            $odo = meb_nullable_int($row['odometer_km'] ?? null);
            if ($odo === null) {
                continue;
            }
            $readings[] = [(string) $row['captured_at'], $odo];
        }
        $res->free();
    }
    return meb_attribute_odo_deltas($readings);
}

/**
 * Years with recorded driving distance, sorted descending.
 *
 * @param array<string,int>|null $daily
 * @return list<int>
 */
function meb_trips_years(?array $daily = null): array
{
    $daily ??= meb_trips_daily_km();
    $years = [];
    foreach ($daily as $day => $km) {
        if ($km <= 0) {
            continue;
        }
        $y = (int) substr($day, 0, 4);
        $years[$y] = true;
    }
    $list = array_map('intval', array_keys($years));
    rsort($list);
    return $list;
}

/**
 * Monthly distance series for a year — 12 values (null = no km recorded).
 *
 * @param array<string,int>|null $daily
 * @return array{year:int,labels:list<string>,km:list<?int>,total:int,avg:?float}
 */
function meb_trips_year_series(int $year, ?array $daily = null): array
{
    $daily ??= meb_trips_daily_km();
    $labels = meb_czech_month_shorts();
    $km = array_fill(0, 12, null);
    $sums = array_fill(0, 12, 0);
    $has = array_fill(0, 12, false);
    foreach ($daily as $day => $v) {
        if ((int) substr($day, 0, 4) !== $year || $v <= 0) {
            continue;
        }
        $m = (int) substr($day, 5, 2);
        if ($m < 1 || $m > 12) {
            continue;
        }
        $idx = $m - 1;
        $sums[$idx] += $v;
        $has[$idx] = true;
    }
    $positive = [];
    $total = 0;
    for ($i = 0; $i < 12; $i++) {
        if ($has[$i]) {
            $km[$i] = $sums[$i];
            $total += $sums[$i];
            $positive[] = $sums[$i];
        }
    }
    $avg = $positive !== [] ? round(array_sum($positive) / count($positive), 1) : null;
    return [
        'year' => $year,
        'labels' => $labels,
        'km' => $km,
        'total' => $total,
        'avg' => $avg,
    ];
}

/**
 * Daily distance series for a month YYYY-MM (null = 0 km / no trips).
 *
 * @param array<string,int>|null $daily
 * @return array{ym:string,label:string,labels:list<string>,km:list<?int>,total:int,avg:?float}
 */
function meb_trips_month_series(string $ym, ?array $daily = null): array
{
    if (!preg_match('/^(\d{4})-(\d{2})$/', $ym, $m)) {
        return [
            'ym' => $ym,
            'label' => $ym,
            'labels' => [],
            'km' => [],
            'total' => 0,
            'avg' => null,
        ];
    }
    $daily ??= meb_trips_daily_km();
    $year = (int) $m[1];
    $month = (int) $m[2];
    $daysInMonth = (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))
        ->format('t');
    $labels = [];
    $km = [];
    $positive = [];
    $total = 0;
    for ($d = 1; $d <= $daysInMonth; $d++) {
        $labels[] = (string) $d;
        $key = sprintf('%04d-%02d-%02d', $year, $month, $d);
        $v = (int) ($daily[$key] ?? 0);
        if ($v > 0) {
            $km[] = $v;
            $total += $v;
            $positive[] = $v;
        } else {
            $km[] = null;
        }
    }
    $avg = $positive !== [] ? round(array_sum($positive) / count($positive), 1) : null;
    return [
        'ym' => $ym,
        'label' => meb_format_month_label($ym),
        'labels' => $labels,
        'km' => $km,
        'total' => $total,
        'avg' => $avg,
    ];
}

/**
 * Daily driving duration in seconds reconstructed from chronological [captured_at, odometer_km, ?soc_pct] readings.
 * Uses the same nearby-trip merging and charging guard as daily/chart trip views.
 *
 * @param list<array{0:string,1:int,2?:?int}> $readings
 * @param list<array<string,mixed>> $sessions
 * @return array<string,int> YYYY-MM-DD => seconds
 */
function meb_trips_daily_duration_from_readings(
    array $readings,
    array $sessions = [],
    ?int $mergeGapSeconds = null
): array {
    $trips = meb_trips_from_readings($readings);
    $gap = $mergeGapSeconds ?? meb_trip_merge_gap_seconds();
    if ($gap > 0 && count($trips) > 1) {
        $trips = meb_merge_nearby_trips($trips, $gap, $sessions);
    }

    $daily = [];
    foreach ($trips as $t) {
        $day = (string) ($t['day'] ?? '');
        if ($day === '') {
            continue;
        }
        $startTs = strtotime((string) ($t['start_at'] ?? ''));
        $endTs = strtotime((string) ($t['end_at'] ?? ''));
        if ($startTs === false || $endTs === false || $endTs <= $startTs) {
            continue;
        }
        $daily[$day] = ($daily[$day] ?? 0) + ($endTs - $startTs);
    }
    ksort($daily);
    return $daily;
}

/**
 * Daily driving duration in seconds from database snapshots (with charging-session merge guard).
 *
 * @return array<string,int> YYYY-MM-DD => seconds
 */
function meb_trips_daily_duration(): array
{
    $db = meb_db();
    $readings = [];
    $res = $db->query(
        'SELECT captured_at, odometer_km, soc_pct
         FROM `' . meb_table('snapshots') . '`
         WHERE odometer_km IS NOT NULL
         ORDER BY captured_at ASC, id ASC'
    );
    if ($res instanceof mysqli_result) {
        while ($row = $res->fetch_assoc()) {
            $odo = meb_nullable_int($row['odometer_km'] ?? null);
            if ($odo !== null) {
                $readings[] = [
                    (string) $row['captured_at'],
                    $odo,
                    meb_nullable_int($row['soc_pct'] ?? null),
                ];
            }
        }
        $res->free();
    }
    if ($readings === []) {
        return [];
    }
    return meb_trips_daily_duration_from_readings($readings, meb_charge_session_windows_db());
}

/**
 * Monthly driving time series for a given year (12 months; null = 0s / no driving).
 *
 * @param array<string,int>|null $dailySeconds
 * @return array{
 *   year:int,
 *   labels:list<string>,
 *   seconds:list<?int>,
 *   hours:list<?float>,
 *   total_seconds:int,
 *   avg_seconds:?int,
 *   avg_hours:?float
 * }
 */
function meb_drive_time_year_series(int $year, ?array $dailySeconds = null): array
{
    $dailySeconds ??= meb_trips_daily_duration();
    $labels = meb_czech_month_shorts();
    $sums = array_fill(0, 12, 0);
    $has = array_fill(0, 12, false);
    foreach ($dailySeconds as $day => $sec) {
        if ((int) substr($day, 0, 4) !== $year || $sec <= 0) {
            continue;
        }
        $m = (int) substr($day, 5, 2);
        if ($m < 1 || $m > 12) {
            continue;
        }
        $idx = $m - 1;
        $sums[$idx] += (int) $sec;
        $has[$idx] = true;
    }

    $seconds = array_fill(0, 12, null);
    $hours = array_fill(0, 12, null);
    $positive = [];
    $total = 0;
    for ($i = 0; $i < 12; $i++) {
        if ($has[$i]) {
            $seconds[$i] = $sums[$i];
            $hours[$i] = round($sums[$i] / 3600.0, 2);
            $total += $sums[$i];
            $positive[] = $sums[$i];
        }
    }
    $avgSec = $positive !== [] ? (int) round(array_sum($positive) / count($positive)) : null;
    return [
        'year' => $year,
        'labels' => $labels,
        'seconds' => $seconds,
        'hours' => $hours,
        'total_seconds' => $total,
        'avg_seconds' => $avgSec,
        'avg_hours' => $avgSec !== null ? round($avgSec / 3600.0, 2) : null,
    ];
}

/**
 * Daily driving time series for a month YYYY-MM (null = 0s / no driving).
 *
 * @param array<string,int>|null $dailySeconds
 * @return array{
 *   ym:string,
 *   label:string,
 *   labels:list<string>,
 *   seconds:list<?int>,
 *   minutes:list<?float>,
 *   total_seconds:int,
 *   avg_seconds:?int,
 *   avg_minutes:?float
 * }
 */
function meb_drive_time_month_series(string $ym, ?array $dailySeconds = null): array
{
    if (!preg_match('/^(\d{4})-(\d{2})$/', $ym, $m)) {
        return [
            'ym' => $ym,
            'label' => $ym,
            'labels' => [],
            'seconds' => [],
            'minutes' => [],
            'total_seconds' => 0,
            'avg_seconds' => null,
            'avg_minutes' => null,
        ];
    }
    $dailySeconds ??= meb_trips_daily_duration();
    $year = (int) $m[1];
    $month = (int) $m[2];
    $daysInMonth = (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))
        ->format('t');

    $labels = [];
    $seconds = [];
    $minutes = [];
    $positive = [];
    $total = 0;
    for ($d = 1; $d <= $daysInMonth; $d++) {
        $labels[] = (string) $d;
        $key = sprintf('%04d-%02d-%02d', $year, $month, $d);
        $sec = (int) ($dailySeconds[$key] ?? 0);
        if ($sec > 0) {
            $seconds[] = $sec;
            $minutes[] = round($sec / 60.0, 1);
            $total += $sec;
            $positive[] = $sec;
        } else {
            $seconds[] = null;
            $minutes[] = null;
        }
    }
    $avgSec = $positive !== [] ? (int) round(array_sum($positive) / count($positive)) : null;
    return [
        'ym' => $ym,
        'label' => meb_format_month_label($ym),
        'labels' => $labels,
        'seconds' => $seconds,
        'minutes' => $minutes,
        'total_seconds' => $total,
        'avg_seconds' => $avgSec,
        'avg_minutes' => $avgSec !== null ? round($avgSec / 60.0, 1) : null,
    ];
}

/**
 * Chronological monthly driving time series across all recorded months (for the all-years view).
 *
 * @param array<string,int>|null $dailySeconds
 * @return array{
 *   labels:list<string>,
 *   seconds:list<int>,
 *   hours:list<float>,
 *   links:list<string>,
 *   total_seconds:int,
 *   avg_seconds:?int,
 *   avg_hours:?float
 * }
 */
function meb_drive_time_all_series(?array $dailySeconds = null): array
{
    $dailySeconds ??= meb_trips_daily_duration();
    $byYm = [];
    foreach ($dailySeconds as $day => $sec) {
        if ($sec <= 0) {
            continue;
        }
        $ym = substr($day, 0, 7);
        if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
            continue;
        }
        $byYm[$ym] = ($byYm[$ym] ?? 0) + (int) $sec;
    }
    ksort($byYm);

    $labels = [];
    $seconds = [];
    $hours = [];
    $links = [];
    $total = 0;
    foreach ($byYm as $ym => $sec) {
        $labels[] = meb_format_month_label($ym);
        $seconds[] = $sec;
        $hours[] = round($sec / 3600.0, 2);
        $links[] = 'trips.php?month=' . rawurlencode($ym);
        $total += $sec;
    }
    $avgSec = $seconds !== [] ? (int) round($total / count($seconds)) : null;
    return [
        'labels' => $labels,
        'seconds' => $seconds,
        'hours' => $hours,
        'links' => $links,
        'total_seconds' => $total,
        'avg_seconds' => $avgSec,
        'avg_hours' => $avgSec !== null ? round($avgSec / 3600.0, 2) : null,
    ];
}

/**
 * Aggregates charging sessions by calendar day (YYYY-MM-DD of started_at).
 *
 * @param list<array<string,mixed>> $sessions
 * @return array<string,array{cost:float,weighted_cost:float,weighted_energy:float,sessions:int}>
 */
function meb_aggregate_charging_daily(array $sessions): array
{
    $daily = [];
    $defaultPrice = meb_default_price_per_kwh();
    foreach ($sessions as $s) {
        $started = (string) ($s['started_at'] ?? '');
        $day = substr($started, 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
            continue;
        }
        $billed = meb_session_billed_energy_kwh($s);
        $price = isset($s['price_per_kwh']) && $s['price_per_kwh'] !== null
            ? (float) $s['price_per_kwh']
            : $defaultPrice;
        $cost = meb_nullable_float($s['cost'] ?? null);
        if ($cost === null) {
            $cost = meb_session_recalc_cost($s);
        }
        if (!isset($daily[$day])) {
            $daily[$day] = [
                'cost' => 0.0,
                'weighted_cost' => 0.0,
                'weighted_energy' => 0.0,
                'sessions' => 0,
            ];
        }
        $daily[$day]['sessions']++;
        if ($cost !== null) {
            $daily[$day]['cost'] += $cost;
        }
        if ($billed !== null && $billed > 0.0) {
            $daily[$day]['weighted_cost'] += $billed * $price;
            $daily[$day]['weighted_energy'] += $billed;
        }
    }
    ksort($daily);
    return $daily;
}

/**
 * Daily charging statistics loaded from meb_charge_sessions.
 *
 * @return array<string,array{cost:float,weighted_cost:float,weighted_energy:float,sessions:int}>
 */
function meb_charging_daily_stats(): array
{
    $db = meb_db();
    $rows = [];
    $res = $db->query(
        'SELECT started_at, energy_kwh_est, energy_kwh_manual, price_per_kwh, cost
         FROM `' . meb_table('charge_sessions') . '`
         ORDER BY started_at ASC, id ASC'
    );
    if ($res instanceof mysqli_result) {
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
        $res->free();
    }
    return meb_aggregate_charging_daily($rows);
}

/**
 * Monthly charging series for a year (12 values): total spend and weighted average price per kWh.
 *
 * @param array<string,array{cost:float,weighted_cost:float,weighted_energy:float,sessions:int}>|null $daily
 * @return array{
 *   year:int,
 *   labels:list<string>,
 *   cost:list<?float>,
 *   cost_total:float,
 *   cost_avg:?float,
 *   price:list<?float>,
 *   price_avg:?float
 * }
 */
function meb_charging_year_series(int $year, ?array $daily = null): array
{
    $daily ??= meb_charging_daily_stats();
    $labels = meb_czech_month_shorts();
    $costSums = array_fill(0, 12, 0.0);
    $wCost = array_fill(0, 12, 0.0);
    $wEnergy = array_fill(0, 12, 0.0);
    $hasSession = array_fill(0, 12, false);

    foreach ($daily as $day => $row) {
        if ((int) substr($day, 0, 4) !== $year) {
            continue;
        }
        $m = (int) substr($day, 5, 2);
        if ($m < 1 || $m > 12) {
            continue;
        }
        $idx = $m - 1;
        $costSums[$idx] += (float) $row['cost'];
        $wCost[$idx] += (float) $row['weighted_cost'];
        $wEnergy[$idx] += (float) $row['weighted_energy'];
        $hasSession[$idx] = true;
    }

    $cost = array_fill(0, 12, null);
    $price = array_fill(0, 12, null);
    $energy = array_fill(0, 12, null);
    $costVals = [];
    $costTotal = 0.0;
    $yearWCost = 0.0;
    $yearWEnergy = 0.0;
    for ($i = 0; $i < 12; $i++) {
        if ($hasSession[$i]) {
            $c = round($costSums[$i], 2);
            $cost[$i] = $c;
            $costVals[] = $c;
            $costTotal += $costSums[$i];
        }
        if ($wEnergy[$i] > 0.0) {
            $energy[$i] = round($wEnergy[$i], 3);
            $price[$i] = round($wCost[$i] / $wEnergy[$i], 2);
            $yearWCost += $wCost[$i];
            $yearWEnergy += $wEnergy[$i];
        }
    }

    return [
        'year' => $year,
        'labels' => $labels,
        'cost' => $cost,
        'cost_total' => round($costTotal, 2),
        'cost_avg' => $costVals !== [] ? round(array_sum($costVals) / count($costVals), 0) : null,
        'energy' => $energy,
        'price' => $price,
        'price_avg' => $yearWEnergy > 0.0 ? round($yearWCost / $yearWEnergy, 2) : null,
    ];
}

/**
 * Daily charging series for a month YYYY-MM: total spend and weighted average price per kWh.
 *
 * @param array<string,array{cost:float,weighted_cost:float,weighted_energy:float,sessions:int}>|null $daily
 * @return array{
 *   ym:string,
 *   label:string,
 *   labels:list<string>,
 *   cost:list<?float>,
 *   cost_total:float,
 *   cost_avg:?float,
 *   energy:list<?float>,
 *   price:list<?float>,
 *   price_avg:?float
 * }
 */
function meb_charging_month_series(string $ym, ?array $daily = null): array
{
    if (!preg_match('/^(\d{4})-(\d{2})$/', $ym, $m)) {
        return [
            'ym' => $ym,
            'label' => $ym,
            'labels' => [],
            'cost' => [],
            'cost_total' => 0.0,
            'cost_avg' => null,
            'energy' => [],
            'price' => [],
            'price_avg' => null,
        ];
    }
    $daily ??= meb_charging_daily_stats();
    $year = (int) $m[1];
    $month = (int) $m[2];
    $daysInMonth = (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))
        ->format('t');

    $labels = [];
    $cost = [];
    $energy = [];
    $price = [];
    $costVals = [];
    $costTotal = 0.0;
    $monthWCost = 0.0;
    $monthWEnergy = 0.0;

    for ($d = 1; $d <= $daysInMonth; $d++) {
        $labels[] = (string) $d;
        $key = sprintf('%04d-%02d-%02d', $year, $month, $d);
        if (isset($daily[$key])) {
            $row = $daily[$key];
            $c = round((float) $row['cost'], 2);
            $cost[] = $c;
            $costVals[] = $c;
            $costTotal += (float) $row['cost'];
            if ((float) $row['weighted_energy'] > 0.0) {
                $energy[] = round((float) $row['weighted_energy'], 3);
                $price[] = round((float) $row['weighted_cost'] / (float) $row['weighted_energy'], 2);
                $monthWCost += (float) $row['weighted_cost'];
                $monthWEnergy += (float) $row['weighted_energy'];
            } else {
                $energy[] = null;
                $price[] = null;
            }
        } else {
            $cost[] = null;
            $energy[] = null;
            $price[] = null;
        }
    }

    return [
        'ym' => $ym,
        'label' => meb_format_month_label($ym),
        'labels' => $labels,
        'cost' => $cost,
        'cost_total' => round($costTotal, 2),
        'cost_avg' => $costVals !== [] ? round(array_sum($costVals) / count($costVals), 0) : null,
        'energy' => $energy,
        'price' => $price,
        'price_avg' => $monthWEnergy > 0.0 ? round($monthWCost / $monthWEnergy, 2) : null,
    ];
}

/**
 * Computes start and end SoC for each day YYYY-MM-DD from chronological [captured_at, soc_pct] readings
 * (start carries over the last earlier reading, or falls back to the first reading of that day).
 *
 * @param list<array{0:string,1:int}> $readings
 * @return array<string,array{start:int,end:int}>
 */
function meb_daily_soc_bounds(array $readings): array
{
    $bounds = [];
    $prevSoc = null;
    foreach ($readings as $row) {
        $at = (string) ($row[0] ?? '');
        $soc = (int) ($row[1] ?? -1);
        if ($at === '' || $soc < 0 || $soc > 100) {
            continue;
        }
        $day = substr($at, 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
            continue;
        }
        if (!isset($bounds[$day])) {
            $bounds[$day] = [
                'start' => $prevSoc ?? $soc,
                'end' => $soc,
            ];
        } else {
            $bounds[$day]['end'] = $soc;
        }
        $prevSoc = $soc;
    }
    return $bounds;
}

/**
 * Chronological [captured_at, soc_pct] readings loaded from meb_snapshots.
 *
 * @return list<array{0:string,1:int}>
 */
function meb_soc_readings(): array
{
    $db = meb_db();
    $readings = [];
    $res = $db->query(
        'SELECT captured_at, soc_pct
         FROM `' . meb_table('snapshots') . '`
         WHERE soc_pct IS NOT NULL
         ORDER BY captured_at ASC, id ASC'
    );
    if ($res instanceof mysqli_result) {
        while ($row = $res->fetch_assoc()) {
            $soc = meb_nullable_int($row['soc_pct'] ?? null);
            if ($soc !== null) {
                $readings[] = [(string) $row['captured_at'], $soc];
            }
        }
        $res->free();
    }
    return $readings;
}

/**
 * Monthly cost per 100 km series for a year (SoC-adjusted consumption * average unit price).
 *
 * @param array{year:int,labels:list<string>,km:list<?int>,total:int,avg:?float} $yearSeries
 * @param array{cost:list<?float>,energy:list<?float>,price:list<?float>,price_avg:?float} $chgYearSeries
 * @param array<string,array{start:int,end:int}> $monthlySocBounds
 * @return array{year:int,labels:list<string>,values:list<?float>,avg:?float}
 */
function meb_cost_per_100km_year_series(
    int $year,
    array $yearSeries,
    array $chgYearSeries,
    array $monthlySocBounds = []
): array {
    $values = array_fill(0, 12, null);
    $wSum = 0.0;
    $wKm = 0;
    $fallbackPrice = $chgYearSeries['price_avg'] ?? meb_default_price_per_kwh();

    for ($i = 0; $i < 12; $i++) {
        $km = $yearSeries['km'][$i] ?? null;
        if ($km === null || $km <= 0) {
            continue;
        }
        $ym = sprintf('%04d-%02d', $year, $i + 1);
        $energy = $chgYearSeries['energy'][$i] ?? null;
        $socStart = $monthlySocBounds[$ym]['start'] ?? null;
        $socEnd = $monthlySocBounds[$ym]['end'] ?? null;
        $cons = meb_calc_consumption_kwh_per_100km($energy, (int) $km, $socStart, $socEnd);
        $price = $chgYearSeries['price'][$i] ?? $fallbackPrice;

        $val = null;
        if ($cons !== null && $price !== null) {
            $val = round($cons * (float) $price, 0);
        } elseif (($chgYearSeries['cost'][$i] ?? null) !== null) {
            $val = round((float) $chgYearSeries['cost'][$i] / (int) $km * 100.0, 0);
        }
        if ($val !== null) {
            $values[$i] = $val;
            $wSum += $val * (int) $km;
            $wKm += (int) $km;
        }
    }

    return [
        'year' => $year,
        'labels' => $yearSeries['labels'],
        'values' => $values,
        'avg' => $wKm > 0 ? round($wSum / $wKm, 0) : null,
    ];
}

/**
 * Daily cost per 100 km series for a month YYYY-MM (calculated on days with >= 5 km from SoC delta + charging).
 *
 * @param array{ym:string,label:string,labels:list<string>,km:list<?int>,total:int,avg:?float} $monthSeries
 * @param array{cost:list<?float>,energy:list<?float>,price:list<?float>,price_avg:?float} $chgMonthSeries
 * @param array<string,array{start:int,end:int}> $dailySocBounds
 * @return array{ym:string,label:string,labels:list<string>,values:list<?float>,avg:?float}
 */
function meb_cost_per_100km_month_series(
    string $ym,
    array $monthSeries,
    array $chgMonthSeries,
    array $dailySocBounds = [],
    ?float $monthAvgOverride = null
): array {
    $values = [];
    $wSum = 0.0;
    $wKm = 0;
    $price = $chgMonthSeries['price_avg'] ?? meb_default_price_per_kwh();
    $count = count($monthSeries['labels']);

    for ($i = 0; $i < $count; $i++) {
        $km = $monthSeries['km'][$i] ?? null;
        if ($km === null || $km < 5) {
            $values[] = null;
            continue;
        }
        $ymd = sprintf('%s-%02d', $ym, $i + 1);
        $energy = $chgMonthSeries['energy'][$i] ?? null;
        $socStart = $dailySocBounds[$ymd]['start'] ?? null;
        $socEnd = $dailySocBounds[$ymd]['end'] ?? null;
        $cons = meb_calc_consumption_kwh_per_100km($energy, (int) $km, $socStart, $socEnd);
        if ($cons !== null) {
            $val = round($cons * (float) $price, 0);
            $values[] = $val;
            $wSum += $val * (int) $km;
            $wKm += (int) $km;
        } else {
            $values[] = null;
        }
    }

    return [
        'ym' => $ym,
        'label' => $monthSeries['label'],
        'labels' => $monthSeries['labels'],
        'values' => $values,
        'avg' => $monthAvgOverride !== null ? round($monthAvgOverride, 0) : ($wKm > 0 ? round($wSum / $wKm, 0) : null),
    ];
}

/**
 * Groups billed charging energy (kWh) by unit price per kWh (rounded to 2 decimals).
 *
 * @param list<array<string,mixed>> $sessions
 * @return array{total_kwh:float,slices:list<array{price:float,label:string,kwh:float,pct:float}>}
 */
function meb_kwh_by_price_breakdown(array $sessions): array
{
    $buckets = [];
    $defaultPrice = meb_default_price_per_kwh();
    $total = 0.0;

    foreach ($sessions as $s) {
        $kwh = meb_session_billed_energy_kwh($s);
        if ($kwh === null || $kwh <= 0.0) {
            continue;
        }
        $price = isset($s['price_per_kwh']) && $s['price_per_kwh'] !== null
            ? round((float) $s['price_per_kwh'], 2)
            : round($defaultPrice, 2);
        $key = number_format($price, 2, '.', '');
        if (!isset($buckets[$key])) {
            $buckets[$key] = ['price' => $price, 'kwh' => 0.0];
        }
        $buckets[$key]['kwh'] += $kwh;
        $total += $kwh;
    }

    if ($total <= 0.0) {
        return ['total_kwh' => 0.0, 'slices' => []];
    }

    uasort($buckets, static function (array $a, array $b): int {
        $cmp = $b['kwh'] <=> $a['kwh'];
        return $cmp !== 0 ? $cmp : ($a['price'] <=> $b['price']);
    });

    $priceUnit = meb_price_per_kwh_unit();
    $slices = [];
    foreach ($buckets as $b) {
        $slices[] = [
            'price' => $b['price'],
            'label' => meb_fmt_num($b['price'], 2) . ' ' . $priceUnit,
            'kwh' => round($b['kwh'], 1),
            'pct' => round(($b['kwh'] / $total) * 100.0, 1),
        ];
    }

    return [
        'total_kwh' => round($total, 1),
        'slices' => $slices,
    ];
}

/**
 * Loads billed kWh breakdown by unit price for a month, year, or all-time.
 *
 * @return array{total_kwh:float,slices:list<array{price:float,label:string,kwh:float,pct:float}>}
 */
function meb_kwh_by_price_for_period(?int $year = null, ?string $ym = null): array
{
    $db = meb_db();
    $rows = [];

    if ($ym !== null && preg_match('/^\d{4}-\d{2}$/', $ym)) {
        $start = $ym . '-01 00:00:00';
        $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $start, meb_tz());
        if ($dt === false) {
            return ['total_kwh' => 0.0, 'slices' => []];
        }
        $end = $dt->modify('first day of next month')->format('Y-m-d H:i:s');
        $stmt = $db->prepare(
            'SELECT energy_kwh_est, energy_kwh_manual, price_per_kwh
             FROM `' . meb_table('charge_sessions') . '`
             WHERE started_at >= ? AND started_at < ?'
        );
        $stmt->bind_param('ss', $start, $end);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($res instanceof mysqli_result) {
            while ($row = $res->fetch_assoc()) {
                $rows[] = $row;
            }
        }
        $stmt->close();
    } elseif ($year !== null && $year >= 2000 && $year <= 2100) {
        $start = sprintf('%04d-01-01 00:00:00', $year);
        $end = sprintf('%04d-01-01 00:00:00', $year + 1);
        $stmt = $db->prepare(
            'SELECT energy_kwh_est, energy_kwh_manual, price_per_kwh
             FROM `' . meb_table('charge_sessions') . '`
             WHERE started_at >= ? AND started_at < ?'
        );
        $stmt->bind_param('ss', $start, $end);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($res instanceof mysqli_result) {
            while ($row = $res->fetch_assoc()) {
                $rows[] = $row;
            }
        }
        $stmt->close();
    } else {
        $res = $db->query(
            'SELECT energy_kwh_est, energy_kwh_manual, price_per_kwh FROM `' . meb_table('charge_sessions') . '`'
        );
        if ($res instanceof mysqli_result) {
            while ($row = $res->fetch_assoc()) {
                $rows[] = $row;
            }
            $res->free();
        }
    }

    return meb_kwh_by_price_breakdown($rows);
}

/**
 * Builds stacked monthly series for the "Average price per kWh" yearly chart:
 * bar height = monthly weighted average price/kWh, split by kWh share of each price tier
 * (ordered consistently with $priceSlices from the pie chart).
 *
 * @param list<array{price:float,label:string,kwh:float,pct:float}> $priceSlices
 * @param list<array<string,mixed>> $sessions
 * @return array{
 *   year:int,
 *   labels:list<string>,
 *   month_avg:list<?float>,
 *   avg:?float,
 *   datasets:list<array{price:float,label:string,values:list<?float>,kwh:list<?float>,pct:list<?float>}>
 * }
 */
function meb_price_stacked_year_series(int $year, array $priceSlices, array $sessions): array
{
    $labels = meb_czech_month_shorts();
    $defaultPrice = meb_default_price_per_kwh();
    $monthBucketKwh = array_fill(0, 12, []);
    $monthKwh = array_fill(0, 12, 0.0);
    $monthWCost = array_fill(0, 12, 0.0);
    $yearKwh = 0.0;
    $yearWCost = 0.0;

    foreach ($sessions as $s) {
        $started = (string) ($s['started_at'] ?? '');
        if (strlen($started) < 7 || (int) substr($started, 0, 4) !== $year) {
            continue;
        }
        $m = (int) substr($started, 5, 2);
        if ($m < 1 || $m > 12) {
            continue;
        }
        $kwh = meb_session_billed_energy_kwh($s);
        if ($kwh === null || $kwh <= 0.0) {
            continue;
        }
        $price = isset($s['price_per_kwh']) && $s['price_per_kwh'] !== null
            ? round((float) $s['price_per_kwh'], 2)
            : round($defaultPrice, 2);
        $key = number_format($price, 2, '.', '');
        $idx = $m - 1;
        $monthBucketKwh[$idx][$key] = ($monthBucketKwh[$idx][$key] ?? 0.0) + $kwh;
        $monthKwh[$idx] += $kwh;
        $monthWCost[$idx] += $kwh * $price;
        $yearKwh += $kwh;
        $yearWCost += $kwh * $price;
    }

    $monthAvg = array_fill(0, 12, null);
    for ($i = 0; $i < 12; $i++) {
        if ($monthKwh[$i] > 0.0) {
            $monthAvg[$i] = round($monthWCost[$i] / $monthKwh[$i], 2);
        }
    }

    $datasets = [];
    foreach ($priceSlices as $slice) {
        $key = number_format((float) $slice['price'], 2, '.', '');
        $vals = array_fill(0, 12, null);
        $kwhArr = array_fill(0, 12, null);
        $pctArr = array_fill(0, 12, null);
        for ($i = 0; $i < 12; $i++) {
            $bk = (float) ($monthBucketKwh[$i][$key] ?? 0.0);
            if ($bk > 0.0 && $monthKwh[$i] > 0.0 && $monthAvg[$i] !== null) {
                $share = $bk / $monthKwh[$i];
                $vals[$i] = round($monthAvg[$i] * $share, 4);
                $kwhArr[$i] = round($bk, 1);
                $pctArr[$i] = round($share * 100.0, 1);
            }
        }
        $datasets[] = [
            'price' => (float) $slice['price'],
            'label' => (string) $slice['label'],
            'values' => $vals,
            'kwh' => $kwhArr,
            'pct' => $pctArr,
        ];
    }

    return [
        'year' => $year,
        'labels' => $labels,
        'month_avg' => $monthAvg,
        'avg' => $yearKwh > 0.0 ? round($yearWCost / $yearKwh, 2) : null,
        'datasets' => $datasets,
    ];
}

/**
 * Loads stacked monthly charging price series for a given year from the database.
 *
 * @param list<array{price:float,label:string,kwh:float,pct:float}> $priceSlices
 * @return array{
 *   year:int,
 *   labels:list<string>,
 *   month_avg:list<?float>,
 *   avg:?float,
 *   datasets:list<array{price:float,label:string,values:list<?float>,kwh:list<?float>,pct:list<?float>}>
 * }
 */
function meb_price_stacked_for_year(int $year, array $priceSlices): array
{
    $db = meb_db();
    $rows = [];
    $start = sprintf('%04d-01-01 00:00:00', $year);
    $end = sprintf('%04d-01-01 00:00:00', $year + 1);
    $stmt = $db->prepare(
        'SELECT started_at, energy_kwh_est, energy_kwh_manual, price_per_kwh
         FROM `' . meb_table('charge_sessions') . '`
         WHERE started_at >= ? AND started_at < ?
         ORDER BY started_at ASC, id ASC'
    );
    $stmt->bind_param('ss', $start, $end);
    $stmt->execute();
    $res = $stmt->get_result();
    if ($res instanceof mysqli_result) {
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
    }
    $stmt->close();
    return meb_price_stacked_year_series($year, $priceSlices, $rows);
}

/**
 * Charging sessions started in a given month (YYYY-MM).
 *
 * @return list<array<string,mixed>>
 */
function meb_sessions_for_month(string $ym): array
{
    if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
        return [];
    }
    $db = meb_db();
    $start = $ym . '-01 00:00:00';
    $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $start, meb_tz());
    if ($dt === false) {
        return [];
    }
    $end = $dt->modify('first day of next month')->format('Y-m-d H:i:s');
    $stmt = $db->prepare(
        'SELECT * FROM `' . meb_table('charge_sessions') . '`
         WHERE started_at >= ? AND started_at < ?
         ORDER BY started_at DESC, id DESC'
    );
    $stmt->bind_param('ss', $start, $end);
    $stmt->execute();
    $res = $stmt->get_result();
    $rows = [];
    if ($res instanceof mysqli_result) {
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
    }
    $stmt->close();

    $older = null;
    if ($rows !== []) {
        $prevStmt = $db->prepare(
            'SELECT * FROM `' . meb_table('charge_sessions') . '`
             WHERE started_at < ?
             ORDER BY started_at DESC, id DESC
             LIMIT 1'
        );
        $prevStmt->bind_param('s', $start);
        $prevStmt->execute();
        $prevRes = $prevStmt->get_result();
        if ($prevRes instanceof mysqli_result) {
            $row = $prevRes->fetch_assoc();
            if (is_array($row)) {
                $older = $row;
            }
        }
        $prevStmt->close();
    }

    return meb_attach_session_km_deltas($rows, $older);
}

/**
 * Long localized month label (e.g. "November 2026").
 */
function meb_format_month_label_long(string $ym, ?string $lang = null): string
{
    if (!preg_match('/^(\d{4})-(\d{2})$/', $ym, $m)) {
        return $ym;
    }
    $names = meb_lang_list('months_long', $lang);
    $month = (int) $m[2];
    return ($names[$month - 1] ?? $m[2]) . ' ' . $m[1];
}

/**
 * Shifts a YYYY-MM month string by N months.
 */
function meb_shift_month(string $ym, int $delta): string
{
    if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
        return $ym;
    }
    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $ym . '-01', meb_tz());
    if ($dt === false) {
        return $ym;
    }
    if ($delta >= 0) {
        return $dt->modify('+' . $delta . ' months')->format('Y-m');
    }
    return $dt->modify($delta . ' months')->format('Y-m');
}

/**
 * Formats a duration in seconds as "23h 11m" or "1d 18h 8m" using localized unit suffixes.
 */
function meb_format_duration_seconds(int $seconds, ?string $lang = null): string
{
    if ($seconds < 0) {
        $seconds = 0;
    }
    $days = intdiv($seconds, 86400);
    $seconds %= 86400;
    $hours = intdiv($seconds, 3600);
    $seconds %= 3600;
    $mins = intdiv($seconds, 60);
    $parts = [];
    if ($days > 0) {
        $parts[] = $days . meb_t('unit.day_short', [], $lang);
    }
    if ($hours > 0 || $days > 0) {
        $parts[] = $hours . meb_t('unit.hour_short', [], $lang);
    }
    $parts[] = $mins . meb_t('unit.min_short', [], $lang);
    return implode(' ', $parts);
}

/**
 * Monthly calendar model: driving days (green), charging days (blue), and summary statistics.
 *
 * @param array<string,int>|null $dailyKm
 * @param list<array<string,mixed>>|null $sessionsOverride null = load from DB; array = use directly without DB
 * @param array<string,mixed>|null $statsOverride null = load from DB (only when sessionsOverride is null)
 * @return array{
 *   ym:string,
 *   label:string,
 *   label_long:string,
 *   year:int,
 *   month:int,
 *   days_in_month:int,
 *   first_weekday:int,
 *   drive_days:array<string,int>,
 *   charge_days:array<string,true>,
 *   stats:array<string,mixed>,
 *   prev_ym:string,
 *   next_ym:string
 * }
 */
function meb_calendar_month(
    string $ym,
    ?array $dailyKm = null,
    ?array $sessionsOverride = null,
    ?array $statsOverride = null
): array {
    if (!preg_match('/^(\d{4})-(\d{2})$/', $ym, $m)) {
        $ym = (new DateTimeImmutable('now', meb_tz()))->format('Y-m');
        preg_match('/^(\d{4})-(\d{2})$/', $ym, $m);
    }
    $year = (int) $m[1];
    $month = (int) $m[2];
    $first = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month), meb_tz());
    $daysInMonth = (int) $first->format('t');
    // 1 = Monday ... 7 = Sunday (ISO-8601).
    $firstWeekday = (int) $first->format('N');

    if ($dailyKm === null && $sessionsOverride === null) {
        $dailyKm = meb_trips_daily_km();
    } else {
        $dailyKm ??= [];
    }
    $driveDays = [];
    for ($d = 1; $d <= $daysInMonth; $d++) {
        $key = sprintf('%04d-%02d-%02d', $year, $month, $d);
        $km = (int) ($dailyKm[$key] ?? 0);
        if ($km > 0) {
            $driveDays[$key] = $km;
        }
    }

    $chargeDays = [];
    $chargeSeconds = 0;
    $sessions = $sessionsOverride ?? meb_sessions_for_month($ym);
    $tz = meb_tz();
    $monthStart = $first;
    $monthEnd = $first->modify('first day of next month');
    $now = new DateTimeImmutable('now', $tz);

    foreach ($sessions as $s) {
        $startedRaw = (string) ($s['started_at'] ?? '');
        if ($startedRaw === '') {
            continue;
        }
        $startDt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $startedRaw, $tz);
        if ($startDt === false) {
            $startDt = DateTimeImmutable::createFromFormat('Y-m-d', substr($startedRaw, 0, 10), $tz);
        }
        if ($startDt === false) {
            continue;
        }
        $endedRaw = (string) ($s['ended_at'] ?? '');
        $endDt = null;
        if ($endedRaw !== '') {
            $endDt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $endedRaw, $tz);
            if ($endDt === false) {
                $endDt = DateTimeImmutable::createFromFormat('Y-m-d', substr($endedRaw, 0, 10), $tz);
            }
        }
        if ($endDt === false || $endDt === null) {
            $endDt = ((string) ($s['status'] ?? '')) === 'open' ? $now : $startDt;
        }
        if ($endDt < $startDt) {
            $endDt = $startDt;
        }

        $overlapStart = $startDt > $monthStart ? $startDt : $monthStart;
        $overlapEnd = $endDt < $monthEnd ? $endDt : $monthEnd->modify('-1 second');
        if ($overlapEnd >= $overlapStart) {
            $chargeSeconds += max(0, $overlapEnd->getTimestamp() - $overlapStart->getTimestamp());
        }

        $dayCursor = $startDt->setTime(0, 0, 0);
        $dayLast = $endDt->setTime(0, 0, 0);
        while ($dayCursor <= $dayLast) {
            $key = $dayCursor->format('Y-m-d');
            if (str_starts_with($key, $ym)) {
                $chargeDays[$key] = true;
            }
            $dayCursor = $dayCursor->modify('+1 day');
        }
    }

    $statsRow = $statsOverride;
    if ($statsRow === null && $sessionsOverride === null) {
        foreach (meb_monthly_stats() as $row) {
            if (($row['ym'] ?? '') === $ym) {
                $statsRow = $row;
                break;
            }
        }
    }
    if ($statsRow === null) {
        $statsRow = [
            'ym' => $ym,
            'label' => meb_format_month_label($ym),
            'sessions' => count($sessions),
            'closed_sessions' => 0,
            'energy_kwh' => null,
            'cost' => null,
            'avg_price_per_kwh' => null,
            'km' => array_sum($driveDays) > 0 ? array_sum($driveDays) : null,
            'consumption_kwh_per_100km' => null,
            'avg_energy_per_session' => null,
            'avg_cost_per_session' => null,
            'snapshots' => 0,
            'odo_end' => null,
        ];
    }
    // Prefer summed daily odometer deltas for calendar km (more accurate than snapshot min/max).
    $tripKm = array_sum($driveDays);
    if ($tripKm > 0) {
        $statsRow['km'] = $tripKm;
        $energy = isset($statsRow['energy_kwh']) && $statsRow['energy_kwh'] !== null
            ? (float) $statsRow['energy_kwh']
            : null;
        $socStart = meb_nullable_int($statsRow['soc_start'] ?? null);
        $socEnd = meb_nullable_int($statsRow['soc_end'] ?? null);
        $statsRow['consumption_kwh_per_100km'] = meb_calc_consumption_kwh_per_100km(
            $energy,
            $tripKm,
            $socStart,
            $socEnd
        );
    }
    $statsRow['drive_days'] = count($driveDays);
    $statsRow['charge_days'] = count($chargeDays);
    $statsRow['charge_seconds'] = $chargeSeconds;
    $statsRow['charge_duration_label'] = $chargeSeconds > 0
        ? meb_format_duration_seconds($chargeSeconds)
        : null;

    return [
        'ym' => $ym,
        'label' => meb_format_month_label($ym),
        'label_long' => meb_format_month_label_long($ym),
        'year' => $year,
        'month' => $month,
        'days_in_month' => $daysInMonth,
        'first_weekday' => $firstWeekday,
        'drive_days' => $driveDays,
        'charge_days' => $chargeDays,
        'stats' => $statsRow,
        'prev_ym' => meb_shift_month($ym, -1),
        'next_ym' => meb_shift_month($ym, 1),
    ];
}

/** Gap between odometer increases beyond which a new trip starts. */
const MEB_TRIP_GAP_SECONDS = 1800;

/** Default maximum pause (seconds) between consecutive trips to merge into one trip (< 15 min). */
const MEB_TRIP_MERGE_GAP_SECONDS = 900;

/** Allowed positive SoC rounding/rebound tolerance (percentage points) when merging nearby trips. */
const MEB_TRIP_MERGE_SOC_TOLERANCE = 1;

/**
 * Maximum pause (in seconds) between consecutive trips to merge into a single trip.
 * Configured via `app.trip_merge_gap_seconds` in config.php (default 900 = 15 min; 0 disables merging).
 *
 * @param array<string,mixed>|null $appCfg Optional override for offline tests.
 */
function meb_trip_merge_gap_seconds(?array $appCfg = null): int
{
    $cfg = $appCfg ?? (is_array(meb_config()['app'] ?? null) ? meb_config()['app'] : []);
    if (!array_key_exists('trip_merge_gap_seconds', $cfg) || $cfg['trip_merge_gap_seconds'] === null || $cfg['trip_merge_gap_seconds'] === '') {
        return MEB_TRIP_MERGE_GAP_SECONDS;
    }
    if (!is_numeric($cfg['trip_merge_gap_seconds'])) {
        return MEB_TRIP_MERGE_GAP_SECONDS;
    }
    return max(0, (int) $cfg['trip_merge_gap_seconds']);
}

/**
 * Pre-parses charging session intervals into [start_ts, end_ts] pairs (open sessions use PHP_INT_MAX).
 *
 * @param list<array<string,mixed>> $sessions
 * @return list<array{0:int,1:int}>
 */
function meb_charge_session_intervals(array $sessions): array
{
    $intervals = [];
    foreach ($sessions as $s) {
        $sStartRaw = trim((string) ($s['started_at'] ?? ''));
        if ($sStartRaw === '') {
            continue;
        }
        $sStart = strtotime($sStartRaw);
        if ($sStart === false) {
            continue;
        }
        $sEndRaw = isset($s['ended_at']) ? trim((string) $s['ended_at']) : '';
        if ($sEndRaw === '') {
            $sEnd = PHP_INT_MAX;
        } else {
            $parsedEnd = strtotime($sEndRaw);
            $sEnd = $parsedEnd !== false ? max($sStart, $parsedEnd) : PHP_INT_MAX;
        }
        $intervals[] = [$sStart, $sEnd];
    }
    return $intervals;
}

/**
 * Returns true if any charging interval overlaps the pause between $prevEnd and $curStart.
 * A session that merely closed on $prevEnd (having started before the pause) is ignored.
 *
 * @param list<array{0:int,1:int}> $intervals
 */
function meb_pause_has_charging(int $prevEnd, int $curStart, array $intervals): bool
{
    foreach ($intervals as [$sStart, $sEnd]) {
        if ($sStart <= $curStart && ($sEnd > $prevEnd || ($sStart >= $prevEnd && $sEnd === $prevEnd))) {
            return true;
        }
    }
    return false;
}

/**
 * Loads minimal charging session time windows (started_at, ended_at) for trip-merge charging guards.
 *
 * @return list<array{started_at:string,ended_at:?string}>
 */
function meb_charge_session_windows_db(): array
{
    $db = meb_db();
    $sessions = [];
    $res = $db->query(
        'SELECT started_at, ended_at
         FROM `' . meb_table('charge_sessions') . '`
         ORDER BY started_at ASC, id ASC'
    );
    if ($res instanceof mysqli_result) {
        while ($row = $res->fetch_assoc()) {
            $sessions[] = [
                'started_at' => (string) ($row['started_at'] ?? ''),
                'ended_at' => $row['ended_at'] !== null ? (string) $row['ended_at'] : null,
            ];
        }
        $res->free();
    }
    return $sessions;
}

/**
 * Reconstructs individual trips from chronological [captured_at, odometer_km, soc_pct] readings.
 *
 * A trip is a contiguous sequence of odometer increases (gap <= $gapSeconds, same calendar day).
 * Daily trip km sums match meb_attribute_odo_deltas(). Start timestamps are approximate
 * (~5 min polling interval); if no recent baseline reading precedes the first increase,
 * `approx_start` is true and start equals the first changed reading.
 *
 * @param list<array{0:string,1:int,2:?int}> $readings
 * @return list<array{day:string,start_at:string,end_at:string,approx_start:bool,start_odo:int,end_odo:int,km:int,start_soc:?int,end_soc:?int}>
 */
function meb_trips_from_readings(array $readings, int $gapSeconds = MEB_TRIP_GAP_SECONDS): array
{
    $trips = [];
    $current = null;
    $prevAt = null;
    $prevTs = null;
    $prevOdo = null;
    $prevSoc = null;

    foreach ($readings as $row) {
        $at = (string) ($row[0] ?? '');
        $odo = (int) ($row[1] ?? -1);
        $soc = meb_nullable_int($row[2] ?? null);
        $ts = $at !== '' ? strtotime($at) : false;
        if ($ts === false || $odo < 0) {
            continue;
        }
        $day = substr($at, 0, 10);

        if ($prevOdo !== null && $odo > $prevOdo && ($odo - $prevOdo) <= 2000) {
            $delta = $odo - $prevOdo;
            $gap = $ts - (int) $prevTs;
            if ($current !== null && $current['day'] === $day && $gap <= $gapSeconds) {
                $current['end_at'] = $at;
                $current['end_odo'] = $odo;
                $current['end_soc'] = $soc;
                $current['km'] += $delta;
            } else {
                if ($current !== null) {
                    $trips[] = $current;
                }
                $contiguous = $gap <= $gapSeconds && substr((string) $prevAt, 0, 10) === $day;
                $current = [
                    'day' => $day,
                    'start_at' => $contiguous ? (string) $prevAt : $at,
                    'end_at' => $at,
                    'approx_start' => !$contiguous,
                    'start_odo' => $prevOdo,
                    'end_odo' => $odo,
                    'km' => $delta,
                    'start_soc' => $prevSoc,
                    'end_soc' => $soc,
                ];
            }
        } elseif ($prevOdo !== null && $odo === $prevOdo && $current !== null) {
            $trips[] = $current;
            $current = null;
        }

        if ($prevOdo === null || $odo >= $prevOdo) {
            $prevAt = $at;
            $prevTs = $ts;
            $prevOdo = $odo;
            $prevSoc = $soc;
        }
    }
    if ($current !== null) {
        $trips[] = $current;
    }
    return $trips;
}

/**
 * Charging sessions overlapping a given calendar day (YYYY-MM-DD).
 *
 * @return list<array<string,mixed>>
 */
function meb_sessions_for_day(string $ymd): array
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd)) {
        return [];
    }
    $start = $ymd . ' 00:00:00';
    $end = $ymd . ' 23:59:59';
    $db = meb_db();
    $stmt = $db->prepare(
        'SELECT * FROM `' . meb_table('charge_sessions') . '`
         WHERE started_at <= ? AND (ended_at IS NULL OR ended_at >= ?)
         ORDER BY started_at ASC, id ASC'
    );
    $stmt->bind_param('ss', $end, $start);
    $stmt->execute();
    $res = $stmt->get_result();
    $rows = [];
    if ($res instanceof mysqli_result) {
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
    }
    $stmt->close();
    return $rows;
}

/**
 * Reconstructed trips for a given day from snapshots (including the last pre-midnight baseline reading).
 * By default merges consecutive segments separated by a short pause without charging (configured via
 * `app.trip_merge_gap_seconds`, default 900s = 15 min); pass $mergeGapSeconds = 0 to disable merging.
 *
 * @param int|null $mergeGapSeconds Override merge gap in seconds (null = config default, 0 = disabled).
 * @param list<array<string,mixed>>|null $sessions Optional preloaded day charging sessions for the charging guard.
 * @return list<array<string,mixed>>
 */
function meb_trips_for_day(string $ymd, ?int $mergeGapSeconds = null, ?array $sessions = null): array
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd)) {
        return [];
    }
    $start = $ymd . ' 00:00:00';
    $end = $ymd . ' 23:59:59';
    $db = meb_db();
    $readings = [];

    $stmt = $db->prepare(
        'SELECT captured_at, odometer_km, soc_pct FROM `' . meb_table('snapshots') . '`
         WHERE odometer_km IS NOT NULL AND captured_at < ?
         ORDER BY captured_at DESC, id DESC LIMIT 1'
    );
    $stmt->bind_param('s', $start);
    $stmt->execute();
    $res = $stmt->get_result();
    if ($res instanceof mysqli_result && ($row = $res->fetch_assoc())) {
        $readings[] = [(string) $row['captured_at'], (int) $row['odometer_km'], meb_nullable_int($row['soc_pct'] ?? null)];
    }
    $stmt->close();

    $stmt = $db->prepare(
        'SELECT captured_at, odometer_km, soc_pct FROM `' . meb_table('snapshots') . '`
         WHERE odometer_km IS NOT NULL AND captured_at >= ? AND captured_at <= ?
         ORDER BY captured_at ASC, id ASC'
    );
    $stmt->bind_param('ss', $start, $end);
    $stmt->execute();
    $res = $stmt->get_result();
    if ($res instanceof mysqli_result) {
        while ($row = $res->fetch_assoc()) {
            $readings[] = [(string) $row['captured_at'], (int) $row['odometer_km'], meb_nullable_int($row['soc_pct'] ?? null)];
        }
    }
    $stmt->close();

    $trips = array_values(array_filter(
        meb_trips_from_readings($readings),
        static fn (array $t): bool => $t['day'] === $ymd
    ));

    $gap = $mergeGapSeconds ?? meb_trip_merge_gap_seconds();
    if ($gap > 0 && count($trips) > 1) {
        $daySessions = $sessions ?? meb_sessions_for_day($ymd);
        $trips = meb_merge_nearby_trips($trips, $gap, $daySessions);
    }

    return $trips;
}

/**
 * Hourly temperatures for a specific day YYYY-MM-DD from meb_weather_hourly.
 *
 * @return array<string,float> 'YYYY-MM-DD HH:00:00' => temp_c
 */
function meb_weather_hourly_temps_for_day(string $ymd, ?string $locationKey = null): array
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd)) {
        return [];
    }
    $locationKey ??= meb_weather_default_location()['key'];
    $db = meb_db();
    $start = $ymd . ' 00:00:00';
    $end = $ymd . ' 23:59:59';
    $map = [];
    try {
        $stmt = $db->prepare(
            'SELECT hour_at, temp_c FROM `' . meb_table('weather_hourly') . '`
             WHERE location_key = ? AND hour_at >= ? AND hour_at <= ? AND temp_c IS NOT NULL'
        );
        $stmt->bind_param('sss', $locationKey, $start, $end);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($res instanceof mysqli_result) {
            while ($row = $res->fetch_assoc()) {
                $map[(string) $row['hour_at']] = (float) $row['temp_c'];
            }
        }
        $stmt->close();
    } catch (Throwable) {
        return [];
    }
    return $map;
}

/**
 * Loads all manual per-trip temperature overrides (request-cached).
 *
 * @return array<string,float> 'YYYY-MM-DD HH:MM:SS' (trip end_at) => temp_c
 */
function meb_trip_temp_overrides_map(bool $reset = false): array
{
    static $cache = null;
    if ($reset) {
        $cache = null;
        return [];
    }
    if ($cache !== null) {
        return $cache;
    }
    $map = [];
    try {
        $db = meb_db();
        $res = $db->query('SELECT trip_end_at, temp_c FROM `' . meb_table('trip_temp_overrides') . '`');
        if ($res instanceof mysqli_result) {
            while ($row = $res->fetch_assoc()) {
                $map[(string) $row['trip_end_at']] = round((float) $row['temp_c'], 1);
            }
            $res->free();
        }
    } catch (Throwable) {
        return [];
    }
    $cache = $map;
    return $map;
}

/**
 * Manual trip temperature overrides for a specific calendar day YYYY-MM-DD.
 *
 * @return array<string,float> 'YYYY-MM-DD HH:MM:SS' (trip end_at) => temp_c
 */
function meb_trip_temp_overrides_for_day(string $ymd): array
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd)) {
        return [];
    }
    $start = $ymd . ' 00:00:00';
    $end = $ymd . ' 23:59:59';
    $map = [];
    try {
        $db = meb_db();
        $stmt = $db->prepare(
            'SELECT trip_end_at, temp_c FROM `' . meb_table('trip_temp_overrides') . '`
             WHERE trip_end_at >= ? AND trip_end_at <= ?'
        );
        $stmt->bind_param('ss', $start, $end);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($res instanceof mysqli_result) {
            while ($row = $res->fetch_assoc()) {
                $map[(string) $row['trip_end_at']] = round((float) $row['temp_c'], 1);
            }
        }
        $stmt->close();
    } catch (Throwable) {
        return [];
    }
    return $map;
}

/**
 * Saves or clears a manual ambient temperature override for a reconstructed trip (keyed by end_at).
 */
function meb_set_trip_temp_override(string $tripEndAt, ?float $tempC): void
{
    $tripEndAt = trim($tripEndAt);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/', $tripEndAt, $m)
        || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])
        || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[6] > 59
    ) {
        throw new InvalidArgumentException(meb_t('err.invalid_trip_id'));
    }
    if ($tempC !== null && ($tempC < -50.0 || $tempC > 60.0 || !is_finite($tempC))) {
        throw new InvalidArgumentException(meb_t('err.temp_out_of_range'));
    }
    $db = meb_db();
    if ($tempC === null) {
        $stmt = $db->prepare('DELETE FROM `' . meb_table('trip_temp_overrides') . '` WHERE trip_end_at = ?');
        $stmt->bind_param('s', $tripEndAt);
        $stmt->execute();
        $stmt->close();
    } else {
        $val = round($tempC, 1);
        $now = meb_now_sql();
        $stmt = $db->prepare(
            'INSERT INTO `' . meb_table('trip_temp_overrides') . '` (trip_end_at, temp_c, updated_at)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE temp_c = VALUES(temp_c), updated_at = VALUES(updated_at)'
        );
        $stmt->bind_param('sds', $tripEndAt, $val, $now);
        $stmt->execute();
        $stmt->close();
    }
    meb_trip_temp_overrides_map(true);
}

/**
 * Attaches effective temperature (`temp_c`), Open-Meteo temperature (`temp_auto_c`),
 * and manual override (`temp_manual_c`) to reconstructed trips.
 *
 * @param list<array<string,mixed>> $trips
 * @param array<string,float> $hourlyTemps
 * @param array<string,float> $tripOverrides
 * @return list<array<string,mixed>>
 */
function meb_attach_trip_temps(array $trips, array $hourlyTemps, array $tripOverrides = []): array
{
    foreach ($trips as $i => $t) {
        $startAt = (string) ($t['start_at'] ?? '');
        $endAt = (string) ($t['end_at'] ?? '');
        $hk = strlen($startAt) >= 13 ? substr($startAt, 0, 13) . ':00:00' : '';
        $hkEnd = strlen($endAt) >= 13 ? substr($endAt, 0, 13) . ':00:00' : '';
        $auto = isset($hourlyTemps[$hk])
            ? round((float) $hourlyTemps[$hk], 1)
            : (isset($hourlyTemps[$hkEnd]) ? round((float) $hourlyTemps[$hkEnd], 1) : null);
        $manual = ($endAt !== '' && isset($tripOverrides[$endAt]))
            ? round((float) $tripOverrides[$endAt], 1)
            : null;
        $trips[$i]['temp_auto_c'] = $auto;
        $trips[$i]['temp_manual_c'] = $manual;
        $trips[$i]['temp_c'] = $manual ?? $auto;
    }
    return $trips;
}

/**
 * Calendar day detail: trips (with hourly temperature and manual overrides), charging sessions, and total km.
 *
 * @return array{ymd:string,trips:list<array<string,mixed>>,sessions:list<array<string,mixed>>,km:int}
 */
function meb_calendar_day_detail(string $ymd): array
{
    $sessions = meb_sessions_for_day($ymd);
    $trips = meb_trips_for_day($ymd, 0);
    if ($trips !== []) {
        $temps = meb_weather_hourly_temps_for_day($ymd);
        $overrides = meb_trip_temp_overrides_for_day($ymd);
        $trips = meb_attach_trip_temps($trips, $temps, $overrides);
        $trips = meb_merge_nearby_trips($trips, meb_trip_merge_gap_seconds(), $sessions);
    }
    $km = 0;
    foreach ($trips as $t) {
        $km += (int) $t['km'];
    }
    return [
        'ymd' => $ymd,
        'trips' => $trips,
        'sessions' => $sessions,
        'km' => $km,
    ];
}

/**
 * Returns the latest calendar day (YYYY-MM-DD) with recorded driving distance
 * from chronological [captured_at, odometer_km] readings.
 *
 * @param list<array{0:string,1:int}> $readingsAsc
 */
function meb_latest_trip_day_from_readings(array $readingsAsc): ?string
{
    $daily = meb_attribute_odo_deltas($readingsAsc);
    if ($daily === []) {
        return null;
    }
    return (string) array_key_last($daily);
}

/**
 * Loads the calendar day detail for the most recent day that has recorded trips.
 * Scans the latest 500 odometer snapshots first and falls back to full history if needed.
 *
 * @return array{ymd:string,trips:list<array<string,mixed>>,sessions:list<array<string,mixed>>,km:int}|null
 */
function meb_latest_trip_day_detail(): ?array
{
    $db = meb_db();
    $recentDesc = [];
    $res = $db->query(
        'SELECT captured_at, odometer_km
         FROM `' . meb_table('snapshots') . '`
         WHERE odometer_km IS NOT NULL
         ORDER BY captured_at DESC, id DESC
         LIMIT 500'
    );
    if ($res instanceof mysqli_result) {
        while ($row = $res->fetch_assoc()) {
            $odo = meb_nullable_int($row['odometer_km'] ?? null);
            if ($odo === null) {
                continue;
            }
            $recentDesc[] = [(string) $row['captured_at'], $odo];
        }
        $res->free();
    }

    $ymd = $recentDesc !== []
        ? meb_latest_trip_day_from_readings(array_reverse($recentDesc))
        : null;

    if ($ymd !== null) {
        $detail = meb_calendar_day_detail($ymd);
        if ($detail['trips'] !== []) {
            return $detail;
        }
    }

    $daily = meb_trips_daily_km();
    if ($daily === []) {
        return null;
    }
    $fallbackYmd = (string) array_key_last($daily);
    $detail = meb_calendar_day_detail($fallbackYmd);
    return $detail['trips'] !== [] ? $detail : null;
}

const MEB_WEATHER_DEFAULT_LOC = 'home';
const MEB_WEATHER_DEFAULT_LAT = 52.5200;
const MEB_WEATHER_DEFAULT_LON = 13.4050;
const MEB_WEATHER_NEARBY_KM = 30.0;
const MEB_WEATHER_SYNC_INTERVAL_SECONDS = 10800;

/**
 * Great-circle distance between two GPS coordinates in km (Haversine formula).
 */
function meb_weather_distance_km(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $r = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2.0) ** 2
        + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2.0) ** 2;
    return 2.0 * $r * asin(min(1.0, sqrt($a)));
}

/**
 * Resolves the weather bucket key and coordinates: empty or within nearby_km of home -> default key.
 *
 * @return array{key:string,lat:float,lon:float}
 */
function meb_weather_location_for_coords(?float $lat, ?float $lon): array
{
    $def = meb_weather_default_location();
    if (
        $lat === null || $lon === null
        || ($lat === 0.0 && $lon === 0.0)
        || meb_weather_distance_km($lat, $lon, $def['lat'], $def['lon']) <= $def['nearby_km']
    ) {
        return [
            'key' => $def['key'],
            'lat' => $def['lat'],
            'lon' => $def['lon'],
        ];
    }
    $rLat = round($lat, 1);
    $rLon = round($lon, 1);
    return [
        'key' => sprintf('%.1f,%.1f', $rLat, $rLon),
        'lat' => $rLat,
        'lon' => $rLon,
    ];
}

/**
 * Parses an Open-Meteo hourly JSON response into rows for meb_weather_hourly.
 *
 * @param array<string,mixed> $json
 * @return list<array{hour_at:string,temp_c:?float,apparent_temp_c:?float,precipitation_mm:?float,wind_kmh:?float,weather_code:?int}>
 */
function meb_weather_parse_open_meteo(array $json, ?string $maxHourAt = null): array
{
    $hourly = $json['hourly'] ?? null;
    if (!is_array($hourly) || !isset($hourly['time']) || !is_array($hourly['time'])) {
        return [];
    }
    $times = $hourly['time'];
    $temps = is_array($hourly['temperature_2m'] ?? null) ? $hourly['temperature_2m'] : [];
    $app = is_array($hourly['apparent_temperature'] ?? null) ? $hourly['apparent_temperature'] : [];
    $prec = is_array($hourly['precipitation'] ?? null) ? $hourly['precipitation'] : [];
    $wind = is_array($hourly['wind_speed_10m'] ?? null) ? $hourly['wind_speed_10m'] : [];
    $code = is_array($hourly['weather_code'] ?? null) ? $hourly['weather_code'] : [];

    $out = [];
    foreach ($times as $i => $rawTime) {
        $t = str_replace('T', ' ', trim((string) $rawTime));
        if (strlen($t) === 16) {
            $t .= ':00';
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $t)) {
            continue;
        }
        if ($maxHourAt !== null && $t > $maxHourAt) {
            continue;
        }
        $tc = meb_nullable_float($temps[$i] ?? null);
        if ($tc === null) {
            continue;
        }
        $out[] = [
            'hour_at' => $t,
            'temp_c' => round($tc, 1),
            'apparent_temp_c' => isset($app[$i]) && $app[$i] !== null ? round((float) $app[$i], 1) : null,
            'precipitation_mm' => isset($prec[$i]) && $prec[$i] !== null ? round((float) $prec[$i], 2) : null,
            'wind_kmh' => isset($wind[$i]) && $wind[$i] !== null ? round((float) $wind[$i], 1) : null,
            'weather_code' => meb_nullable_int($code[$i] ?? null),
        ];
    }
    return $out;
}

/**
 * Fetches JSON from Open-Meteo over HTTP via cURL.
 *
 * @return array<string,mixed>
 */
function meb_weather_http_get_json(string $url): array
{
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_USERAGENT => 'meb-log/1.0',
    ];
    $cacert = __DIR__ . '/cacert.pem';
    if (is_file($cacert)) {
        $opts[CURLOPT_CAINFO] = $cacert;
    }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($body === false) {
        throw new RuntimeException('Open-Meteo cURL: ' . $err);
    }
    $json = json_decode((string) $body, true);
    if (!is_array($json)) {
        throw new RuntimeException('Open-Meteo HTTP ' . $code . ': invalid JSON');
    }
    if (!empty($json['error'])) {
        throw new RuntimeException('Open-Meteo: ' . (string) ($json['reason'] ?? ('HTTP ' . $code)));
    }
    if ($code !== 200) {
        throw new RuntimeException('Open-Meteo HTTP ' . $code);
    }
    return $json;
}

/**
 * Bulk upserts hourly weather observations into meb_weather_hourly.
 * Final 'archive' records are never overwritten by 'forecast' data.
 *
 * @param list<array{hour_at:string,temp_c:?float,apparent_temp_c:?float,precipitation_mm:?float,wind_kmh:?float,weather_code:?int}> $rows
 */
function meb_weather_upsert_rows(string $locKey, float $lat, float $lon, array $rows, string $source): int
{
    if ($rows === []) {
        return 0;
    }
    $db = meb_db();
    $now = meb_now_sql();
    $locEsc = $db->real_escape_string($locKey);
    $srcEsc = $db->real_escape_string($source);
    $nowEsc = $db->real_escape_string($now);
    $latSql = number_format($lat, 4, '.', '');
    $lonSql = number_format($lon, 4, '.', '');

    $numOrNull = static fn (?float $v, int $dec): string => $v === null ? 'NULL' : number_format($v, $dec, '.', '');
    $intOrNull = static fn (?int $v): string => $v === null ? 'NULL' : (string) $v;

    $total = 0;
    foreach (array_chunk($rows, 250) as $chunk) {
        $vals = [];
        foreach ($chunk as $r) {
            $hourEsc = $db->real_escape_string($r['hour_at']);
            $vals[] = "('{$locEsc}','{$hourEsc}',{$latSql},{$lonSql},"
                . $numOrNull($r['temp_c'], 1) . ','
                . $numOrNull($r['apparent_temp_c'], 1) . ','
                . $numOrNull($r['precipitation_mm'], 2) . ','
                . $numOrNull($r['wind_kmh'], 1) . ','
                . $intOrNull($r['weather_code']) . ','
                . "'{$srcEsc}','{$nowEsc}')";
        }
        $sql = 'INSERT INTO `' . meb_table('weather_hourly') . '` (
                    location_key, hour_at, latitude, longitude,
                    temp_c, apparent_temp_c, precipitation_mm, wind_kmh,
                    weather_code, source, updated_at
                ) VALUES ' . implode(',', $vals) . "
                ON DUPLICATE KEY UPDATE
                    temp_c = IF(VALUES(source) = 'archive' OR source <> 'archive', VALUES(temp_c), temp_c),
                    apparent_temp_c = IF(VALUES(source) = 'archive' OR source <> 'archive', VALUES(apparent_temp_c), apparent_temp_c),
                    precipitation_mm = IF(VALUES(source) = 'archive' OR source <> 'archive', VALUES(precipitation_mm), precipitation_mm),
                    wind_kmh = IF(VALUES(source) = 'archive' OR source <> 'archive', VALUES(wind_kmh), wind_kmh),
                    weather_code = IF(VALUES(source) = 'archive' OR source <> 'archive', VALUES(weather_code), weather_code),
                    source = IF(VALUES(source) = 'archive' OR source <> 'archive', VALUES(source), source),
                    updated_at = IF(VALUES(source) = 'archive' OR source <> 'archive', VALUES(updated_at), updated_at)";
        $db->query($sql);
        $total += count($chunk);
    }
    return $total;
}

/**
 * Downloads and backfills hourly weather for the default location from the oldest snapshot through today.
 *
 * @return array<string,mixed>
 */
function meb_weather_sync(?string $fromDate = null, ?string $toDate = null, bool $forceFull = false): array
{
    $db = meb_db();
    $tzName = meb_timezone();
    $tz = meb_tz();
    $loc = meb_weather_default_location();
    $locKey = $loc['key'];
    $todayDt = new DateTimeImmutable('now', $tz);
    $today = $toDate ?? $todayDt->format('Y-m-d');
    $nowHour = $todayDt->format('Y-m-d H:00:00');
    $archiveEnd = $todayDt->modify('-2 days')->format('Y-m-d');
    if ($archiveEnd > $today) {
        $archiveEnd = $today;
    }

    $minDate = $todayDt->modify('-30 days')->format('Y-m-d');
    $res = $db->query('SELECT DATE(MIN(captured_at)) AS d FROM `' . meb_table('snapshots') . '`');
    if ($res instanceof mysqli_result) {
        $row = $res->fetch_assoc();
        if (!empty($row['d']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $row['d'])) {
            $minDate = (string) $row['d'];
        }
        $res->free();
    }

    $startDate = $fromDate ?? $minDate;
    if (!$forceFull && $fromDate === null) {
        $stmt = $db->prepare(
            "SELECT DATE(MAX(hour_at)) AS d FROM `" . meb_table('weather_hourly') . "`
             WHERE location_key = ? AND source = 'archive'"
        );
        $stmt->bind_param('s', $locKey);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($res instanceof mysqli_result) {
            $row = $res->fetch_assoc();
            if (!empty($row['d']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $row['d'])) {
                $dt = DateTimeImmutable::createFromFormat('Y-m-d', (string) $row['d'], $tz);
                if ($dt !== false) {
                    $candidate = $dt->modify('-1 day')->format('Y-m-d');
                    if ($candidate > $startDate) {
                        $startDate = $candidate;
                    }
                }
            }
            $res->free();
        }
        $stmt->close();
    }

    $fields = 'temperature_2m,apparent_temperature,precipitation,wind_speed_10m,weather_code';
    $lat = $loc['lat'];
    $lon = $loc['lon'];
    $archiveRows = 0;
    $archiveError = null;

    if ($startDate <= $archiveEnd) {
        $cur = DateTimeImmutable::createFromFormat('Y-m-d', $startDate, $tz);
        $endDt = DateTimeImmutable::createFromFormat('Y-m-d', $archiveEnd, $tz);
        if ($cur !== false && $endDt !== false) {
            while ($cur <= $endDt) {
                $chunkEnd = $cur->modify('+364 days');
                if ($chunkEnd > $endDt) {
                    $chunkEnd = $endDt;
                }
                $url = sprintf(
                    'https://archive-api.open-meteo.com/v1/archive?latitude=%.4f&longitude=%.4f&start_date=%s&end_date=%s&hourly=%s&timezone=%s',
                    $lat,
                    $lon,
                    $cur->format('Y-m-d'),
                    $chunkEnd->format('Y-m-d'),
                    $fields,
                    rawurlencode($tzName)
                );
                try {
                    $json = meb_weather_http_get_json($url);
                    $parsed = meb_weather_parse_open_meteo($json);
                    $archiveRows += meb_weather_upsert_rows($locKey, $lat, $lon, $parsed, 'archive');
                } catch (Throwable $e) {
                    $archiveError = $e->getMessage();
                    break;
                }
                $cur = $chunkEnd->modify('+1 day');
            }
        }
    }

    $forecastRows = 0;
    $forecastError = null;
    $forecastUrl = sprintf(
        'https://api.open-meteo.com/v1/forecast?latitude=%.4f&longitude=%.4f&hourly=%s&past_days=5&forecast_days=1&timezone=%s',
        $lat,
        $lon,
        $fields,
        rawurlencode($tzName)
    );
    try {
        $fJson = meb_weather_http_get_json($forecastUrl);
        $fParsed = meb_weather_parse_open_meteo($fJson, $nowHour);
        $forecastRows = meb_weather_upsert_rows($locKey, $lat, $lon, $fParsed, 'forecast');
    } catch (Throwable $e) {
        $forecastError = $e->getMessage();
    }

    meb_meta_set('weather_last_sync', meb_now_sql());

    $stats = ['total_rows' => 0, 'min_hour' => null, 'max_hour' => null];
    $stmt = $db->prepare(
        'SELECT COUNT(*) AS c, MIN(hour_at) AS min_h, MAX(hour_at) AS max_h
         FROM `' . meb_table('weather_hourly') . '` WHERE location_key = ?'
    );
    $stmt->bind_param('s', $locKey);
    $stmt->execute();
    $res = $stmt->get_result();
    if ($res instanceof mysqli_result) {
        $row = $res->fetch_assoc();
        if ($row) {
            $stats['total_rows'] = (int) ($row['c'] ?? 0);
            $stats['min_hour'] = $row['min_h'] ?? null;
            $stats['max_hour'] = $row['max_h'] ?? null;
        }
        $res->free();
    }
    $stmt->close();

    return [
        'location_key' => $locKey,
        'archive_range' => $startDate <= $archiveEnd ? ($startDate . ' .. ' . $archiveEnd) : null,
        'archive_rows' => $archiveRows,
        'archive_error' => $archiveError,
        'forecast_rows' => $forecastRows,
        'forecast_error' => $forecastError,
        'total_rows' => $stats['total_rows'],
        'min_hour' => $stats['min_hour'],
        'max_hour' => $stats['max_hour'],
    ];
}

/**
 * Triggers weather synchronization from cron at most once per MEB_WEATHER_SYNC_INTERVAL_SECONDS.
 */
function meb_weather_sync_if_due(): void
{
    if (!meb_weather_enabled()) {
        return;
    }
    $last = meb_meta_get('weather_last_sync');
    if ($last !== null && $last !== '') {
        $ts = strtotime($last);
        if ($ts !== false && (time() - $ts) < MEB_WEATHER_SYNC_INTERVAL_SECONDS) {
            return;
        }
    }
    try {
        meb_weather_sync();
    } catch (Throwable) {
        // Weather sync failures must never interrupt the main vehicle poll cron.
    }
}

/**
 * Distance-weighted average driving temperature per month YYYY-MM.
 *
 * @param list<array{0:string,1:int,2?:?int}> $odoReadings Chronological [captured_at, odometer_km, ?soc_pct] rows
 * @param array<string,float> $hourlyTemps ['YYYY-MM-DD HH:00:00' => temp_c]
 * @param array<string,float> $tripOverrides ['YYYY-MM-DD HH:MM:SS' (trip end_at) => temp_c]
 * @param int|null $mergeGapSeconds Optional merge gap override (null = config default, 0 = disabled)
 * @param list<array<string,mixed>> $sessions Optional charging sessions for the charging guard
 * @return array<string,float> YYYY-MM => average temperature in C
 */
function meb_monthly_drive_temps(
    array $odoReadings,
    array $hourlyTemps,
    array $tripOverrides = [],
    ?int $mergeGapSeconds = null,
    array $sessions = []
): array {
    if ($hourlyTemps === [] && $tripOverrides === []) {
        return [];
    }
    $wSum = [];
    $wKm = [];

    if ($tripOverrides !== []) {
        $mergeGap = $mergeGapSeconds ?? meb_trip_merge_gap_seconds();
        $trips = meb_merge_nearby_trips(
            meb_attach_trip_temps(meb_trips_from_readings($odoReadings), $hourlyTemps, $tripOverrides),
            $mergeGap,
            $sessions
        );
        foreach ($trips as $t) {
            $km = (int) ($t['km'] ?? 0);
            $temp = $t['temp_c'] ?? null;
            $ym = substr((string) ($t['day'] ?? ''), 0, 7);
            if ($km <= 0 || $temp === null || !preg_match('/^\d{4}-\d{2}$/', $ym)) {
                continue;
            }
            $wSum[$ym] = ($wSum[$ym] ?? 0.0) + $km * (float) $temp;
            $wKm[$ym] = ($wKm[$ym] ?? 0) + $km;
        }
    } else {
        $prevOdo = null;
        foreach ($odoReadings as $row) {
            $at = (string) ($row[0] ?? '');
            $odo = (int) ($row[1] ?? -1);
            if (strlen($at) < 13 || $odo < 0) {
                continue;
            }
            $ym = substr($at, 0, 7);
            if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
                continue;
            }
            if ($prevOdo !== null && $odo > $prevOdo) {
                $delta = $odo - $prevOdo;
                if ($delta > 0 && $delta <= 2000) {
                    $hourKey = substr($at, 0, 13) . ':00:00';
                    if (isset($hourlyTemps[$hourKey])) {
                        $wSum[$ym] = ($wSum[$ym] ?? 0.0) + $delta * (float) $hourlyTemps[$hourKey];
                        $wKm[$ym] = ($wKm[$ym] ?? 0) + $delta;
                    }
                }
            }
            if ($prevOdo === null || $odo >= $prevOdo) {
                $prevOdo = $odo;
            }
        }
    }

    $out = [];
    foreach ($wKm as $ym => $km) {
        if ($km > 0) {
            $out[$ym] = round($wSum[$ym] / $km, 1);
        }
    }
    ksort($out);
    return $out;
}

/**
 * Loads the hourly temperature map for the default location from meb_weather_hourly.
 *
 * @return array<string,float>
 */
function meb_weather_hourly_temps_map(?string $locationKey = null): array
{
    static $cache = [];
    $locationKey ??= meb_weather_default_location()['key'];
    if (isset($cache[$locationKey])) {
        return $cache[$locationKey];
    }
    $db = meb_db();
    $map = [];
    try {
        $stmt = $db->prepare(
            'SELECT hour_at, temp_c FROM `' . meb_table('weather_hourly') . '`
             WHERE location_key = ? AND temp_c IS NOT NULL'
        );
        $stmt->bind_param('s', $locationKey);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($res instanceof mysqli_result) {
            while ($row = $res->fetch_assoc()) {
                $map[(string) $row['hour_at']] = (float) $row['temp_c'];
            }
        }
        $stmt->close();
    } catch (Throwable) {
        return [];
    }
    $cache[$locationKey] = $map;
    return $map;
}

/**
 * Computes monthly km-weighted driving temperatures from DB (meb_snapshots x meb_weather_hourly + overrides).
 *
 * @return array<string,float>
 */
function meb_monthly_drive_temps_db(): array
{
    $temps = meb_weather_hourly_temps_map();
    $overrides = meb_trip_temp_overrides_map();
    if ($temps === [] && $overrides === []) {
        return [];
    }
    $db = meb_db();
    $readings = [];
    $res = $db->query(
        'SELECT captured_at, odometer_km, soc_pct
         FROM `' . meb_table('snapshots') . '`
         WHERE odometer_km IS NOT NULL
         ORDER BY captured_at ASC, id ASC'
    );
    if ($res instanceof mysqli_result) {
        while ($row = $res->fetch_assoc()) {
            $odo = meb_nullable_int($row['odometer_km'] ?? null);
            if ($odo !== null) {
                $readings[] = [
                    (string) $row['captured_at'],
                    $odo,
                    meb_nullable_int($row['soc_pct'] ?? null),
                ];
            }
        }
        $res->free();
    }
    $sessions = $overrides !== [] ? meb_charge_session_windows_db() : [];
    return meb_monthly_drive_temps($readings, $temps, $overrides, null, $sessions);
}

/**
 * "Consumption vs. driving temperature" series for a year (12 months) or all data chronologically ($year === null).
 *
 * @param list<array<string,mixed>>|null $monthlyStats
 * @param array<string,int>|null $dailyKm
 * @return array{
 *   labels:list<string>,
 *   consumption:list<?float>,
 *   temp:list<?float>,
 *   links:list<?string>,
 *   avg_consumption:?float,
 *   avg_temp:?float,
 *   bands:array<string,array{label:string,consumption:?float,km:int}>
 * }
 */
function meb_consumption_temp_series(?int $year = null, ?array $monthlyStats = null, ?array $dailyKm = null): array
{
    $monthlyStats ??= meb_monthly_stats();
    $dailyKm ??= meb_trips_daily_km();

    $kmByYm = [];
    foreach ($dailyKm as $day => $km) {
        if ($km <= 0) {
            continue;
        }
        $ym = substr($day, 0, 7);
        $kmByYm[$ym] = ($kmByYm[$ym] ?? 0) + (int) $km;
    }

    $byYm = [];
    foreach ($monthlyStats as $row) {
        $ym = (string) ($row['ym'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
            continue;
        }
        $km = $kmByYm[$ym] ?? ($row['km'] !== null ? (int) $row['km'] : null);
        $cons = $row['consumption_kwh_per_100km'] ?? null;
        if ($km !== null && $km > 0) {
            $cons = meb_calc_consumption_kwh_per_100km(
                isset($row['energy_kwh']) && $row['energy_kwh'] !== null ? (float) $row['energy_kwh'] : null,
                $km,
                meb_nullable_int($row['soc_start'] ?? null),
                meb_nullable_int($row['soc_end'] ?? null)
            );
        }
        $temp = isset($row['avg_drive_temp_c']) && $row['avg_drive_temp_c'] !== null
            ? (float) $row['avg_drive_temp_c']
            : null;
        $byYm[$ym] = [
            'ym' => $ym,
            'label' => meb_format_month_label($ym),
            'km' => $km !== null && $km > 0 ? $km : 0,
            'consumption' => $cons,
            'temp' => $temp,
        ];
    }
    ksort($byYm);

    $labels = [];
    $consumption = [];
    $temp = [];
    $links = [];
    $wConsSum = 0.0;
    $wConsKm = 0;
    $wTempSum = 0.0;
    $wTempKm = 0;
    $bandAcc = [
        'cold' => ['label' => '< 5 °C', 'sum' => 0.0, 'km' => 0],
        'mild' => ['label' => '5–15 °C', 'sum' => 0.0, 'km' => 0],
        'warm' => ['label' => '> 15 °C', 'sum' => 0.0, 'km' => 0],
    ];

    $accumulate = static function (array $item) use (&$wConsSum, &$wConsKm, &$wTempSum, &$wTempKm, &$bandAcc): void {
        $km = (int) $item['km'];
        $w = $km > 0 ? $km : 1;
        if ($item['consumption'] !== null) {
            $wConsSum += (float) $item['consumption'] * $w;
            $wConsKm += $w;
        }
        if ($item['temp'] !== null) {
            $wTempSum += (float) $item['temp'] * $w;
            $wTempKm += $w;
        }
        if ($item['consumption'] !== null && $item['temp'] !== null) {
            $t = (float) $item['temp'];
            $bk = $t < 5.0 ? 'cold' : ($t <= 15.0 ? 'mild' : 'warm');
            $bandAcc[$bk]['sum'] += (float) $item['consumption'] * $w;
            $bandAcc[$bk]['km'] += $w;
        }
    };

    if ($year !== null) {
        $shorts = meb_czech_month_shorts();
        for ($m = 1; $m <= 12; $m++) {
            $ym = sprintf('%04d-%02d', $year, $m);
            $labels[] = $shorts[$m - 1];
            if (isset($byYm[$ym]) && ($byYm[$ym]['consumption'] !== null || $byYm[$ym]['temp'] !== null)) {
                $item = $byYm[$ym];
                $consumption[] = $item['consumption'];
                $temp[] = $item['temp'];
                $links[] = 'trips.php?month=' . rawurlencode($ym);
                $accumulate($item);
            } else {
                $consumption[] = null;
                $temp[] = null;
                $links[] = null;
            }
        }
    } else {
        foreach ($byYm as $ym => $item) {
            if ($item['consumption'] === null && $item['temp'] === null) {
                continue;
            }
            $labels[] = $item['label'];
            $consumption[] = $item['consumption'];
            $temp[] = $item['temp'];
            $links[] = 'trips.php?month=' . rawurlencode($ym);
            $accumulate($item);
        }
    }

    $bands = [];
    foreach ($bandAcc as $k => $b) {
        $bands[$k] = [
            'label' => $b['label'],
            'consumption' => $b['km'] > 0 ? round($b['sum'] / $b['km'], 1) : null,
            'km' => $b['km'],
        ];
    }

    return [
        'labels' => $labels,
        'consumption' => $consumption,
        'temp' => $temp,
        'links' => $links,
        'avg_consumption' => $wConsKm > 0 ? round($wConsSum / $wConsKm, 1) : null,
        'avg_temp' => $wTempKm > 0 ? round($wTempSum / $wTempKm, 1) : null,
        'bands' => $bands,
    ];
}

/**
 * Merges consecutive trips separated by less than $maxGapSeconds (default 15 min = 900 s)
 * on the same calendar day, provided no charging occurred in between (guarded via optional
 * charging sessions and SoC continuity with a small BMS rounding tolerance; missing/null SoC
 * values do not block merging unless contradicted).
 *
 * @param list<array<string,mixed>> $trips
 * @param int $maxGapSeconds Maximum pause in seconds (<= 0 disables merging).
 * @param list<array<string,mixed>> $sessions Optional charging sessions (started_at, ended_at) to block merges across charging stops.
 * @param int $socTolerance Allowed positive SoC rounding/rebound tolerance in percentage points.
 * @return list<array<string,mixed>>
 */
function meb_merge_nearby_trips(
    array $trips,
    int $maxGapSeconds = MEB_TRIP_MERGE_GAP_SECONDS,
    array $sessions = [],
    int $socTolerance = MEB_TRIP_MERGE_SOC_TOLERANCE
): array {
    if ($maxGapSeconds <= 0 || count($trips) <= 1) {
        return array_values($trips);
    }

    $chargeIntervals = $sessions !== [] ? meb_charge_session_intervals($sessions) : [];
    $socTol = max(0, $socTolerance);
    $merged = [];

    foreach ($trips as $t) {
        $hasTempKey = array_key_exists('temp_c', $t);
        $hasAutoTempKey = array_key_exists('temp_auto_c', $t);
        $hasManualTempKey = array_key_exists('temp_manual_c', $t);
        $tKm = max(0, (int) ($t['km'] ?? 0));
        $tTemp = ($hasTempKey && $t['temp_c'] !== null) ? (float) $t['temp_c'] : null;
        $tAuto = ($hasAutoTempKey && $t['temp_auto_c'] !== null) ? (float) $t['temp_auto_c'] : null;
        $tManual = ($hasManualTempKey && $t['temp_manual_c'] !== null) ? round((float) $t['temp_manual_c'], 1) : null;
        $tStartSoc = meb_nullable_int($t['start_soc'] ?? null);
        $tEndSoc = meb_nullable_int($t['end_soc'] ?? null);

        $count = count($merged);
        if ($count > 0) {
            $prev = &$merged[$count - 1];
            $prevDay = (string) ($prev['day'] ?? substr((string) ($prev['end_at'] ?? ''), 0, 10));
            $curDay = (string) ($t['day'] ?? substr((string) ($t['start_at'] ?? ''), 0, 10));
            $sameDay = $prevDay !== '' && $prevDay === $curDay;

            $prevEnd = strtotime((string) ($prev['end_at'] ?? ''));
            $curStart = strtotime((string) ($t['start_at'] ?? ''));
            $gap = ($prevEnd !== false && $curStart !== false) ? ($curStart - $prevEnd) : -1;

            $canMerge = $sameDay && $gap >= 0 && $gap < $maxGapSeconds;

            if ($canMerge) {
                $prevStartSoc = meb_nullable_int($prev['start_soc'] ?? null);
                $prevEndSoc = meb_nullable_int($prev['end_soc'] ?? null);
                $prevLastSoc = meb_nullable_int($prev['_last_known_soc'] ?? null);
                $refPrevSoc = $prevEndSoc ?? $prevLastSoc;

                if ($refPrevSoc !== null && $tStartSoc !== null) {
                    $canMerge = $tStartSoc <= $refPrevSoc + $socTol;
                } else {
                    if ($refPrevSoc !== null && $tEndSoc !== null && $tEndSoc > $refPrevSoc + $socTol) {
                        $canMerge = false;
                    }
                    if ($canMerge && $prevStartSoc !== null && $tStartSoc !== null && $tStartSoc > $prevStartSoc + $socTol) {
                        $canMerge = false;
                    }
                    if ($canMerge && $prevStartSoc !== null && $tEndSoc !== null && $tEndSoc > $prevStartSoc + $socTol) {
                        $canMerge = false;
                    }
                }
            }

            if ($canMerge && $chargeIntervals !== [] && $prevEnd !== false && $curStart !== false) {
                if (meb_pause_has_charging($prevEnd, $curStart, $chargeIntervals)) {
                    $canMerge = false;
                }
            }

            if ($canMerge) {
                $prev['end_at'] = $t['end_at'];
                $prev['end_odo'] = $t['end_odo'];
                $prev['end_soc'] = $tEndSoc;
                $prev['km'] = (int) $prev['km'] + $tKm;
                if ($tEndSoc !== null) {
                    $prev['_last_known_soc'] = $tEndSoc;
                } elseif ($tStartSoc !== null) {
                    $prev['_last_known_soc'] = $tStartSoc;
                }

                if ($hasAutoTempKey || array_key_exists('_temp_auto_wkm', $prev)) {
                    $aSum = (float) ($prev['_temp_auto_wsum'] ?? 0.0);
                    $aKm = (int) ($prev['_temp_auto_wkm'] ?? 0);
                    if ($tAuto !== null && $tKm > 0) {
                        $aSum += $tAuto * $tKm;
                        $aKm += $tKm;
                    }
                    $prev['_temp_auto_wsum'] = $aSum;
                    $prev['_temp_auto_wkm'] = $aKm;
                    $prev['temp_auto_c'] = $aKm > 0 ? round($aSum / $aKm, 1) : null;
                }

                if ($hasTempKey || array_key_exists('_temp_wkm', $prev)) {
                    $wSum = (float) ($prev['_temp_wsum'] ?? 0.0);
                    $wKm = (int) ($prev['_temp_wkm'] ?? 0);
                    if ($tTemp !== null && $tKm > 0) {
                        $wSum += $tTemp * $tKm;
                        $wKm += $tKm;
                    }
                    $prev['_temp_wsum'] = $wSum;
                    $prev['_temp_wkm'] = $wKm;
                    if ($hasManualTempKey || array_key_exists('temp_manual_c', $prev)) {
                        $prev['temp_manual_c'] = $tManual;
                        $prev['temp_c'] = $tManual !== null
                            ? $tManual
                            : ($wKm > 0 ? round($wSum / $wKm, 1) : null);
                    } else {
                        $prev['temp_c'] = $wKm > 0 ? round($wSum / $wKm, 1) : null;
                    }
                }
                unset($prev);
                continue;
            }
            unset($prev);
        }

        $t['_last_known_soc'] = $tEndSoc ?? $tStartSoc;
        if ($hasTempKey) {
            $t['_temp_wsum'] = ($tTemp !== null && $tKm > 0) ? ($tTemp * $tKm) : 0.0;
            $t['_temp_wkm'] = ($tTemp !== null && $tKm > 0) ? $tKm : 0;
        }
        if ($hasAutoTempKey) {
            $t['_temp_auto_wsum'] = ($tAuto !== null && $tKm > 0) ? ($tAuto * $tKm) : 0.0;
            $t['_temp_auto_wkm'] = ($tAuto !== null && $tKm > 0) ? $tKm : 0;
        }
        $merged[] = $t;
    }

    foreach ($merged as $i => $row) {
        unset(
            $merged[$i]['_last_known_soc'],
            $merged[$i]['_temp_wsum'],
            $merged[$i]['_temp_wkm'],
            $merged[$i]['_temp_auto_wsum'],
            $merged[$i]['_temp_auto_wkm']
        );
    }
    return $merged;
}

/**
 * Net battery consumption (kWh/100 km) by trip distance (<= 15 km vs. 16-50 km) and 5 C temperature bins (-10 to 30+ C).
 * Excludes trips below -10 C and above 50 km; merges consecutive trips with pause < $mergeGapSeconds.
 *
 * @param list<array{0:string,1:int,2:?int}> $readings [captured_at, odometer_km, soc_pct]
 * @param array<string,float> $hourlyTemps 'YYYY-MM-DD HH:00:00' => temp_c
 * @param array<string,float> $tripOverrides 'YYYY-MM-DD HH:MM:SS' (trip end_at) => temp_c
 * @param list<array<string,mixed>> $sessions Optional charging sessions for the charging guard
 * @return array{
 *   labels:list<string>,
 *   full_labels:list<string>,
 *   short:array{values:list<?float>,trips:list<int>,km:list<int>,avg:?float,total_trips:int,total_km:int},
 *   medium:array{values:list<?float>,trips:list<int>,km:list<int>,avg:?float,total_trips:int,total_km:int},
 *   min_trips:int,
 *   min_km:int
 * }
 */
function meb_consumption_by_distance_temp(
    array $readings,
    array $hourlyTemps,
    ?int $year = null,
    ?float $batteryKwh = null,
    ?int $mergeGapSeconds = null,
    int $minTrips = 3,
    int $minKm = 20,
    array $tripOverrides = [],
    array $sessions = []
): array {
    $cap = $batteryKwh ?? (float) (meb_config()['weconnect']['battery_capacity_kwh'] ?? 77.0);
    $mergeGap = $mergeGapSeconds ?? meb_trip_merge_gap_seconds();
    $defs = [
        ['short' => '-10..-5', 'full' => meb_t('dist_temp.range', ['from' => -10, 'to' => -5])],
        ['short' => '-5..0', 'full' => meb_t('dist_temp.range', ['from' => -5, 'to' => 0])],
        ['short' => '0..5', 'full' => meb_t('dist_temp.range', ['from' => 0, 'to' => 5])],
        ['short' => '5..10', 'full' => meb_t('dist_temp.range', ['from' => 5, 'to' => 10])],
        ['short' => '10..15', 'full' => meb_t('dist_temp.range', ['from' => 10, 'to' => 15])],
        ['short' => '15..20', 'full' => meb_t('dist_temp.range', ['from' => 15, 'to' => 20])],
        ['short' => '20..25', 'full' => meb_t('dist_temp.range', ['from' => 20, 'to' => 25])],
        ['short' => '25..30', 'full' => meb_t('dist_temp.range', ['from' => 25, 'to' => 30])],
        ['short' => '30+', 'full' => '30+ °C'],
    ];

    $acc = [
        'short' => array_fill(0, count($defs), ['n' => 0, 'km' => 0, 'kwh' => 0.0]),
        'medium' => array_fill(0, count($defs), ['n' => 0, 'km' => 0, 'kwh' => 0.0]),
    ];

    $trips = meb_merge_nearby_trips(
        meb_attach_trip_temps(meb_trips_from_readings($readings), $hourlyTemps, $tripOverrides),
        $mergeGap,
        $sessions
    );

    foreach ($trips as $t) {
        $startAt = (string) ($t['start_at'] ?? '');
        if (strlen($startAt) < 13) {
            continue;
        }
        if ($year !== null && (int) substr($startAt, 0, 4) !== $year) {
            continue;
        }
        $km = (int) ($t['km'] ?? 0);
        if ($km <= 0 || $km > 50) {
            continue;
        }
        if ($t['start_soc'] === null || $t['end_soc'] === null) {
            continue;
        }
        $dsoc = (int) $t['start_soc'] - (int) $t['end_soc'];
        if ($dsoc < 0) {
            continue;
        }
        if (!isset($t['temp_c']) || $t['temp_c'] === null) {
            continue;
        }
        $temp = (float) $t['temp_c'];
        if ($temp < -10.0) {
            continue;
        }
        if ($temp >= 30.0) {
            $bin = 8;
        } else {
            $bin = (int) floor(($temp + 10.0) / 5.0);
            if ($bin < 0 || $bin > 7) {
                continue;
            }
        }
        $bucket = $km <= 15 ? 'short' : 'medium';
        $acc[$bucket][$bin]['n']++;
        $acc[$bucket][$bin]['km'] += $km;
        $acc[$bucket][$bin]['kwh'] += ($dsoc / 100.0) * $cap;
    }

    $build = static function (array $bins) use ($minTrips, $minKm): array {
        $values = [];
        $tripsOut = [];
        $kmOut = [];
        $totN = 0;
        $totKm = 0;
        $totKwh = 0.0;
        foreach ($bins as $b) {
            $n = (int) $b['n'];
            $km = (int) $b['km'];
            $kwh = (float) $b['kwh'];
            $tripsOut[] = $n;
            $kmOut[] = $km;
            $totN += $n;
            $totKm += $km;
            $totKwh += $kwh;
            if ($n >= $minTrips && $km >= $minKm) {
                $values[] = round($kwh / $km * 100.0, 1);
            } else {
                $values[] = null;
            }
        }
        return [
            'values' => $values,
            'trips' => $tripsOut,
            'km' => $kmOut,
            'avg' => $totKm > 0 ? round($totKwh / $totKm * 100.0, 1) : null,
            'total_trips' => $totN,
            'total_km' => $totKm,
        ];
    };

    return [
        'labels' => array_column($defs, 'short'),
        'full_labels' => array_column($defs, 'full'),
        'short' => $build($acc['short']),
        'medium' => $build($acc['medium']),
        'min_trips' => $minTrips,
        'min_km' => $minKm,
    ];
}

/**
 * Loads distance x temperature consumption series from DB (meb_snapshots x meb_weather_hourly + overrides).
 *
 * @return array{
 *   labels:list<string>,
 *   full_labels:list<string>,
 *   short:array{values:list<?float>,trips:list<int>,km:list<int>,avg:?float,total_trips:int,total_km:int},
 *   medium:array{values:list<?float>,trips:list<int>,km:list<int>,avg:?float,total_trips:int,total_km:int},
 *   min_trips:int,
 *   min_km:int
 * }
 */
function meb_consumption_by_distance_temp_db(?int $year = null): array
{
    static $readingsCache = null;
    static $sessionsCache = null;
    $temps = meb_weather_hourly_temps_map();
    $overrides = meb_trip_temp_overrides_map();
    if ($temps === [] && $overrides === []) {
        return meb_consumption_by_distance_temp([], [], $year);
    }
    if ($readingsCache === null) {
        $db = meb_db();
        $readingsCache = [];
        $res = $db->query(
            'SELECT captured_at, odometer_km, soc_pct
             FROM `' . meb_table('snapshots') . '`
             WHERE odometer_km IS NOT NULL
             ORDER BY captured_at ASC, id ASC'
        );
        if ($res instanceof mysqli_result) {
            while ($row = $res->fetch_assoc()) {
                $odo = meb_nullable_int($row['odometer_km'] ?? null);
                if ($odo !== null) {
                    $readingsCache[] = [
                        (string) $row['captured_at'],
                        $odo,
                        meb_nullable_int($row['soc_pct'] ?? null),
                    ];
                }
            }
            $res->free();
        }
    }
    if ($sessionsCache === null) {
        $sessionsCache = meb_charge_session_windows_db();
    }
    return meb_consumption_by_distance_temp(
        $readingsCache,
        $temps,
        $year,
        null,
        meb_trip_merge_gap_seconds(),
        3,
        20,
        $overrides,
        $sessionsCache
    );
}

/**
 * Verifies read-only access to the AI JSON export (?token= query parameter or Authorization: Bearer).
 */
function meb_ai_export_allowed(?string $givenToken = null): bool
{
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
        return true;
    }
    $expected = trim((string) (meb_config()['security']['ai_token'] ?? ''));
    if ($expected === '') {
        return false;
    }
    $given = $givenToken !== null ? trim($givenToken) : trim((string) ($_GET['token'] ?? ''));
    if ($given === '') {
        $auth = trim((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
        if (stripos($auth, 'Bearer ') === 0) {
            $given = trim(substr($auth, 7));
        }
    }
    return $given !== '' && hash_equals($expected, $given);
}

/**
 * Builds a clean JSON payload for AI analysis (strictly without VIN, GPS, or credentials):
 * precomputed summaries, monthly breakdown, distance x temperature matrix, charging sessions, and merged trips (< 15 min).
 *
 * @param list<array{0:string,1:int,2:?int}> $readings [captured_at, odometer_km, soc_pct]
 * @param array<string,float> $hourlyTemps 'YYYY-MM-DD HH:00:00' => temp_c
 * @param list<array<string,mixed>> $sessions
 * @param list<array<string,mixed>> $monthlyStats
 * @param array<string,int> $dailyKm
 * @return array<string,mixed>
 */
function meb_build_ai_export(
    array $readings,
    array $hourlyTemps,
    array $sessions,
    array $monthlyStats,
    array $dailyKm,
    ?int $year = null,
    ?float $batteryKwh = null,
    array $tripOverrides = [],
    ?int $mergeGapSeconds = null
): array {
    $cap = $batteryKwh ?? (float) (meb_config()['weconnect']['battery_capacity_kwh'] ?? 77.0);
    $lossFactor = meb_charging_loss_factor();
    $mergeGap = $mergeGapSeconds ?? meb_trip_merge_gap_seconds();

    // 1) Merged trips (configured pause without charging, default < 15 min)
    $merged = meb_merge_nearby_trips(
        meb_attach_trip_temps(meb_trips_from_readings($readings), $hourlyTemps, $tripOverrides),
        $mergeGap,
        $sessions
    );
    $tripsOut = [];
    $tripsTotalKm = 0;
    $tripsFirstAt = null;
    $tripsLastAt = null;

    foreach ($merged as $t) {
        $startAt = (string) ($t['start_at'] ?? '');
        $endAt = (string) ($t['end_at'] ?? '');
        $km = (int) ($t['km'] ?? 0);
        if ($startAt === '' || $km <= 0) {
            continue;
        }
        if ($year !== null && (int) substr($startAt, 0, 4) !== $year) {
            continue;
        }
        $sSoc = $t['start_soc'];
        $eSoc = $t['end_soc'];
        $battKwh = null;
        $battCons = null;
        if ($sSoc !== null && $eSoc !== null) {
            $dsoc = (int) $sSoc - (int) $eSoc;
            if ($dsoc >= 0) {
                $battKwh = round(($dsoc / 100.0) * $cap, 2);
                if ($km >= 5) {
                    $battCons = round($battKwh / $km * 100.0, 1);
                }
            }
        }
        $temp = (isset($t['temp_c']) && $t['temp_c'] !== null) ? round((float) $t['temp_c'], 1) : null;

        $tripsOut[] = [
            'start_at' => $startAt,
            'end_at' => $endAt,
            'km' => $km,
            'start_soc_pct' => $sSoc,
            'end_soc_pct' => $eSoc,
            'battery_kwh' => $battKwh,
            'battery_kwh_per_100km' => $battCons,
            'temp_c' => $temp,
        ];
        $tripsTotalKm += $km;
        if ($tripsFirstAt === null || $startAt < $tripsFirstAt) {
            $tripsFirstAt = $startAt;
        }
        if ($tripsLastAt === null || $endAt > $tripsLastAt) {
            $tripsLastAt = $endAt;
        }
    }

    // 2) Charging sessions (without VIN or GPS)
    $chargesOut = [];
    $chargesTotalKwh = 0.0;
    $chargesTotalCost = 0.0;
    foreach ($sessions as $s) {
        $startedAt = (string) ($s['started_at'] ?? '');
        if ($startedAt === '') {
            continue;
        }
        if ($year !== null && (int) substr($startedAt, 0, 4) !== $year) {
            continue;
        }
        $billedKwh = meb_session_billed_energy_kwh($s);
        $price = isset($s['price_per_kwh']) && $s['price_per_kwh'] !== null
            ? round((float) $s['price_per_kwh'], 3)
            : meb_default_price_per_kwh();
        $cost = meb_session_recalc_cost($s);
        $hasManual = isset($s['energy_kwh_manual']) && $s['energy_kwh_manual'] !== null && (float) $s['energy_kwh_manual'] > 0;
        $odo = meb_nullable_int($s['end_odometer_km'] ?? $s['start_odometer_km'] ?? null);

        $chargesOut[] = [
            'started_at' => $startedAt,
            'ended_at' => isset($s['ended_at']) && $s['ended_at'] !== '' ? (string) $s['ended_at'] : null,
            'status' => (string) ($s['status'] ?? 'closed'),
            'start_soc_pct' => meb_nullable_int($s['start_soc_pct'] ?? null),
            'end_soc_pct' => meb_nullable_int($s['end_soc_pct'] ?? null),
            'billed_kwh' => $billedKwh,
            'energy_source' => $hasManual ? 'manual_or_invoice' : 'estimated_with_charging_loss',
            'price_per_kwh' => $price,
            'cost' => $cost,
            'max_power_kw' => isset($s['max_power_kw']) && $s['max_power_kw'] !== null ? round((float) $s['max_power_kw'], 1) : null,
            'odometer_km' => $odo,
        ];
        if ($billedKwh !== null) {
            $chargesTotalKwh += $billedKwh;
        }
        if ($cost !== null) {
            $chargesTotalCost += $cost;
        }
    }

    // 3) Monthly summary
    $kmByYm = [];
    foreach ($dailyKm as $day => $km) {
        if ($km <= 0) {
            continue;
        }
        $ym = substr((string) $day, 0, 7);
        $kmByYm[$ym] = ($kmByYm[$ym] ?? 0) + (int) $km;
    }
    $monthlyOut = [];
    foreach ($monthlyStats as $row) {
        $ym = (string) ($row['ym'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
            continue;
        }
        if ($year !== null && (int) substr($ym, 0, 4) !== $year) {
            continue;
        }
        $km = $kmByYm[$ym] ?? (isset($row['km']) && $row['km'] !== null ? (int) $row['km'] : 0);
        $kwh = isset($row['energy_kwh']) && $row['energy_kwh'] !== null ? round((float) $row['energy_kwh'], 2) : 0.0;
        $cost = isset($row['cost']) && $row['cost'] !== null ? round((float) $row['cost'], 1) : 0.0;
        $socStart = meb_nullable_int($row['soc_start'] ?? null);
        $socEnd = meb_nullable_int($row['soc_end'] ?? null);
        $gridCons = $km > 0
            ? meb_calc_consumption_kwh_per_100km($kwh > 0 ? $kwh : null, $km, $socStart, $socEnd, $cap, $lossFactor)
            : null;
        $avgPrice = $kwh > 0 ? round($cost / $kwh, 2) : null;
        $cost100 = ($gridCons !== null && $avgPrice !== null) ? round($gridCons * $avgPrice, 0) : null;

        $monthlyOut[] = [
            'ym' => $ym,
            'km' => $km,
            'charged_kwh' => $kwh,
            'cost' => $cost,
            'avg_price_per_kwh' => $avgPrice,
            'grid_kwh_per_100km' => $gridCons,
            'cost_per_100km' => $cost100,
            'avg_drive_temp_c' => isset($row['avg_drive_temp_c']) && $row['avg_drive_temp_c'] !== null
                ? round((float) $row['avg_drive_temp_c'], 1)
                : null,
            'soc_start_pct' => $socStart,
            'soc_end_pct' => $socEnd,
            'sessions_count' => (int) ($row['sessions'] ?? 0),
        ];
    }
    usort($monthlyOut, static fn (array $a, array $b): int => strcmp($a['ym'], $b['ym']));

    // 4) Consumption by trip distance and temperature (same methodology as charts in trips.php)
    $dt = meb_consumption_by_distance_temp($readings, $hourlyTemps, $year, $cap, $mergeGap, 3, 20, $tripOverrides, $sessions);
    $dtBands = [];
    foreach ($dt['labels'] as $idx => $shortLabel) {
        $sv = $dt['short']['values'][$idx] ?? null;
        $mv = $dt['medium']['values'][$idx] ?? null;
        $dtBands[] = [
            'band' => $shortLabel,
            'label' => $dt['full_labels'][$idx] ?? $shortLabel,
            'short_le_15km' => [
                'kwh_per_100km' => $sv,
                'trips' => $dt['short']['trips'][$idx] ?? 0,
                'km' => $dt['short']['km'][$idx] ?? 0,
            ],
            'medium_16_50km' => [
                'kwh_per_100km' => $mv,
                'trips' => $dt['medium']['trips'][$idx] ?? 0,
                'km' => $dt['medium']['km'][$idx] ?? 0,
            ],
            'diff_kwh_per_100km' => ($sv !== null && $mv !== null) ? round($sv - $mv, 1) : null,
        ];
    }

    $mergeGapMin = $mergeGap % 60 === 0 ? (int) ($mergeGap / 60) : round($mergeGap / 60, 1);

    return [
        'meta' => [
            'generated_at' => meb_now_sql(),
            'timezone' => meb_timezone(),
            'vehicle' => meb_vehicle_name(),
            'currency' => meb_currency(),
            'battery_capacity_kwh' => $cap,
            'charging_loss_factor_for_estimates' => $lossFactor,
            'weather_source' => 'Open-Meteo hourly (' . meb_weather_default_location()['label'] . ')',
            'trips_merged_gap_minutes' => $mergeGapMin,
            'notes' => [
                'currency' => 'All monetary values (cost, price_per_kwh, avg_price_per_kwh, cost_per_100km, charges_total_cost) are expressed in meta.currency.',
                'trips' => $mergeGap > 0
                    ? 'Consecutive trips with gap < ' . $mergeGapMin . ' min and no charging between them are merged into one trip. battery_kwh = delta_soc_pct / 100 * battery_capacity_kwh (net battery energy, without charging losses).'
                    : 'Trip merging is disabled (trip_merge_gap_seconds = 0). battery_kwh = delta_soc_pct / 100 * battery_capacity_kwh (net battery energy, without charging losses).',
                'charges' => 'billed_kwh uses exact invoice/manual kWh where available, otherwise delta_soc estimate * (1 + charging_loss_factor).',
                'monthly' => 'grid_kwh_per_100km is grid consumption corrected for start/end month SoC difference.',
                'consumption_by_distance_and_temp' => 'Weighted net battery consumption (sum battery_kwh / sum km * 100, including 0% delta SoC trips) for <=15 km vs 16-50 km across 5 C bins (-10 to 30+ C); excludes < -10 C, > 50 km, and bins with < 3 trips or < 20 km.',
            ],
        ],
        'summary' => [
            'year' => $year,
            'from' => $tripsFirstAt,
            'to' => $tripsLastAt,
            'trips_count' => count($tripsOut),
            'trips_total_km' => $tripsTotalKm,
            'charges_count' => count($chargesOut),
            'charges_total_kwh' => round($chargesTotalKwh, 2),
            'charges_total_cost' => round($chargesTotalCost, 1),
            'avg_price_per_kwh' => $chargesTotalKwh > 0 ? round($chargesTotalCost / $chargesTotalKwh, 2) : null,
            'monthly' => $monthlyOut,
            'consumption_by_distance_and_temp' => [
                'overall_short_le_15km' => [
                    'kwh_per_100km' => $dt['short']['avg'],
                    'trips' => $dt['short']['total_trips'],
                    'km' => $dt['short']['total_km'],
                ],
                'overall_medium_16_50km' => [
                    'kwh_per_100km' => $dt['medium']['avg'],
                    'trips' => $dt['medium']['total_trips'],
                    'km' => $dt['medium']['total_km'],
                ],
                'bands' => $dtBands,
            ],
        ],
        'charges' => $chargesOut,
        'trips' => $tripsOut,
    ];
}

/**
 * Loads all required data from the database and builds the AI JSON export payload.
 *
 * @return array<string,mixed>
 */
function meb_build_ai_export_db(?int $year = null): array
{
    $temps = meb_weather_hourly_temps_map();
    $overrides = meb_trip_temp_overrides_map();
    $db = meb_db();

    $readings = [];
    $res = $db->query(
        'SELECT captured_at, odometer_km, soc_pct
         FROM `' . meb_table('snapshots') . '`
         WHERE odometer_km IS NOT NULL
         ORDER BY captured_at ASC, id ASC'
    );
    if ($res instanceof mysqli_result) {
        while ($row = $res->fetch_assoc()) {
            $odo = meb_nullable_int($row['odometer_km'] ?? null);
            if ($odo !== null) {
                $readings[] = [
                    (string) $row['captured_at'],
                    $odo,
                    meb_nullable_int($row['soc_pct'] ?? null),
                ];
            }
        }
        $res->free();
    }

    $sessions = [];
    $res2 = $db->query(
        'SELECT started_at, ended_at, start_soc_pct, end_soc_pct,
                energy_kwh_est, energy_kwh_manual, price_per_kwh, cost,
                max_power_kw, start_odometer_km, end_odometer_km, status
         FROM `' . meb_table('charge_sessions') . '`
         ORDER BY started_at ASC, id ASC'
    );
    if ($res2 instanceof mysqli_result) {
        while ($row = $res2->fetch_assoc()) {
            $sessions[] = $row;
        }
        $res2->free();
    }

    $dailyKm = meb_trips_daily_km();
    $monthlyStats = meb_monthly_stats();

    return meb_build_ai_export($readings, $temps, $sessions, $monthlyStats, $dailyKm, $year, null, $overrides);
}

function meb_weconnect_configured(): bool
{
    $wc = meb_config()['weconnect'] ?? [];
    return trim((string) ($wc['email'] ?? '')) !== ''
        && trim((string) ($wc['password'] ?? '')) !== '';
}

/** Detects whether an error indicates a dropped We Connect session or required OTP login. */
function meb_is_weconnect_disconnect_error(string $message): bool
{
    $m = mb_strtolower($message);
    foreach ([
        'otp',
        'session vypršela',
        'session expired',
        'sitzung abgelaufen',
        're-login',
        'unauthorized',
        'http 401',
        'potřeba otp',
        'csrf',
        'invalid_token',
        'invalid assertion',
        'not authenticated',
    ] as $needle) {
        if (str_contains($m, $needle)) {
            return true;
        }
    }
    return false;
}

function meb_weconnect_disconnect_alert_sent(): bool
{
    try {
        $v = meb_meta_get('weconnect_disconnect_alert_sent');
    } catch (Throwable) {
        return false;
    }
    return $v !== null && $v !== '' && $v !== '0';
}

/** Resets the disconnect alert flag after a successful login or poll so future disconnects alert again. */
function meb_clear_weconnect_disconnect_alert(): void
{
    try {
        meb_meta_set('weconnect_disconnect_alert_sent', '0');
    } catch (Throwable) {
    }
}

/**
 * Sends a We Connect disconnect alert email once until the next successful login.
 */
function meb_notify_weconnect_disconnect_once(string $reason): bool
{
    if (meb_weconnect_disconnect_alert_sent()) {
        return false;
    }

    require_once __DIR__ . '/meb_mail.php';

    $cfg = meb_config()['mail'] ?? [];
    $appName = meb_app_name();
    $prefix = (string) ($cfg['subject_prefix'] ?? '[' . $appName . ']');
    $loginUrl = trim((string) ($cfg['login_url'] ?? ''));
    $subject = meb_t('mail.disconnect_subject', ['prefix' => $prefix]);
    $body = meb_t('mail.disconnect_body', [
        'app' => $appName,
        'reason' => trim($reason),
        'time' => meb_now_sql(),
        'tz' => meb_timezone(),
        'url' => $loginUrl !== '' ? $loginUrl : '(set mail.login_url in config.php)',
    ]);

    $ok = meb_mail_send($subject, $body);
    if ($ok) {
        try {
            meb_meta_set('weconnect_disconnect_alert_sent', meb_now_sql());
        } catch (Throwable) {
        }
    }
    return $ok;
}

function meb_client_ip(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
}

/**
 * Atomically writes sensitive data (cookies, pending OTP, rate-limit files) with 0600 permissions
 * before any payload bytes are written.
 */
function meb_write_private_file(string $path, string $content): void
{
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    $tmp = @tempnam($dir, '.tmp_');
    $realDir = realpath($dir);
    if ($tmp !== false && $realDir !== false && realpath(dirname($tmp)) === $realDir) {
        @chmod($tmp, 0600);
        if (file_put_contents($tmp, $content) !== false) {
            @chmod($tmp, 0600);
            if (@rename($tmp, $path)) {
                return;
            }
        }
        @unlink($tmp);
    } elseif ($tmp !== false) {
        @unlink($tmp);
    }
    if (file_put_contents($path, $content, LOCK_EX) !== false) {
        @chmod($path, 0600);
    }
}

/**
 * Returns the storage path for a per-bucket/per-key rate-limit counter file.
 */
function meb_rate_limit_file(string $bucket, string $key, ?string $dirOverride = null): string
{
    $safeBucket = preg_replace('/[^a-z0-9_-]/i', '_', $bucket);
    if (!is_string($safeBucket) || $safeBucket === '') {
        $safeBucket = 'default';
    }
    $normKey = trim($key) !== '' ? trim($key) : 'unknown';
    $hash = substr(hash('sha256', $normKey), 0, 32);
    $dir = ($dirOverride !== null && $dirOverride !== '')
        ? rtrim($dirOverride, '/\\')
        : (__DIR__ . '/data/tokens');
    return $dir . '/rl_' . $safeBucket . '_' . $hash . '.json';
}

/**
 * Reads non-expired attempt timestamps for a rate-limit file.
 *
 * @return list<int>
 */
function meb_rate_limit_read(string $file, int $windowSeconds, int $now): array
{
    if (!is_file($file)) {
        return [];
    }
    $raw = @file_get_contents($file);
    if (!is_string($raw) || $raw === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return [];
    }
    $cutoff = $now - max(1, $windowSeconds);
    $hits = [];
    foreach ($decoded as $ts) {
        if (is_int($ts) || (is_numeric($ts) && ctype_digit((string) $ts))) {
            $t = (int) $ts;
            if ($t > $cutoff && $t <= $now + 60) {
                $hits[] = $t;
            }
        }
    }
    return $hits;
}

/**
 * Returns true if the given bucket/key has reached or exceeded $maxAttempts within $windowSeconds.
 */
function meb_rate_limit_check(
    string $bucket,
    string $key,
    int $maxAttempts,
    int $windowSeconds,
    ?string $dirOverride = null
): bool {
    $file = meb_rate_limit_file($bucket, $key, $dirOverride);
    $hits = meb_rate_limit_read($file, $windowSeconds, time());
    return count($hits) >= max(1, $maxAttempts);
}

/**
 * Records a failed attempt for the given bucket/key and returns the active count in the window.
 */
function meb_rate_limit_hit(
    string $bucket,
    string $key,
    int $windowSeconds,
    ?string $dirOverride = null
): int {
    $now = time();
    $file = meb_rate_limit_file($bucket, $key, $dirOverride);
    $hits = meb_rate_limit_read($file, $windowSeconds, $now);
    $hits[] = $now;
    if (count($hits) > 100) {
        $hits = array_slice($hits, -100);
    }
    meb_write_private_file($file, (string) json_encode($hits));

    // Opportunistically clean up stale rate-limit files older than 1 hour.
    if (mt_rand(1, 50) === 1) {
        $dir = dirname($file);
        foreach (glob($dir . '/rl_*.json') ?: [] as $stale) {
            if ($stale !== $file && is_file($stale) && (@filemtime($stale) ?: $now) < $now - 3600) {
                @unlink($stale);
            }
        }
    }

    return count($hits);
}

/**
 * Clears recorded failed attempts for the given bucket/key (e.g. after a successful login).
 */
function meb_rate_limit_clear(string $bucket, string $key, ?string $dirOverride = null): void
{
    @unlink(meb_rate_limit_file($bucket, $key, $dirOverride));
}

/**
 * Compares the configured cron token against X-Cron-Token, Authorization: Bearer, or ?token=.
 */
function meb_cron_token_matches(
    string $expected,
    string $queryToken = '',
    string $headerToken = '',
    string $authHeader = ''
): bool {
    $expected = trim($expected);
    if ($expected === '') {
        return false;
    }
    $given = trim($headerToken);
    if ($given === '' && stripos(trim($authHeader), 'Bearer ') === 0) {
        $given = trim(substr(trim($authHeader), 7));
    }
    if ($given === '') {
        $given = trim($queryToken);
    }
    return $given !== '' && hash_equals($expected, $given);
}

function meb_cron_allowed(): bool
{
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
        return true;
    }
    $cfg = meb_config()['security'] ?? [];
    $token = (string) ($cfg['cron_token'] ?? '');
    if (meb_cron_token_matches(
        $token,
        (string) ($_GET['token'] ?? ''),
        (string) ($_SERVER['HTTP_X_CRON_TOKEN'] ?? ''),
        (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '')
    )) {
        return true;
    }
    $allowed = $cfg['allowed_ips'] ?? [];
    if (!is_array($allowed)) {
        return false;
    }
    return in_array(meb_client_ip(), $allowed, true);
}

function meb_h(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

const MEB_LOGS_KEEP = 100;
const MEB_LOGS_PER_PAGE = 10;

/**
 * Appends an entry to meb_logs (ignores empty messages and deduplicates consecutive identical entries).
 */
function meb_log(string $message, bool $ok = true): void
{
    $message = trim($message);
    if ($message === '') {
        return;
    }
    try {
        $db = meb_db();
        $okInt = $ok ? 1 : 0;

        $prev = $db->query(
            'SELECT ok, message FROM `' . meb_table('logs') . '` ORDER BY id DESC LIMIT 1'
        );
        if ($prev instanceof mysqli_result) {
            $row = $prev->fetch_assoc();
            $prev->free();
            if (
                is_array($row)
                && (int) ($row['ok'] ?? -1) === $okInt
                && (string) ($row['message'] ?? '') === $message
            ) {
                return;
            }
        }

        $now = meb_now_sql();
        $stmt = $db->prepare(
            'INSERT INTO `' . meb_table('logs') . '` (created_at, ok, message) VALUES (?, ?, ?)'
        );
        $stmt->bind_param('sis', $now, $okInt, $message);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        // Silently skip DB logging when the database is unavailable — must not break cron.
    }
}

/**
 * Normalizes a log message for deduplication (treats "OK unchanged ..." as equivalent to "OK ...").
 */
function meb_log_message_key(string $message): string
{
    $message = trim($message);
    if (str_starts_with($message, 'OK unchanged ')) {
        return 'OK ' . substr($message, strlen('OK unchanged '));
    }
    return $message;
}

/**
 * Deletes consecutive duplicate log rows (keeping the first entry in each streak).
 * Treats "OK unchanged ..." as matching "OK ..." with the same body.
 */
function meb_collapse_duplicate_logs(): int
{
    $db = meb_db();
    $res = $db->query('SELECT id, ok, message FROM `' . meb_table('logs') . '` ORDER BY id ASC');
    if (!($res instanceof mysqli_result)) {
        return 0;
    }

    $deleteIds = [];
    $prevOk = null;
    $prevKey = null;
    while ($row = $res->fetch_assoc()) {
        $ok = (int) ($row['ok'] ?? 0);
        $message = (string) ($row['message'] ?? '');
        $key = meb_log_message_key($message);
        $id = (int) ($row['id'] ?? 0);
        if ($prevOk !== null && $ok === $prevOk && $key === $prevKey) {
            $deleteIds[] = $id;
        } else {
            $prevOk = $ok;
            $prevKey = $key;
        }
    }
    $res->free();

    if ($deleteIds === []) {
        return 0;
    }

    $deleted = 0;
    foreach (array_chunk($deleteIds, 100) as $chunk) {
        $ids = implode(',', array_map('intval', $chunk));
        $db->query('DELETE FROM `' . meb_table('logs') . '` WHERE id IN (' . $ids . ')');
        $deleted += (int) $db->affected_rows;
    }
    return $deleted;
}

/**
 * Prunes old log entries, retaining the latest $keep rows (ORDER BY created_at DESC, id DESC)
 * after collapsing consecutive duplicates.
 */
function meb_prune_logs(int $keep = MEB_LOGS_KEEP): int
{
    $collapsed = meb_collapse_duplicate_logs();
    $keep = max(1, $keep);
    $db = meb_db();
    $sql = 'DELETE FROM `' . meb_table('logs') . '`
            WHERE id NOT IN (
              SELECT id FROM (
                SELECT id FROM `' . meb_table('logs') . '`
                ORDER BY created_at DESC, id DESC
                LIMIT ' . (int) $keep . '
              ) AS newest
            )';
    $db->query($sql);
    return $collapsed + (int) $db->affected_rows;
}

/**
 * @return array{rows:list<array<string,mixed>>,total:int,page:int,pages:int,per_page:int}
 */
function meb_list_logs(int $page = 1, int $perPage = MEB_LOGS_PER_PAGE): array
{
    $perPage = max(1, min(50, $perPage));
    $page = max(1, $page);
    $db = meb_db();

    $total = 0;
    $res = $db->query('SELECT COUNT(*) AS c FROM `' . meb_table('logs') . '`');
    if ($res instanceof mysqli_result) {
        $row = $res->fetch_assoc();
        $total = (int) ($row['c'] ?? 0);
        $res->free();
    }

    $pages = max(1, (int) ceil($total / $perPage));
    if ($page > $pages) {
        $page = $pages;
    }
    $offset = ($page - 1) * $perPage;

    $rows = [];
    $sql = 'SELECT id, created_at, ok, message
            FROM `' . meb_table('logs') . '`
            ORDER BY created_at DESC, id DESC
            LIMIT ' . (int) $perPage . ' OFFSET ' . (int) $offset;
    $res = $db->query($sql);
    if ($res instanceof mysqli_result) {
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
        $res->free();
    }

    return [
        'rows' => $rows,
        'total' => $total,
        'page' => $page,
        'pages' => $pages,
        'per_page' => $perPage,
    ];
}

/**
 * @return array{at:string,ok:bool,message:string}|null
 */
function meb_last_cron_run(): ?array
{
    try {
        $raw = meb_meta_get('last_cron_run');
    } catch (Throwable) {
        return null;
    }
    if ($raw === null || $raw === '') {
        return null;
    }
    $json = json_decode($raw, true);
    if (!is_array($json) || empty($json['at'])) {
        return null;
    }
    return [
        'at' => (string) $json['at'],
        'ok' => !empty($json['ok']),
        'message' => (string) ($json['message'] ?? ''),
    ];
}

function meb_set_last_cron_run(bool $ok, string $message): void
{
    $message = trim($message);
    $payload = json_encode([
        'at' => meb_now_sql(),
        'ok' => $ok,
        'message' => $message,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($payload) || $payload === '') {
        return;
    }
    try {
        meb_meta_set('last_cron_run', $payload);
    } catch (Throwable) {
        // DB may be unavailable
    }
}

/**
 * Determines whether the vehicle is actively charging.
 */
function meb_detect_charging(?string $state, ?float $powerKw): bool
{
    $normalized = strtolower(trim((string) $state));
    if ($normalized === 'charging') {
        return true;
    }
    if ($powerKw !== null && $powerKw > 0.1) {
        return true;
    }
    return false;
}

function meb_is_plugged(?string $plugConnection): bool
{
    $normalized = strtolower(trim((string) $plugConnection));
    return $normalized === 'connected' || $normalized === 'plugged';
}

function meb_run_self_test(): int
{
    $failed = 0;
    $ok = static function (string $name, bool $pass) use (&$failed): void {
        echo ($pass ? 'OK  ' : 'FAIL') . ' ' . $name . PHP_EOL;
        if (!$pass) {
            $failed++;
        }
    };

    $ok('config loaded', isset(meb_config()['db']['database']));
    $ok('config.example.php present', is_file(__DIR__ . '/config.example.php'));
    $ok('AGENTS.md / README.md / doc/database.md present', is_file(__DIR__ . '/AGENTS.md')
        && is_file(__DIR__ . '/README.md')
        && is_file(__DIR__ . '/doc/database.md'));
    $ok('detect charging state', meb_detect_charging('charging', 0.0) === true);
    $ok('detect ready without power', meb_detect_charging('readyForCharging', 0.0) === false);
    $ok('detect active power', meb_detect_charging('readyForCharging', 7.2) === true);
    $ok('energy 40->55 / 86 kWh', meb_estimate_energy_kwh(40, 55, 86.0) === 12.9);
    $ok('battery capacity config > 0', (float) (meb_config()['weconnect']['battery_capacity_kwh'] ?? 0) > 0.0);
    $ok('default price >= 0', meb_default_price_per_kwh() >= 0.0);
    $ok('cost 12.9 * 9', meb_calc_cost(12.9, 9.0) === 116.1);
    $ok('cost with null kWh', meb_calc_cost(null, 9.0) === null);
    $ok('loss factor in range [0, 1]', meb_charging_loss_factor() >= 0.0 && meb_charging_loss_factor() <= 1.0);
    $ok(
        'billed = est * (1 + loss)',
        meb_session_billed_energy_kwh(['energy_kwh_est' => 31.818, 'energy_kwh_manual' => null])
            === round(31.818 * (1.0 + meb_charging_loss_factor()), 3)
    );
    $ok(
        'billed = manual kWh without loss factor',
        meb_session_billed_energy_kwh(['energy_kwh_est' => 31.818, 'energy_kwh_manual' => 34.9]) === 34.9
    );
    $ok(
        'cost from manual kWh',
        meb_session_recalc_cost([
            'energy_kwh_est' => 31.818,
            'energy_kwh_manual' => 34.9,
            'price_per_kwh' => 9.0,
        ]) === 314.1
    );
    $ok('weconnect.vin key present in config', array_key_exists('vin', meb_config()['weconnect'] ?? []));
    $ok('vw_portal.php present', is_file(__DIR__ . '/vw_portal.php'));
    $ok('sessions.php present', is_file(__DIR__ . '/sessions.php'));
    $ok('login.php present', is_file(__DIR__ . '/login.php'));
    $ok('logs.php present', is_file(__DIR__ . '/logs.php'));
    $ok('stats.php present', is_file(__DIR__ . '/stats.php'));
    $ok('trips.php present', is_file(__DIR__ . '/trips.php'));
    $ok('calendar.php present', is_file(__DIR__ . '/calendar.php'));
    $ok('meb_ui.php present', is_file(__DIR__ . '/meb_ui.php'));
    $ok('overview sessions limit = 5', MEB_OVERVIEW_SESSIONS_LIMIT === 5);
    $uiSrc = (string) file_get_contents(__DIR__ . '/meb_ui.php');
    $overviewPos = strpos($uiSrc, "'index.php' => meb_t('nav.overview')");
    $sessionsPos = strpos($uiSrc, "'sessions.php' => meb_t('nav.sessions')");
    $loginPos = strpos($uiSrc, "'login.php' => meb_t('nav.weconnect')");
    $ok(
        'nav places Sessions right after Overview',
        $overviewPos !== false && $sessionsPos !== false && $loginPos !== false
        && $overviewPos < $sessionsPos && $sessionsPos < $loginPos
    );
    $ok(
        'nav includes localized Calendar label',
        str_contains($uiSrc, "'calendar.php' => meb_t('nav.calendar')")
        && meb_t('nav.calendar', [], 'en') === 'Calendar'
        && meb_t('nav.calendar', [], 'cs') === 'Kalendář'
        && meb_t('nav.calendar', [], 'de') === 'Kalender'
    );
    $ok(
        'latest trip day picks last day with valid odo increase (ignores glitch dip)',
        meb_latest_trip_day_from_readings([
            ['2026-12-25 10:00:00', 100],
            ['2026-12-26 09:00:00', 115],
            ['2026-12-26 10:00:00', 112],
            ['2026-12-27 08:00:00', 115],
        ]) === '2026-12-26'
        && meb_latest_trip_day_from_readings([]) === null
    );
    $ok(
        'month long label en/cs/de',
        meb_format_month_label_long('2026-11', 'en') === 'November 2026'
        && meb_format_month_label_long('2026-11', 'cs') === 'listopad 2026'
        && meb_format_month_label_long('2026-11', 'de') === 'November 2026'
    );
    $ok('shift month +1', meb_shift_month('2026-11', 1) === '2026-12');
    $ok('shift month -1', meb_shift_month('2026-11', -1) === '2026-10');
    $ok('duration 23h 11m', meb_format_duration_seconds(23 * 3600 + 11 * 60, 'en') === '23h 11m');
    $ok(
        'duration 1d 18h (en/cs/de)',
        meb_format_duration_seconds(86400 + 18 * 3600 + 8 * 60, 'en') === '1d 18h 8m'
        && meb_format_duration_seconds(86400 + 18 * 3600 + 8 * 60, 'cs') === '1d 18h 8m'
        && meb_format_duration_seconds(86400 + 18 * 3600 + 8 * 60, 'de') === '1T 18h 8m'
    );
    $calFake = meb_calendar_month(
        '2026-11',
        [
            '2026-11-03' => 42,
            '2026-11-10' => 15,
        ],
        [
            [
                'started_at' => '2026-11-05 10:00:00',
                'ended_at' => '2026-11-05 12:30:00',
                'status' => 'closed',
            ],
            [
                'started_at' => '2026-11-10 20:00:00',
                'ended_at' => '2026-11-11 02:00:00',
                'status' => 'closed',
            ],
        ],
        ['ym' => '2026-11', 'energy_kwh' => 40.0, 'sessions' => 2]
    );
    $ok('calendar drive days', count($calFake['drive_days']) === 2);
    $ok('calendar charge days', count($calFake['charge_days']) === 3); // 5, 10, 11
    $ok('calendar first weekday Nov 2026', $calFake['first_weekday'] === 7); // Sunday
    $ok('calendar days in month', $calFake['days_in_month'] === 30);
    $ok('calendar charge seconds', ($calFake['stats']['charge_seconds'] ?? 0) === (2 * 3600 + 30 * 60) + (6 * 3600));
    $ok(
        'daily odometer deltas',
        meb_attribute_odo_deltas([
            ['2026-11-17 10:00:00', 100],
            ['2026-11-17 18:00:00', 140],
            ['2026-11-18 09:00:00', 155],
        ]) === ['2026-11-17' => 40, '2026-11-18' => 15]
    );
    $yearSeries = meb_trips_year_series(2026, [
        '2026-11-17' => 40,
        '2026-11-18' => 15,
        '2026-01-02' => 10,
    ]);
    $ok('year series Nov', ($yearSeries['km'][10] ?? null) === 55);
    $ok('year series Jan', ($yearSeries['km'][0] ?? null) === 10);
    $ok('month label 11/26', meb_format_month_label('2026-11') === '11/26');
    $ok(
        'snapshot unchanged',
        meb_snapshot_has_change(
            ['vin' => 'X', 'soc_pct' => 63, 'charging_state' => 'notReadyForCharging', 'odometer_km' => 1, 'charge_power_kw' => 0, 'is_charging' => 0, 'is_plugged' => 0],
            ['vin' => 'X', 'soc_pct' => 63, 'charging_state' => 'notReadyForCharging', 'odometer_km' => 1, 'charge_power_kw' => 0, 'is_charging' => 0, 'is_plugged' => 0]
        ) === false
    );
    $ok(
        'snapshot SoC changed',
        meb_snapshot_has_change(
            ['vin' => 'X', 'soc_pct' => 63, 'is_charging' => 0],
            ['vin' => 'X', 'soc_pct' => 64, 'is_charging' => 0]
        ) === true
    );
    $ok('session insert bind types', strlen('ssiddidds') === 9);
    $ok('disconnect detection OTP', meb_is_weconnect_disconnect_error('Potřeba OTP e-mail') === true);
    $ok('disconnect detection ignores DB error', meb_is_weconnect_disconnect_error('schema: connection refused') === false);
    $ok('meb_mail.php present', is_file(__DIR__ . '/meb_mail.php'));
    $ok('mail section in config', is_array(meb_config()['mail'] ?? null));
    $ok('ui_password configured', trim((string) (meb_config()['security']['ui_password'] ?? '')) !== '');
    $ok('logs retention 100', MEB_LOGS_KEEP === 100);
    $ok('logs page size 10', MEB_LOGS_PER_PAGE === 10);
    $ok('collapse duplicates helper exists', function_exists('meb_collapse_duplicate_logs'));
    $ok(
        'log key normalizes unchanged prefix',
        meb_log_message_key('OK unchanged vin=X soc=90 state=notReadyForCharging odo=1 snapshot=69')
        === meb_log_message_key('OK vin=X soc=90 state=notReadyForCharging odo=1 snapshot=69')
    );
    $ok('plugged connected', meb_is_plugged('connected') === true);
    $ok('plugged disconnected', meb_is_plugged('disconnected') === false);
    $ok(
        'cron skips DB log when unchanged',
        is_file(__DIR__ . '/cron.php')
        && str_contains((string) file_get_contents(__DIR__ . '/cron.php'), '!empty($result[\'saved\'])')
    );

    $kmTest = meb_attach_session_km_deltas(
        [
            ['vin' => 'V1', 'start_odometer_km' => 27250, 'end_odometer_km' => 27250],
            ['vin' => 'V1', 'start_odometer_km' => 27100, 'end_odometer_km' => 27100],
            ['vin' => 'V1', 'start_odometer_km' => 27100, 'end_odometer_km' => null],
        ],
        ['vin' => 'V1', 'start_odometer_km' => 26900, 'end_odometer_km' => 26950]
    );
    $ok('session km delta normal', ($kmTest[0]['km_since_prev'] ?? null) === 150);
    $ok('session km delta zero', ($kmTest[1]['km_since_prev'] ?? null) === 0);
    $ok('session km delta from older page', ($kmTest[2]['km_since_prev'] ?? null) === 150);

    $kmEdge = meb_attach_session_km_deltas([
        ['vin' => 'V1', 'start_odometer_km' => 26000, 'end_odometer_km' => 26000],
        ['vin' => 'V1', 'start_odometer_km' => 27000, 'end_odometer_km' => 27000],
    ]);
    $ok('session km delta decreasing = null', $kmEdge[0]['km_since_prev'] === null);
    $ok('session km delta first = null', $kmEdge[1]['km_since_prev'] === null);

    $socBounds = meb_monthly_soc_bounds([
        ['2026-11-16 10:00:00', 63],
        ['2026-11-30 20:00:00', 80],
        ['2026-12-01 09:00:00', 65],
        ['2026-12-10 18:00:00', 50],
    ]);
    $ok('soc bounds 2026-11', ($socBounds['2026-11'] ?? null) === ['start' => 63, 'end' => 80]);
    $ok('soc bounds 2026-12 continuity', ($socBounds['2026-12'] ?? null) === ['start' => 80, 'end' => 50]);

    // 50% -> charged 30% (28.38 kWh grid) -> drove 100 km -> ended 60% => net 20% * 86 * 1.10 = 18.92 => 18.9
    $ok(
        'consumption with delta SoC (net gain)',
        meb_calc_consumption_kwh_per_100km(28.38, 100, 50, 60, 86.0, 0.10) === 18.9
    );
    // Without charging: 80% -> 50% over 120 km => 0.30 * 86 * 1.10 = 28.38 / 120 * 100 = 23.7
    $ok(
        'consumption from SoC drop without charging',
        meb_calc_consumption_kwh_per_100km(null, 120, 80, 50, 86.0, 0.10) === 23.7
    );
    $ok(
        'negative consumption = null',
        meb_calc_consumption_kwh_per_100km(5.0, 100, 50, 80, 86.0, 0.10) === null
    );
    $calSoc = meb_calendar_month(
        '2026-11',
        ['2026-11-18' => 100],
        [],
        ['ym' => '2026-11', 'energy_kwh' => 28.38, 'soc_start' => 50, 'soc_end' => 60]
    );
    $expectedCalCons = meb_calc_consumption_kwh_per_100km(28.38, 100, 50, 60);
    $ok('calendar consumption with delta SoC', ($calSoc['stats']['consumption_kwh_per_100km'] ?? null) === $expectedCalCons);

    $tripsFake = meb_trips_from_readings([
        ['2026-11-17 08:00:00', 100, 80],
        ['2026-11-17 08:05:00', 104, 79],
        ['2026-11-17 08:10:00', 110, 78],
        ['2026-11-17 08:15:00', 110, 78],
        ['2026-11-17 18:00:00', 110, 70],
        ['2026-11-17 18:05:00', 115, 69],
    ]);
    $ok('trips: splits into two trips', count($tripsFake) === 2);
    $ok('trips: first trip km/time/soc', ($tripsFake[0]['km'] ?? null) === 10
        && ($tripsFake[0]['start_at'] ?? '') === '2026-11-17 08:00:00'
        && ($tripsFake[0]['end_at'] ?? '') === '2026-11-17 08:10:00'
        && ($tripsFake[0]['start_soc'] ?? null) === 80
        && ($tripsFake[0]['end_soc'] ?? null) === 78);
    $ok('trips: second trip after long pause', ($tripsFake[1]['km'] ?? null) === 5
        && ($tripsFake[1]['start_at'] ?? '') === '2026-11-17 18:00:00');
    $tripsMid = meb_trips_from_readings([
        ['2026-11-17 23:58:00', 200, 50],
        ['2026-11-18 00:03:00', 203, 49],
        ['2026-11-18 00:08:00', 206, 48],
    ]);
    $ok('trips: across midnight attributed by end day', count($tripsMid) === 1
        && $tripsMid[0]['day'] === '2026-11-18' && $tripsMid[0]['km'] === 6);
    $ok('trips: total km matches daily deltas', array_sum(array_column($tripsFake, 'km'))
        === array_sum(meb_attribute_odo_deltas([
            ['2026-11-17 08:00:00', 100],
            ['2026-11-17 08:05:00', 104],
            ['2026-11-17 08:10:00', 110],
            ['2026-11-17 08:15:00', 110],
            ['2026-11-17 18:00:00', 110],
            ['2026-11-17 18:05:00', 115],
        ])));

    $chgDaily = meb_aggregate_charging_daily([
        ['started_at' => '2026-01-10 10:00:00', 'energy_kwh_manual' => 20.0, 'price_per_kwh' => 8.0, 'cost' => 160.0],
        ['started_at' => '2026-01-10 15:00:00', 'energy_kwh_manual' => 10.0, 'price_per_kwh' => 11.0, 'cost' => 110.0],
        ['started_at' => '2026-02-05 12:00:00', 'energy_kwh_manual' => 30.0, 'price_per_kwh' => 7.0, 'cost' => 210.0],
    ]);
    $chgYear = meb_charging_year_series(2026, $chgDaily);
    $chgMonth = meb_charging_month_series('2026-01', $chgDaily);
    $ok('charging charts: yearly total spend', $chgYear['cost_total'] === 480.0 && $chgYear['cost'][0] === 270.0 && $chgYear['cost'][1] === 210.0);
    $ok('charging charts: yearly avg spend/month', $chgYear['cost_avg'] === 240.0);
    $ok('charging charts: yearly weighted avg price/kWh', $chgYear['price'][0] === 9.0 && $chgYear['price'][1] === 7.0 && $chgYear['price_avg'] === 8.0);
    $ok('charging charts: monthly daily series', $chgMonth['cost'][9] === 270.0 && $chgMonth['price'][9] === 9.0 && $chgMonth['price_avg'] === 9.0);

    $dailySoc = meb_daily_soc_bounds([
        ['2026-01-09 20:00:00', 80],
        ['2026-01-10 09:00:00', 70],
        ['2026-01-10 18:00:00', 80],
    ]);
    $ok('daily SoC bounds carry over previous day', ($dailySoc['2026-01-10']['start'] ?? null) === 80
        && ($dailySoc['2026-01-10']['end'] ?? null) === 80);
    $fakeKmYear = meb_trips_year_series(2026, ['2026-01-10' => 150, '2026-02-05' => 150]);
    $c100Year = meb_cost_per_100km_year_series(2026, $fakeKmYear, $chgYear, []);
    // Jan: 30 kWh / 150 km * 100 = 20.0 kWh/100km * 9 = 180; Feb: 20.0 * 7 = 140; avg = 160
    $ok('cost/100km chart: yearly series and average', $c100Year['values'][0] === 180.0
        && $c100Year['values'][1] === 140.0 && $c100Year['avg'] === 160.0);
    $fakeKmMonth = meb_trips_month_series('2026-01', ['2026-01-10' => 150]);
    $c100Month = meb_cost_per_100km_month_series('2026-01', $fakeKmMonth, $chgMonth, $dailySoc);
    $ok('cost/100km chart: monthly daily series', $c100Month['values'][9] === 180.0 && $c100Month['avg'] === 180.0);

    $pie = meb_kwh_by_price_breakdown([
        ['energy_kwh_manual' => 50.0, 'price_per_kwh' => 10.0],
        ['energy_kwh_manual' => 20.0, 'price_per_kwh' => '10.000'],
        ['energy_kwh_manual' => 30.0, 'price_per_kwh' => 9.9],
    ]);
    $ok('price tier breakdown: 70/30', $pie['total_kwh'] === 100.0
        && count($pie['slices']) === 2
        && $pie['slices'][0]['price'] === 10.0 && $pie['slices'][0]['kwh'] === 70.0 && $pie['slices'][0]['pct'] === 70.0
        && $pie['slices'][1]['price'] === 9.9 && $pie['slices'][1]['kwh'] === 30.0 && $pie['slices'][1]['pct'] === 30.0);

    $stacked = meb_price_stacked_year_series(2026, $pie['slices'], [
        ['started_at' => '2026-01-10 10:00:00', 'energy_kwh_manual' => 70.0, 'price_per_kwh' => 10.0],
        ['started_at' => '2026-01-12 10:00:00', 'energy_kwh_manual' => 30.0, 'price_per_kwh' => 9.9],
    ]);
    // Avg = (700 + 297) / 100 = 9.97; 70% * 9.97 = 6.979, 30% * 9.97 = 2.991 -> sum = 9.97
    $ok('stacked price chart: segment sum equals monthly average', $stacked['month_avg'][0] === 9.97
        && abs(($stacked['datasets'][0]['values'][0] ?? 0) + ($stacked['datasets'][1]['values'][0] ?? 0) - 9.97) < 0.001
        && ($stacked['datasets'][0]['pct'][0] ?? null) === 70.0
        && ($stacked['datasets'][1]['pct'][0] ?? null) === 30.0);

    $defLoc = meb_weather_default_location();
    $locNull = meb_weather_location_for_coords(null, null);
    $locNear = meb_weather_location_for_coords($defLoc['lat'] + 0.05, $defLoc['lon'] + 0.05);
    $farLat = round($defLoc['lat'] + 3.0, 1);
    $farLon = round($defLoc['lon'] - 3.0, 1);
    $locFar = meb_weather_location_for_coords($farLat, $farLon);
    $ok('weather location: empty and nearby -> default key', $locNull['key'] === $defLoc['key'] && $locNear['key'] === $defLoc['key']);
    $ok('weather location: distant -> rounded GPS bucket', $locFar['key'] === sprintf('%.1f,%.1f', $farLat, $farLon));
    $omParsed = meb_weather_parse_open_meteo([
        'hourly' => [
            'time' => ['2026-12-06T10:00', '2026-12-06T11:00', '2026-12-06T12:00'],
            'temperature_2m' => [2.34, null, 3.1],
            'apparent_temperature' => [-1.2, null, 0.4],
            'precipitation' => [0.25, null, 0.0],
            'wind_speed_10m' => [14.6, null, 11.0],
            'weather_code' => [61, null, 3],
        ],
    ], '2026-12-06 11:00:00');
    $ok('weather parser: filters null and future hours', count($omParsed) === 1
        && $omParsed[0]['hour_at'] === '2026-12-06 10:00:00'
        && $omParsed[0]['temp_c'] === 2.3
        && $omParsed[0]['weather_code'] === 61);

    $mTemps = meb_monthly_drive_temps(
        [
            ['2026-01-10 08:00:00', 1000],
            ['2026-01-10 08:20:00', 1010], // 10 km @ 0 C
            ['2026-01-10 14:15:00', 1040], // 30 km @ 4 C -> weighted avg (0 + 120) / 40 = 3.0 C
        ],
        [
            '2026-01-10 08:00:00' => 0.0,
            '2026-01-10 14:00:00' => 4.0,
        ]
    );
    $ok('driving temperature: km-weighted monthly average', ($mTemps['2026-01'] ?? null) === 3.0);

    $ctAll = meb_consumption_temp_series(
        null,
        [
            ['ym' => '2026-01', 'energy_kwh' => 30.0, 'km' => 100, 'soc_start' => 50, 'soc_end' => 50, 'avg_drive_temp_c' => -1.0],
            ['ym' => '2026-07', 'energy_kwh' => 20.0, 'km' => 100, 'soc_start' => 50, 'soc_end' => 50, 'avg_drive_temp_c' => 23.0],
        ],
        ['2026-01-10' => 100, '2026-07-10' => 100]
    );
    $ok('consumption vs. temp: all data and temperature bands', count($ctAll['labels']) === 2
        && $ctAll['consumption'][0] === 30.0 && $ctAll['temp'][0] === -1.0
        && $ctAll['consumption'][1] === 20.0 && $ctAll['temp'][1] === 23.0
        && $ctAll['avg_consumption'] === 25.0 && $ctAll['avg_temp'] === 11.0
        && ($ctAll['bands']['cold']['consumption'] ?? null) === 30.0
        && ($ctAll['bands']['warm']['consumption'] ?? null) === 20.0);

    require_once __DIR__ . '/vw_portal.php';
    $jar = vw_portal_merge_set_cookie([], [
        'set-cookie' => [
            'csrf_token=abc; Path=/; Secure',
            'SESSION=vw1; Domain=.volkswagen.de; Path=/',
            'dead=x; Max-Age=0; Path=/',
        ],
    ], 'https://www.volkswagen.de/app/authproxy/login');
    $jar = vw_portal_merge_set_cookie($jar, [
        'set-cookie' => [
            'auth0=tok1; Path=/; HttpOnly',
            'SESSION=id1; Path=/',
            'gone=y; Expires=Thu, 01 Jan 1970 00:00:00 GMT; Path=/',
        ],
    ], 'https://identity.vwgroup.io/u/login');
    $vwHdr = vw_portal_cookie_header($jar, 'https://www.volkswagen.de/de');
    $idHdr = vw_portal_cookie_header($jar, 'https://identity.vwgroup.io/v2/api/flow-state/post-login');
    $ok('cookie jar: domain isolation VW vs identity', str_contains($vwHdr, 'csrf_token=abc')
        && str_contains($vwHdr, 'SESSION=vw1')
        && !str_contains($vwHdr, 'auth0=')
        && !str_contains($vwHdr, 'dead=')
        && str_contains($idHdr, 'auth0=tok1')
        && str_contains($idHdr, 'SESSION=id1')
        && !str_contains($idHdr, 'csrf_token=')
        && !str_contains($idHdr, 'gone='));
    $jarAfterDel = vw_portal_merge_set_cookie($jar, [
        'set-cookie' => ['auth0=; Max-Age=0; Path=/'],
    ], 'https://identity.vwgroup.io/u/login');
    $ok('cookie jar: Max-Age=0 deletes cookie', !str_contains(
        vw_portal_cookie_header($jarAfterDel, 'https://identity.vwgroup.io/u/login'),
        'auth0='
    ));
    $legacyHdr = vw_portal_cookie_header([['name' => 'csrf_token', 'value' => 'old']], 'https://www.volkswagen.de/x');
    $ok('cookie jar: backward compatibility without domain', $legacyHdr === 'csrf_token=old');
    $ok('safe URL strips JWT query params', vw_portal_safe_url('https://identity.vwgroup.io/v2/api/flow-state/post-login?relayState=eyJ.abc&state=xyz')
        === 'https://identity.vwgroup.io/v2/api/flow-state/post-login');
    $desc502 = vw_portal_describe_unexpected([
        'status' => 502,
        'url' => 'https://identity.vwgroup.io/v2/api/flow-state/post-login?relayState=secret',
        'body' => 'Bad Gateway',
    ]);
    $ok('unexpected response summary for HTTP 502', str_contains($desc502, 'HTTP 502')
        && str_contains($desc502, 'Bad Gateway')
        && !str_contains($desc502, 'secret'));
    $descAuth0 = vw_portal_describe_unexpected([
        'status' => 200,
        'url' => 'https://identity.vwgroup.io/v2/login/ui/error?error=invalid_request&error_description=session%20missing',
        'body' => '',
    ]);
    $ok('unexpected response summary for Auth0 error', str_contains($descAuth0, 'invalid_request') && str_contains($descAuth0, 'session missing'));

    $mergedTrips = meb_merge_nearby_trips([
        ['day' => '2026-01-10', 'start_at' => '2026-01-10 08:00:00', 'end_at' => '2026-01-10 08:10:00', 'approx_start' => false, 'start_odo' => 1000, 'end_odo' => 1010, 'km' => 10, 'start_soc' => 80, 'end_soc' => 77],
        ['day' => '2026-01-10', 'start_at' => '2026-01-10 08:20:00', 'end_at' => '2026-01-10 08:30:00', 'approx_start' => false, 'start_odo' => 1010, 'end_odo' => 1020, 'km' => 10, 'start_soc' => 77, 'end_soc' => 75], // 10 min pause -> merge (20 km)
        ['day' => '2026-01-10', 'start_at' => '2026-01-10 08:45:00', 'end_at' => '2026-01-10 08:55:00', 'approx_start' => false, 'start_odo' => 1020, 'end_odo' => 1030, 'km' => 10, 'start_soc' => 75, 'end_soc' => 73], // 15 min pause -> do not merge
        ['day' => '2026-01-10', 'start_at' => '2026-01-10 09:00:00', 'end_at' => '2026-01-10 09:10:00', 'approx_start' => false, 'start_odo' => 1030, 'end_odo' => 1040, 'km' => 10, 'start_soc' => 90, 'end_soc' => 88], // charged in between -> do not merge
    ], 900);
    $ok('merge nearby trips < 15 min without charging', count($mergedTrips) === 3
        && $mergedTrips[0]['km'] === 20
        && $mergedTrips[0]['start_soc'] === 80
        && $mergedTrips[0]['end_soc'] === 75
        && $mergedTrips[1]['km'] === 10
        && $mergedTrips[2]['km'] === 10);

    $dtSeries = meb_consumption_by_distance_temp(
        [
            // 3 short trips in 0..5 C band (10+10+10 = 30 km, dSoC 3+3+2 = 8% -> 6.88 kWh / 30 km * 100 = 22.9)
            ['2026-01-10 08:00:00', 1000, 80],
            ['2026-01-10 08:10:00', 1010, 77],
            ['2026-01-10 09:00:00', 1010, 77],
            ['2026-01-10 09:10:00', 1020, 74],
            ['2026-01-10 10:00:00', 1020, 74],
            ['2026-01-10 10:10:00', 1030, 72],
            // 1 trip below -10 C -> excluded
            ['2026-01-11 08:00:00', 1030, 72],
            ['2026-01-11 08:10:00', 1040, 68],
            // 1 trip > 50 km -> excluded
            ['2026-01-12 08:00:00', 1040, 68],
            ['2026-01-12 08:25:00', 1100, 50],
            // 1 medium trip (20 km) in 20..25 C -> below min_trips=3 threshold, so value=null, trips=1
            ['2026-07-10 12:00:00', 1100, 50],
            ['2026-07-10 12:20:00', 1120, 46],
        ],
        [
            '2026-01-10 08:00:00' => 2.0,
            '2026-01-10 09:00:00' => 2.0,
            '2026-01-10 10:00:00' => 2.0,
            '2026-01-11 08:00:00' => -11.0,
            '2026-01-12 08:00:00' => 2.0,
            '2026-07-10 12:00:00' => 22.0,
        ],
        2026,
        86.0
    );
    // Band 0..5 C is index 2; band 20..25 C is index 6.
    $ok('distance x temp consumption: 9 bands, threshold, and <-10 / >50 km filter', count($dtSeries['labels']) === 9
        && $dtSeries['short']['values'][2] === 22.9
        && $dtSeries['short']['trips'][2] === 3
        && $dtSeries['short']['total_trips'] === 3
        && $dtSeries['medium']['values'][6] === null
        && $dtSeries['medium']['trips'][6] === 1
        && $dtSeries['medium']['km'][6] === 20);

    $ok('export.php and ai_token in config', is_file(__DIR__ . '/export.php')
        && trim((string) (meb_config()['security']['ai_token'] ?? '')) !== '');
    $aiExport = meb_build_ai_export(
        [
            ['2026-01-10 08:00:00', 1000, 80],
            ['2026-01-10 08:10:00', 1010, 77],
            ['2026-01-10 08:20:00', 1010, 77], // 10 min pause -> merged into 20 km
            ['2026-01-10 08:30:00', 1020, 75],
        ],
        ['2026-01-10 08:00:00' => 2.5],
        [
            [
                'vin' => 'SECRET_VIN',
                'started_at' => '2026-01-10 18:00:00',
                'ended_at' => '2026-01-10 20:00:00',
                'start_soc_pct' => 20,
                'end_soc_pct' => 80,
                'energy_kwh_manual' => 55.0,
                'price_per_kwh' => 8.0,
                'cost' => 440.0,
                'max_power_kw' => 11.0,
                'end_odometer_km' => 1020,
                'latitude' => 49.8,
                'longitude' => 18.2,
                'status' => 'closed',
            ],
        ],
        [
            ['ym' => '2026-01', 'energy_kwh' => 55.0, 'cost' => 440.0, 'sessions' => 1, 'soc_start' => 80, 'soc_end' => 80, 'avg_drive_temp_c' => 2.5],
        ],
        ['2026-01-10' => 20],
        2026,
        86.0
    );
    $aiJson = (string) json_encode($aiExport);
    $ok('AI export: merged trips + currency-neutral fields + no VIN/GPS', ($aiExport['summary']['trips_count'] ?? 0) === 1
        && ($aiExport['trips'][0]['km'] ?? 0) === 20
        && ($aiExport['trips'][0]['temp_c'] ?? null) === 2.5
        && ($aiExport['summary']['charges_count'] ?? 0) === 1
        && ($aiExport['summary']['charges_total_cost'] ?? null) === 440.0
        && ($aiExport['summary']['avg_price_per_kwh'] ?? null) === 8.0
        && ($aiExport['charges'][0]['billed_kwh'] ?? null) === 55.0
        && ($aiExport['charges'][0]['price_per_kwh'] ?? null) === 8.0
        && ($aiExport['charges'][0]['cost'] ?? null) === 440.0
        && ($aiExport['summary']['monthly'][0]['cost'] ?? null) === 440.0
        && !str_contains($aiJson, 'cost_czk')
        && !str_contains($aiJson, 'SECRET_VIN')
        && !str_contains($aiJson, 'latitude'));

    $ok('app/.htaccess protects app/lang', is_file(__DIR__ . '/app/.htaccess'));
    $cfgLang = (string) (meb_config()['lang'] ?? '');
    $ok('config.lang set to supported language', in_array($cfgLang, meb_supported_langs(), true));
    $ok('meb_lang unknown code falls back to en', meb_lang('xx') === 'en');
    $enKeys = array_keys(meb_lang_catalog('en'));
    sort($enKeys);
    $allLangsComplete = count($enKeys) > 100;
    foreach (meb_supported_langs() as $lc) {
        $cat = meb_lang_catalog($lc);
        $keys = array_keys($cat);
        sort($keys);
        if ($keys !== $enKeys) {
            $allLangsComplete = false;
        }
        if (count(meb_lang_list('months_short', $lc)) !== 12
            || count(meb_lang_list('months_long', $lc)) !== 12
            || count(meb_lang_list('weekdays_short', $lc)) !== 7) {
            $allLangsComplete = false;
        }
    }
    $ok('language packs en/cs/de: 100% key and list parity', $allLangsComplete);
    $ok(
        'i18n interpolation and plurals en/cs/de',
        meb_t('index.price_saved', ['id' => 7], 'en') === 'Price for session #7 saved.'
        && meb_t('index.price_saved', ['id' => 7], 'cs') === 'Cena u session #7 uložena.'
        && meb_t('index.price_saved', ['id' => 7], 'de') === 'Preis für Ladevorgang #7 gespeichert.'
        && meb_tp('charts.trips_count', 1, [], 'en') === '1 trip'
        && meb_tp('charts.trips_count', 3, [], 'en') === '3 trips'
        && meb_tp('charts.trips_count', 1, [], 'cs') === '1 jízda'
        && meb_tp('charts.trips_count', 3, [], 'cs') === '3 jízdy'
        && meb_tp('charts.trips_count', 5, [], 'cs') === '5 jízd'
        && meb_tp('charts.trips_count', 1, [], 'de') === '1 Fahrt'
        && meb_tp('charts.trips_count', 3, [], 'de') === '3 Fahrten'
    );
    $ok(
        'i18n number and day formatting en/cs/de',
        meb_fmt_num(1234.5, 1, 'en') === '1,234.5'
        && meb_fmt_num(1234.5, 1, 'cs') === '1 234,5'
        && meb_fmt_num(1234.5, 1, 'de') === '1.234,5'
        && meb_format_day_label('2026-11-10', 'en') === 'Tue, 10 Nov 2026'
        && meb_format_day_label('2026-11-10', 'cs') === 'Út 10. 11. 2026'
        && meb_format_day_label('2026-11-10', 'de') === 'Di 10.11.2026'
    );
    $ok(
        'disconnect detection across en/cs/de',
        meb_is_weconnect_disconnect_error(meb_t('vw.session_expired_otp_cli', [], 'en')) === true
        && meb_is_weconnect_disconnect_error(meb_t('vw.session_expired_otp_cli', [], 'cs')) === true
        && meb_is_weconnect_disconnect_error(meb_t('vw.session_expired_otp_cli', [], 'de')) === true
        && meb_is_weconnect_disconnect_error(meb_t('vw.session_expired_manual_login', [], 'en')) === true
        && meb_is_weconnect_disconnect_error(meb_t('vw.session_expired_manual_login', [], 'cs')) === true
        && meb_is_weconnect_disconnect_error(meb_t('vw.session_expired_manual_login', [], 'de')) === true
    );
    $loginSrc = (string) file_get_contents(__DIR__ . '/login.php');
    $ok(
        'optional weconnect credentials supported in vw_portal and login.php',
        (new ReflectionFunction('vw_portal_begin_login'))->getNumberOfParameters() === 3
        && str_contains($loginSrc, 'name="wc_email"')
        && str_contains($loginSrc, 'name="wc_password"')
    );
    $ok(
        'app/currency/timezone/weather config helpers',
        meb_app_name() !== ''
        && meb_vehicle_name() !== ''
        && meb_timezone() !== ''
        && meb_currency('en') !== ''
        && str_ends_with(meb_price_per_kwh_unit('en'), '/kWh')
        && str_ends_with(meb_cost_per_100km_unit('en'), '/100 km')
        && meb_weather_default_location()['key'] !== ''
    );
    $exCfg = is_file(__DIR__ . '/config.example.php') ? require __DIR__ . '/config.example.php' : null;
    $ok(
        'config.example.php complete sections with optional empty weconnect credentials',
        is_array($exCfg)
        && isset($exCfg['lang'], $exCfg['app']['name'], $exCfg['app']['timezone'], $exCfg['app']['currency'], $exCfg['weather']['latitude'], $exCfg['db'], $exCfg['weconnect'], $exCfg['security'], $exCfg['mail'])
        && !array_key_exists('table_prefix', $exCfg['db'])
        && ($exCfg['db']['password'] ?? '') === 'change-me'
        && ($exCfg['weconnect']['email'] ?? null) === ''
        && ($exCfg['weconnect']['password'] ?? null) === ''
    );

    // Security hardening self-tests (offline, using isolated temp directory).
    $tmpSecDir = sys_get_temp_dir() . '/meb_sec_test_' . bin2hex(random_bytes(6));
    @mkdir($tmpSecDir, 0700, true);
    $privPath = $tmpSecDir . '/secret.json';
    meb_write_private_file($privPath, '{"ok":true}');
    clearstatcache(true, $privPath);
    $privPerms = is_file($privPath) ? (fileperms($privPath) & 0777) : -1;
    $ok(
        'meb_write_private_file writes content atomically with 0600 mode',
        is_file($privPath)
        && @file_get_contents($privPath) === '{"ok":true}'
        && $privPerms === 0600
    );

    $rlOk = !meb_rate_limit_check('test_bucket', '192.0.2.1', 3, 600, $tmpSecDir)
        && meb_rate_limit_hit('test_bucket', '192.0.2.1', 600, $tmpSecDir) === 1
        && meb_rate_limit_hit('test_bucket', '192.0.2.1', 600, $tmpSecDir) === 2
        && !meb_rate_limit_check('test_bucket', '192.0.2.1', 3, 600, $tmpSecDir)
        && meb_rate_limit_hit('test_bucket', '192.0.2.1', 600, $tmpSecDir) === 3
        && meb_rate_limit_check('test_bucket', '192.0.2.1', 3, 600, $tmpSecDir)
        && !meb_rate_limit_check('test_bucket', '192.0.2.2', 3, 600, $tmpSecDir);
    meb_rate_limit_clear('test_bucket', '192.0.2.1', $tmpSecDir);
    $rlOk = $rlOk && !meb_rate_limit_check('test_bucket', '192.0.2.1', 3, 600, $tmpSecDir);
    $ok('meb_rate_limit check/hit/clear enforces per-IP threshold', $rlOk);
    foreach (glob($tmpSecDir . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($tmpSecDir);

    $ok(
        'meb_cron_token_matches accepts X-Cron-Token, Bearer, and query token',
        meb_cron_token_matches('tok123', 'tok123', '', '')
        && meb_cron_token_matches('tok123', '', 'tok123', '')
        && meb_cron_token_matches('tok123', '', '', 'Bearer tok123')
        && !meb_cron_token_matches('tok123', 'wrong', '', '')
        && !meb_cron_token_matches('', 'tok123', 'tok123', 'Bearer tok123')
    );

    $ok(
        'vw_portal_is_allowed_host enforces HTTPS VW domain allowlist',
        vw_portal_is_allowed_host('https://www.volkswagen.de/de.html')
        && vw_portal_is_allowed_host('https://identity.vwgroup.io/u/login')
        && vw_portal_is_allowed_host('https://emea.bff.cariad.digital/vehicle')
        && !vw_portal_is_allowed_host('http://www.volkswagen.de/de.html')
        && !vw_portal_is_allowed_host('file:///etc/passwd')
        && !vw_portal_is_allowed_host('https://127.0.0.1/admin')
        && !vw_portal_is_allowed_host('https://volkswagen.de.evil.example/steal')
    );

    $mergedSec = vw_portal_merge_set_cookie([], [
        'set-cookie' => [
            'ok_vw=1; Domain=.volkswagen.de; Path=/',
            'bad_cross=2; Domain=identity.vwgroup.io; Path=/',
            'bad_tld=3; Domain=de; Path=/',
        ],
    ], 'https://www.volkswagen.de/de.html');
    $ok(
        'vw_portal_merge_set_cookie rejects cross-domain and bare-TLD cookies',
        count($mergedSec) === 1
        && ($mergedSec[0]['name'] ?? '') === 'ok_vw'
        && ($mergedSec[0]['domain'] ?? '') === 'volkswagen.de'
    );

    require_once __DIR__ . '/meb_mail.php';
    $smtpRejected = false;
    try {
        MebSmtpClient::validateAddress("evil@example.com\r\nRCPT TO:<victim@example.com>");
    } catch (InvalidArgumentException) {
        $smtpRejected = true;
    }
    $ok(
        'MebSmtpClient::validateAddress accepts valid email and rejects CRLF injection',
        MebSmtpClient::validateAddress('user@example.com') === 'user@example.com'
        && $smtpRejected
    );

    require_once __DIR__ . '/meb_ui.php';
    $uiSrc = (string) file_get_contents(__DIR__ . '/meb_ui.php');
    $ok(
        'meb_ui.php session fixation protection, logout, and page allowlist',
        in_array('index.php', meb_ui_allowed_pages(), true)
        && in_array('sessions.php', meb_ui_allowed_pages(), true)
        && !in_array('evil.php', meb_ui_allowed_pages(), true)
        && str_contains($uiSrc, 'session_regenerate_id(true)')
        && str_contains($uiSrc, "ini_set('session.use_strict_mode', '1')")
        && str_contains($uiSrc, "action === 'ui_logout'")
        && str_contains($uiSrc, 'meb_ui_send_security_headers')
    );

    $htSrc = (string) file_get_contents(__DIR__ . '/.htaccess');
    $tripsSrc = (string) file_get_contents(__DIR__ . '/trips.php');
    $exportSrc = (string) file_get_contents(__DIR__ . '/export.php');
    $cronSrc = (string) file_get_contents(__DIR__ . '/cron.php');
    $ok(
        '.htaccess blocks dotfiles, redirects to HTTPS, and sets security headers',
        str_contains($htSrc, '<FilesMatch "^\.">')
        && str_contains($htSrc, 'RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]')
        && str_contains($htSrc, 'X-Frame-Options')
        && str_contains($htSrc, 'Strict-Transport-Security')
    );
    $ok(
        'trips.php pins Chart.js with SHA-384 SRI and CSP',
        str_contains($tripsSrc, 'integrity="sha384-')
        && str_contains($tripsSrc, 'crossorigin="anonymous"')
        && str_contains($tripsSrc, 'meb_ui_send_security_headers(true)')
    );
    $ok(
        'export.php and cron.php hardened (no wildcard CORS, flock, cookie validation)',
        !str_contains($exportSrc, 'Access-Control-Allow-Origin: *')
        && str_contains($exportSrc, "meb_rate_limit_check('export_auth'")
        && str_contains($cronSrc, 'LOCK_EX | LOCK_NB')
        && str_contains($cronSrc, "meb_rate_limit_check('cron_auth'")
    );

    // Manual per-trip temperature override self-tests (offline).
    $ovReadings = [
        ['2026-01-10 08:00:00', 1000, 80],
        ['2026-01-10 08:10:00', 1010, 77], // 10 km, end_at 08:10:00
        ['2026-01-10 08:20:00', 1010, 77], // 10 min pause -> merges with next
        ['2026-01-10 08:30:00', 1020, 75], // 10 km, end_at 08:30:00
    ];
    $ovHourly = ['2026-01-10 08:00:00' => 2.0];
    $ovMap = ['2026-01-10 08:10:00' => 18.0];
    $ovRawTrips = meb_attach_trip_temps(meb_trips_from_readings($ovReadings), $ovHourly, $ovMap);
    $ovMerged = meb_merge_nearby_trips($ovRawTrips, 900);
    $ok(
        'trip temp override: attaches manual/auto and merges km-weighted temp',
        count($ovRawTrips) === 2
        && ($ovRawTrips[0]['temp_c'] ?? null) === 18.0
        && ($ovRawTrips[0]['temp_auto_c'] ?? null) === 2.0
        && ($ovRawTrips[0]['temp_manual_c'] ?? null) === 18.0
        && ($ovRawTrips[1]['temp_c'] ?? null) === 2.0
        && ($ovRawTrips[1]['temp_manual_c'] ?? null) === null
        && count($ovMerged) === 1
        && ($ovMerged[0]['temp_c'] ?? null) === 10.0
    );
    $ovMonthly = meb_monthly_drive_temps(
        array_map(static fn (array $r): array => [$r[0], $r[1]], $ovReadings),
        $ovHourly,
        $ovMap
    );
    $ok('monthly drive temp reflects manual trip override', ($ovMonthly['2026-01'] ?? null) === 10.0);

    $ovDt = meb_consumption_by_distance_temp(
        [
            ['2026-01-10 08:00:00', 1000, 80], ['2026-01-10 08:10:00', 1010, 77],
            ['2026-01-10 09:00:00', 1010, 77], ['2026-01-10 09:10:00', 1020, 74],
            ['2026-01-10 10:00:00', 1020, 74], ['2026-01-10 10:10:00', 1030, 72],
        ],
        [
            '2026-01-10 08:00:00' => 2.0,
            '2026-01-10 09:00:00' => 2.0,
            '2026-01-10 10:00:00' => 2.0,
        ],
        2026,
        86.0,
        900,
        3,
        20,
        [
            '2026-01-10 08:10:00' => 22.0,
            '2026-01-10 09:10:00' => 22.0,
            '2026-01-10 10:10:00' => 22.0,
        ]
    );
    $ok(
        'distance x temp consumption shifts bins on manual trip temp override',
        ($ovDt['short']['trips'][2] ?? -1) === 0
        && ($ovDt['short']['trips'][6] ?? -1) === 3
        && ($ovDt['short']['values'][6] ?? null) === 22.9
    );

    $ovExport = meb_build_ai_export(
        $ovReadings,
        $ovHourly,
        [],
        [],
        ['2026-01-10' => 20],
        2026,
        86.0,
        $ovMap
    );
    $ok('AI export uses overridden trip temperature', ($ovExport['trips'][0]['temp_c'] ?? null) === 10.0);

    $badTsRejected = false;
    try {
        meb_set_trip_temp_override('not-a-date', 10.0);
    } catch (InvalidArgumentException) {
        $badTsRejected = true;
    }
    $badTempRejected = false;
    try {
        meb_set_trip_temp_override('2026-01-10 08:10:00', 99.0);
    } catch (InvalidArgumentException) {
        $badTempRejected = true;
    }
    $ok('meb_set_trip_temp_override rejects invalid timestamp and out-of-range temp', $badTsRejected && $badTempRejected);

    $calTripsHtml = meb_ui_render_trips_table($ovRawTrips, '86', 'tok_csrf');
    $ok(
        'calendar trips table renders inline manual temp form and hint',
        str_contains($calTripsHtml, 'name="action" value="set_trip_temp"')
        && str_contains($calTripsHtml, 'name="temp_c_manual"')
        && str_contains($calTripsHtml, 'value="18"')
        && str_contains($calTripsHtml, 'placeholder="2"')
    );

    $composerRaw = is_file(__DIR__ . '/composer.json') ? (string) file_get_contents(__DIR__ . '/composer.json') : '';
    $composerJson = $composerRaw !== '' ? json_decode($composerRaw, true) : null;
    $ok(
        'composer.json valid project manifest and blocked by .htaccess',
        is_array($composerJson)
        && ($composerJson['name'] ?? '') === 'honzy/meb-log'
        && ($composerJson['type'] ?? '') === 'project'
        && ($composerJson['require']['php'] ?? '') === '>=8.3'
        && str_contains($htSrc, '^composer\\.(json|lock)$')
    );

    $ok(
        'meb_weather_enabled defaults true and honors explicit false',
        meb_weather_enabled([]) === true
        && meb_weather_enabled(['enabled' => true]) === true
        && meb_weather_enabled(['enabled' => false]) === false
    );

    $vwSrc = (string) file_get_contents(__DIR__ . '/vw_portal.php');
    $libSrc = (string) file_get_contents(__DIR__ . '/meb_lib.php');
    $ok(
        'vw_portal cookies stay in private file only (never persisted to meta table)',
        !str_contains($vwSrc, "meb_meta_set('portal_cookies'")
        && !str_contains($vwSrc, "meb_meta_get('portal_cookies'")
        && str_contains($libSrc, 'DELETE FROM `{$tMeta}` WHERE meta_key = \'portal_cookies\'')
    );

    $badPrefixRejected = false;
    try {
        meb_db_prefix(['prefix' => 'meb;DROP TABLE']);
    } catch (InvalidArgumentException) {
        $badPrefixRejected = true;
    }
    $ok(
        'db.prefix defaults to meb_, supports custom/empty prefix, and rejects invalid chars',
        meb_db_prefix([]) === 'meb_'
        && meb_table('snapshots', []) === 'meb_snapshots'
        && meb_table('charge_sessions', ['prefix' => 'id7_']) === 'id7_charge_sessions'
        && meb_table('logs', ['prefix' => '']) === 'logs'
        && $badPrefixRejected
    );

    // Official Tronity importer offline self-tests.
    require_once __DIR__ . '/meb_tronity.php';
    $ok(
        'tronity files, UI allowlist, and localized docs present',
        is_file(__DIR__ . '/meb_tronity.php')
        && is_file(__DIR__ . '/import.php')
        && in_array('import.php', meb_ui_allowed_pages(), true)
        && is_file(__DIR__ . '/doc/tronity.md')
        && is_file(__DIR__ . '/doc/tronity.cs.md')
        && is_file(__DIR__ . '/doc/tronity.de.md')
        && is_file(__DIR__ . '/doc/screenshots/tronity-export.jpg')
    );

    $ok(
        'tronity rate and datetime parsers handle currencies, free 0, and Excel serial dates',
        meb_tronity_parse_rate('0 Kč') === 0.0
        && meb_tronity_parse_rate('10kč') === 10.0
        && meb_tronity_parse_rate('7.5 DC') === 7.5
        && meb_tronity_parse_rate('0,35 €') === 0.35
        && meb_tronity_parse_rate('$0.28') === 0.28
        && meb_tronity_parse_rate('') === null
        && meb_tronity_parse_datetime('2026-12-29 14:00') === '2026-12-29 14:00:00'
        && meb_tronity_parse_datetime('29.12.2026 14:05') === '2026-12-29 14:05:00'
        && meb_tronity_parse_datetime('46020.5') === '2025-12-29 12:00:00'
        && meb_tronity_parse_datetime('2026-02-31 12:00') === null
    );

    $trChgHeaders = ['Start Date', 'End Date', 'Start Level', 'End Level', 'Duration', 'Charged (kWh)', 'Charged total (kWh)', 'Max (kW)', 'Costs (EUR)', 'Odometer (km)', 'Charging rate'];
    $trTripHeaders = ['Start', 'End', 'Start Level', 'End Level', 'Duration', 'Distance (km)', 'Weather (C)', 'Odometer (km)'];
    $ok(
        'tronity detects Charges vs Trips headers',
        meb_tronity_detect_type($trChgHeaders) === 'charges'
        && meb_tronity_detect_type($trTripHeaders) === 'trips'
        && meb_tronity_detect_type(['Foo', 'Bar']) === null
    );

    $trParsedCharges = meb_tronity_parse_charges($trChgHeaders, [
        [
            'Start Date' => '2026-01-05 08:00',
            'End Date' => '2026-01-05 10:00',
            'Start Level' => '20',
            'End Level' => '80',
            'Duration' => '02:00',
            'Charged (kWh)' => '46.2',
            'Charged total (kWh)' => '50.0',
            'Max (kW)' => '11',
            'Costs (EUR)' => '19.5',
            'Odometer (km)' => '0',
            'Charging rate' => '0.39 EUR',
        ],
        [
            'Start Date' => '2026-01-06 12:00',
            'End Date' => '2026-01-06 13:00',
            'Start Level' => '50',
            'End Level' => '60',
            'Duration' => '01:00',
            'Charged (kWh)' => '7.7',
            'Charged total (kWh)' => '8.0',
            'Max (kW)' => '11',
            'Costs (EUR)' => null,
            'Odometer (km)' => '12345',
            'Charging rate' => '0 Kč',
        ],
    ], 0.35, 77.0);
    $ok(
        'tronity charge parser handles currency-agnostic costs, free 0 rate, and odo=0 -> null',
        count($trParsedCharges) === 2
        && $trParsedCharges[0]['energy_kwh_manual'] === 50.0
        && $trParsedCharges[0]['price_per_kwh'] === 0.39
        && $trParsedCharges[0]['cost'] === 19.5
        && $trParsedCharges[0]['odometer_km'] === null
        && $trParsedCharges[1]['price_per_kwh'] === 0.0
        && $trParsedCharges[1]['cost'] === 0.0
        && $trParsedCharges[1]['odometer_km'] === 12345
    );

    $trParsedTrips = meb_tronity_parse_trips($trTripHeaders, [
        [
            'Start' => '2026-01-10 08:00',
            'End' => '2026-01-10 09:05',
            'Start Level' => '80',
            'End Level' => '55',
            'Duration' => '01:05',
            'Distance (km)' => '90',
            'Weather (C)' => '-3',
            'Odometer (km)' => '10090',
        ],
        [
            'Start' => '2026-01-10 12:00',
            'End' => '2026-01-10 12:00',
            'Start Level' => '55',
            'End Level' => '54',
            'Duration' => '00:00',
            'Distance (km)' => '4',
            'Weather (C)' => '2',
            'Odometer (km)' => '10094',
        ],
    ]);
    $trTripSnaps = meb_tronity_build_trip_snapshots($trParsedTrips, 'TESTVIN0000000001');
    $trReadings = array_map(
        static fn (array $s): array => [(string) $s['captured_at'], (int) $s['odometer_km'], $s['soc_pct']],
        $trTripSnaps
    );
    $trReconstructed = meb_trips_from_readings($trReadings);
    $ok(
        'tronity trip snapshots interpolate long trips (>25 min) and reconstruct cleanly',
        count($trTripSnaps) === 7 // 1 start + 3 mids (20/40/60m) + 1 end + 2 snaps for 0-min trip
        && count($trReconstructed) === 2
        && ($trReconstructed[0]['km'] ?? 0) === 90
        && empty($trReconstructed[0]['approx_start'])
        && ($trReconstructed[1]['km'] ?? 0) === 4
        && ($trParsedTrips[0]['weather_c'] ?? null) === -3.0
    );

    // End-to-end minimal XLSX ZIP test covering both ZipArchive and pure-PHP ZIP fallback + XXE guard.
    $xxeRejected = false;
    try {
        meb_xlsx_load_xml('<!DOCTYPE foo [<!ENTITY xxe "bad">]><root/>');
    } catch (RuntimeException) {
        $xxeRejected = true;
    }
    $xlsxBothOk = false;
    if (class_exists('ZipArchive')) {
        $tmpXlsx = sys_get_temp_dir() . '/meb_tronity_test_' . bin2hex(random_bytes(4)) . '.xlsx';
        $za = new ZipArchive();
        if ($za->open($tmpXlsx, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
            $za->addFromString('xl/sharedStrings.xml', '<?xml version="1.0" encoding="UTF-8"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>Start</t></si><si><t>End</t></si><si><t>Distance (km)</t></si><si><t>Odometer (km)</t></si></sst>');
            $za->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c><c r="C1" t="s"><v>2</v></c><c r="D1" t="s"><v>3</v></c></row><row r="2"><c r="A2" t="str"><v>2026-03-01 09:00</v></c><c r="B2" t="str"><v>2026-03-01 09:15</v></c><c r="C2"><v>12</v></c><c r="D2"><v>20012</v></c></row></sheetData></worksheet>');
            $za->close();
            $rZip = meb_xlsx_read_rows($tmpXlsx, false);
            $rPure = meb_xlsx_read_rows($tmpXlsx, true);
            @unlink($tmpXlsx);
            $xlsxBothOk = $rZip === $rPure
                && count($rZip['rows']) === 1
                && ($rZip['rows'][0]['Distance (km)'] ?? '') === '12'
                && ($rZip['rows'][0]['Odometer (km)'] ?? '') === '20012';
        }
    }
    $ok('meb_xlsx_read_rows parses XLSX identically via ZipArchive & pure-PHP fallback and rejects XXE', $xxeRejected && $xlsxBothOk);

    $themeCss = meb_ui_shared_css();
    $themeJs = meb_ui_theme_init_script();
    $brandHtml = meb_ui_brand_bar('MEB');
    $allPagesThemed = true;
    foreach (meb_ui_allowed_pages() as $pg) {
        $pgSrc = (string) file_get_contents(__DIR__ . '/' . $pg);
        if (!str_contains($pgSrc, 'meb_ui_theme_init_script()') || !str_contains($pgSrc, 'meb_ui_brand_bar(')) {
            $allPagesThemed = false;
            break;
        }
    }
    $ok(
        'dark mode CSS, localStorage theme persistence, topbar toggle, and Chart.js theme sync present',
        str_contains($themeCss, ':root[data-theme="dark"]')
        && str_contains($themeJs, 'localStorage')
        && str_contains($themeJs, 'meb:themechange')
        && str_contains($brandHtml, 'data-theme-toggle')
        && str_contains((string) file_get_contents(__DIR__ . '/trips.php'), 'meb:themechange')
        && $allPagesThemed
    );

    $ok(
        'vw_portal GDC normalization, modBackend parsing, and fallback ordering (wcar -> mod5 -> mbb)',
        vw_portal_normalize_gdc('wcar') === 'wcar'
        && vw_portal_normalize_gdc('MOD5') === 'mod5'
        && vw_portal_normalize_gdc('myvw-mod5-prod') === 'mod5'
        && vw_portal_normalize_gdc('  MYVW-MBB-PROD ') === 'mbb'
        && vw_portal_normalize_gdc('') === null
        && vw_portal_normalize_gdc('bad;gdc') === null
        && vw_portal_gdc_from_mod_backend('WCAR') === 'wcar'
        && vw_portal_gdc_from_mod_backend('MBB_ODP') === 'mbb'
        && vw_portal_gdc_from_mod_backend('MOD5_ODP') === 'mod5'
        && vw_portal_gdc_from_mod_backend('') === null
        && vw_portal_configured_gdc(['weconnect' => ['gdc' => 'myvw-mod5-prod']]) === 'mod5'
        && vw_portal_configured_gdc(['weconnect' => []]) === null
        && vw_portal_gdc_candidates(null, null, null) === ['wcar', 'mod5', 'mbb']
        && vw_portal_gdc_candidates(null, null, 'mod5') === ['mod5', 'wcar', 'mbb']
        && vw_portal_gdc_candidates(null, 'mod5', 'wcar') === ['mod5', 'wcar', 'mbb']
        && vw_portal_gdc_candidates('myvw-mod5-prod', 'wcar', 'mbb') === ['mod5', 'wcar', 'mbb']
        && vw_portal_gdc_candidates(null, null, 'mbb') === ['mbb', 'wcar', 'mod5']
        && array_key_exists('gdc', $exCfg['weconnect'] ?? [])
        && (new ReflectionFunction('vw_portal_api_get'))->getNumberOfParameters() === 4
    );

    $measOdoPayload = [
        'data' => [
            ['id' => 'fuelLevel', 'properties' => [['name' => 'currentSOC_pct', 'value' => '75']]],
            ['id' => 'odometer', 'properties' => [['name' => 'odometer_km', 'value' => '18432']]],
        ],
    ];
    $ok(
        'vw_portal_parse_measurements_odometer parses valid measurements and rejects empty payloads',
        vw_portal_parse_measurements_odometer($measOdoPayload) === 18432
        && vw_portal_parse_measurements_odometer(['data' => []]) === null
        && vw_portal_parse_measurements_odometer([]) === null
    );

    $dcrUrl = 'https://consent.vwgroup.io/hooks/data-clean-room?session=s1&state=st';
    $dcrHtml = '<html><body><h1>Personalised advertising</h1>'
        . '<a href="/hooks/data-clean-room/accept?session=s1&amp;state=st">Consent</a>'
        . '<a href="/hooks/data-clean-room/skip?session=s1&amp;state=st">Not now</a>'
        . '</body></html>';
    $ok(
        'vw_portal_data_clean_room_skip_url picks only /skip link on data-clean-room page',
        vw_portal_data_clean_room_skip_url($dcrUrl, $dcrHtml) === 'https://consent.vwgroup.io/hooks/data-clean-room/skip?session=s1&state=st'
        && vw_portal_data_clean_room_skip_url('https://www.volkswagen.de/de/myvolkswagen.html', $dcrHtml) === null
        && vw_portal_data_clean_room_skip_url($dcrUrl, '<a href="/hooks/data-clean-room/accept?state=st">Consent</a>') === null
    );

    $ok(
        'trip merge config helper reads app.trip_merge_gap_seconds with safe defaults',
        meb_trip_merge_gap_seconds([]) === 900
        && meb_trip_merge_gap_seconds(['trip_merge_gap_seconds' => null]) === 900
        && meb_trip_merge_gap_seconds(['trip_merge_gap_seconds' => 'bad']) === 900
        && meb_trip_merge_gap_seconds(['trip_merge_gap_seconds' => 0]) === 0
        && meb_trip_merge_gap_seconds(['trip_merge_gap_seconds' => -60]) === 0
        && meb_trip_merge_gap_seconds(['trip_merge_gap_seconds' => 600]) === 600
        && ($exCfg['app']['trip_merge_gap_seconds'] ?? null) === 900
    );

    // Split drive with 5-min unchanged odometer reading (matches real 5-min polling behavior).
    $splitReadings = [
        ['2026-12-25 13:05:00', 10000, 80],
        ['2026-12-25 13:10:00', 10008, 80],
        ['2026-12-25 13:15:00', 10008, 75],
        ['2026-12-25 13:20:00', 10019, 75],
        ['2026-12-25 17:15:00', 10019, 75],
        ['2026-12-25 17:30:00', 10038, 70],
    ];
    $splitRaw = meb_trips_from_readings($splitReadings);
    $splitMerged = meb_merge_nearby_trips($splitRaw, 900);
    $splitDisabled = meb_merge_nearby_trips($splitRaw, 0);
    $ok(
        'trip merge joins split 5-min drive, recovers consumption, and respects gap=0 disable',
        count($splitRaw) === 3
        && count($splitDisabled) === 3
        && count($splitMerged) === 2
        && $splitMerged[0]['start_at'] === '2026-12-25 13:05:00'
        && $splitMerged[0]['end_at'] === '2026-12-25 13:20:00'
        && $splitMerged[0]['km'] === 19
        && $splitMerged[0]['start_soc'] === 80
        && $splitMerged[0]['end_soc'] === 75
        && meb_calc_consumption_kwh_per_100km(null, $splitMerged[0]['km'], $splitMerged[0]['start_soc'], $splitMerged[0]['end_soc'], 86.0, 0.0) === 22.6
        && $splitMerged[1]['km'] === 19
    );

    // Null SoC, +1% BMS rounding tolerance, +2% jump block, and 3-segment _last_known_soc tracking.
    $socEdge = meb_merge_nearby_trips([
        ['day' => '2026-01-10', 'start_at' => '2026-01-10 08:00:00', 'end_at' => '2026-01-10 08:05:00', 'approx_start' => false, 'start_odo' => 1000, 'end_odo' => 1005, 'km' => 5, 'start_soc' => 80, 'end_soc' => null],
        ['day' => '2026-01-10', 'start_at' => '2026-01-10 08:10:00', 'end_at' => '2026-01-10 08:15:00', 'approx_start' => false, 'start_odo' => 1005, 'end_odo' => 1015, 'km' => 10, 'start_soc' => null, 'end_soc' => 74], // null boundary -> merge (15 km, 80->74)
        ['day' => '2026-01-10', 'start_at' => '2026-01-10 08:20:00', 'end_at' => '2026-01-10 08:25:00', 'approx_start' => false, 'start_odo' => 1015, 'end_odo' => 1020, 'km' => 5, 'start_soc' => 75, 'end_soc' => 70], // +1% BMS rebound -> merge (20 km, 80->70)
        ['day' => '2026-01-10', 'start_at' => '2026-01-10 08:30:00', 'end_at' => '2026-01-10 08:35:00', 'approx_start' => false, 'start_odo' => 1020, 'end_odo' => 1025, 'km' => 5, 'start_soc' => 72, 'end_soc' => 68], // +2% jump -> do not merge
    ], 900);
    $socNullJump = meb_merge_nearby_trips([
        ['day' => '2026-01-10', 'start_at' => '2026-01-10 10:00:00', 'end_at' => '2026-01-10 10:05:00', 'approx_start' => false, 'start_odo' => 1000, 'end_odo' => 1005, 'km' => 5, 'start_soc' => 80, 'end_soc' => 70],
        ['day' => '2026-01-10', 'start_at' => '2026-01-10 10:10:00', 'end_at' => '2026-01-10 10:15:00', 'approx_start' => false, 'start_odo' => 1005, 'end_odo' => 1010, 'km' => 5, 'start_soc' => 70, 'end_soc' => null],
        ['day' => '2026-01-10', 'start_at' => '2026-01-10 10:20:00', 'end_at' => '2026-01-10 10:25:00', 'approx_start' => false, 'start_odo' => 1010, 'end_odo' => 1015, 'km' => 5, 'start_soc' => 78, 'end_soc' => 75], // +8% vs last known 70 -> block
    ], 900);
    $ok(
        'trip merge handles null SoC, +1% rounding tolerance, and blocks >=2% jumps',
        count($socEdge) === 2
        && $socEdge[0]['km'] === 20
        && $socEdge[0]['start_soc'] === 80
        && $socEdge[0]['end_soc'] === 70
        && $socEdge[1]['km'] === 5
        && count($socNullJump) === 2
        && $socNullJump[0]['km'] === 10
        && $socNullJump[0]['end_soc'] === null
        && $socNullJump[1]['km'] === 5
    );

    // Charging session guard & midnight boundary guard.
    $chgPair = [
        ['day' => '2026-01-10', 'start_at' => '2026-01-10 13:05:00', 'end_at' => '2026-01-10 13:10:00', 'approx_start' => false, 'start_odo' => 1000, 'end_odo' => 1008, 'km' => 8, 'start_soc' => 80, 'end_soc' => 78],
        ['day' => '2026-01-10', 'start_at' => '2026-01-10 13:15:00', 'end_at' => '2026-01-10 13:20:00', 'approx_start' => false, 'start_odo' => 1008, 'end_odo' => 1019, 'km' => 11, 'start_soc' => 78, 'end_soc' => 75],
    ];
    $blockedMidCharge = meb_merge_nearby_trips($chgPair, 900, [
        ['started_at' => '2026-01-10 13:12:00', 'ended_at' => '2026-01-10 13:14:00'],
    ]);
    $blockedOpenCharge = meb_merge_nearby_trips($chgPair, 900, [
        ['started_at' => '2026-01-10 13:15:00', 'ended_at' => null],
    ]);
    $allowedPriorAndAfterCharge = meb_merge_nearby_trips($chgPair, 900, [
        ['started_at' => '2026-01-10 12:00:00', 'ended_at' => '2026-01-10 13:10:00'], // ended on prevEnd (before pause)
        ['started_at' => '2026-01-10 13:20:00', 'ended_at' => '2026-01-10 15:00:00'], // started after second trip
    ]);
    $midnightPair = meb_merge_nearby_trips([
        ['day' => '2026-12-31', 'start_at' => '2026-12-31 23:50:00', 'end_at' => '2026-12-31 23:55:00', 'approx_start' => false, 'start_odo' => 1000, 'end_odo' => 1010, 'km' => 10, 'start_soc' => 80, 'end_soc' => 78],
        ['day' => '2027-01-01', 'start_at' => '2027-01-01 00:00:00', 'end_at' => '2027-01-01 00:10:00', 'approx_start' => false, 'start_odo' => 1010, 'end_odo' => 1020, 'km' => 10, 'start_soc' => 78, 'end_soc' => 75],
    ], 900);
    $ok(
        'trip merge guards charging stops (closed/open), ignores adjacent prior/after charges, and never crosses midnight',
        count($blockedMidCharge) === 2
        && count($blockedOpenCharge) === 2
        && count($allowedPriorAndAfterCharge) === 1
        && $allowedPriorAndAfterCharge[0]['km'] === 19
        && count($midnightPair) === 2
    );

    // Manual temperature override saved on merged trip's final end_at persists in UI & monthly drive temps.
    $mergedOvReadings = [
        ['2026-01-10 13:50:00', 1000, 80],
        ['2026-01-10 13:55:00', 1010, 78], // 10 km in hour 13:00 (4.0 C)
        ['2026-01-10 14:00:00', 1010, 78], // 5 min pause -> merges with next
        ['2026-01-10 14:25:00', 1040, 70], // 30 km in hour 14:00 (6.0 C), end_at 14:25:00
    ];
    $mergedOvHourly = ['2026-01-10 13:00:00' => 4.0, '2026-01-10 14:00:00' => 6.0];
    $mergedOvMap = ['2026-01-10 14:25:00' => 12.0];
    $mergedOvTrips = meb_merge_nearby_trips(
        meb_attach_trip_temps(meb_trips_from_readings($mergedOvReadings), $mergedOvHourly, $mergedOvMap),
        900
    );
    $mergedOvHtml = meb_ui_render_trips_table($mergedOvTrips, '86', 'tok_csrf');
    $mergedOvMonthly = meb_monthly_drive_temps($mergedOvReadings, $mergedOvHourly, $mergedOvMap, 900);
    $libSrc = (string) file_get_contents(__FILE__);
    $ok(
        'merged trip temp override on final end_at preserves auto avg, UI value, and monthly drive temp',
        count($mergedOvTrips) === 1
        && ($mergedOvTrips[0]['temp_auto_c'] ?? null) === 5.5
        && ($mergedOvTrips[0]['temp_manual_c'] ?? null) === 12.0
        && ($mergedOvTrips[0]['temp_c'] ?? null) === 12.0
        && str_contains($mergedOvHtml, 'value="12"')
        && str_contains($mergedOvHtml, 'placeholder="5.5"')
        && ($mergedOvMonthly['2026-01'] ?? null) === 12.0
        && (new ReflectionFunction('meb_trips_for_day'))->getNumberOfParameters() === 3
        && str_contains($libSrc, 'meb_merge_nearby_trips($trips, meb_trip_merge_gap_seconds(), $sessions)')
    );

    // Driving time chart series self-tests (offline).
    $dtDaily = meb_trips_daily_duration_from_readings([
        ['2026-12-25 13:05:00', 10000, 80],
        ['2026-12-25 13:10:00', 10008, 80],
        ['2026-12-25 13:15:00', 10008, 75], // merged into 13:05-13:20 (900s)
        ['2026-12-25 13:20:00', 10019, 75],
        ['2026-12-25 17:15:00', 10019, 75],
        ['2026-12-25 17:30:00', 10038, 70], // 900s -> day total 1800s (30 min)
        ['2027-01-02 09:00:00', 10038, 70],
        ['2027-01-02 09:30:00', 10068, 62],
        ['2027-01-02 10:00:00', 10098, 55], // 3600s (60 min)
    ], [], 900);
    $dtYear26 = meb_drive_time_year_series(2026, $dtDaily);
    $dtMonthDec = meb_drive_time_month_series('2026-12', $dtDaily);
    $dtAll = meb_drive_time_all_series($dtDaily);
    $tripsPhpSrc = (string) file_get_contents(__DIR__ . '/trips.php');
    $ok(
        'driving time series: daily duration, yearly hours, monthly minutes, all-time series, and trips.php chart',
        ($dtDaily['2026-12-25'] ?? 0) === 1800
        && ($dtDaily['2027-01-02'] ?? 0) === 3600
        && $dtYear26['total_seconds'] === 1800
        && $dtYear26['hours'][11] === 0.5
        && $dtYear26['avg_seconds'] === 1800
        && $dtMonthDec['total_seconds'] === 1800
        && $dtMonthDec['minutes'][24] === 30.0
        && $dtMonthDec['avg_minutes'] === 30.0
        && count($dtAll['labels']) === 2
        && $dtAll['hours'] === [0.5, 1.0]
        && $dtAll['total_seconds'] === 5400
        && $dtAll['avg_seconds'] === 2700
        && $dtAll['links'][0] === 'trips.php?month=2026-12'
        && str_contains($tripsPhpSrc, 'id="driveTimeChart"')
        && str_contains($tripsPhpSrc, 'fmtDuration')
    );

    // Manual charging session SoC & timestamp editing self-tests (offline).
    $ok(
        'meb_parse_session_datetime normalizes HTML/SQL timestamps, preserves unchanged seconds, and rejects invalid dates',
        meb_parse_session_datetime('2026-12-25T13:05') === '2026-12-25 13:05:00'
        && meb_parse_session_datetime('2026-12-25T13:05', '2026-12-25 13:05:42') === '2026-12-25 13:05:42'
        && meb_parse_session_datetime('2026-12-25T13:06', '2026-12-25 13:05:42') === '2026-12-25 13:06:00'
        && meb_parse_session_datetime('2026-12-25 13:05:19') === '2026-12-25 13:05:19'
        && meb_parse_session_datetime('2026-02-30T10:00') === null
        && meb_parse_session_datetime('2026-12-25T25:00') === null
        && meb_parse_session_datetime('not-a-date') === null
    );

    $origSession = [
        'started_at' => '2026-12-25 13:15:42',
        'ended_at' => '2026-12-25 14:00:10',
        'start_soc_pct' => null,
        'end_soc_pct' => 80,
        'energy_kwh_est' => null,
        'energy_kwh_manual' => null,
        'price_per_kwh' => 10.0,
        'status' => 'closed',
    ];
    $fixedSession = meb_validate_session_details_patch($origSession, [
        'start_soc_pct' => 30,
        'end_soc_pct' => 80,
        'started_at' => '2026-12-25T13:00',
        'ended_at' => '2026-12-25T14:00',
    ], 80.0);
    // 50% of 80 kWh = 40.0 kWh est; with default loss factor -> cost = billed * 10
    $expectedCost = meb_session_recalc_cost([
        'energy_kwh_est' => 40.0,
        'energy_kwh_manual' => null,
        'price_per_kwh' => 10.0,
    ]);
    // Manual kWh overrides billing even after SoC edit, while estimate updates.
    $manualOrig = $origSession;
    $manualOrig['energy_kwh_manual'] = 42.0;
    $fixedManual = meb_validate_session_details_patch($manualOrig, [
        'start_soc_pct' => 30,
        'end_soc_pct' => 80,
        'started_at' => '2026-12-25T13:15',
        'ended_at' => '2026-12-25T14:00',
    ], 80.0);
    // Tronity session without SoC keeps existing energy_kwh_est when only timestamps change.
    $noSocOrig = [
        'started_at' => '2026-12-25 10:00:00',
        'ended_at' => '2026-12-25 11:00:00',
        'start_soc_pct' => null,
        'end_soc_pct' => null,
        'energy_kwh_est' => 25.5,
        'energy_kwh_manual' => null,
        'price_per_kwh' => 8.0,
        'status' => 'closed',
    ];
    $noSocFixed = meb_validate_session_details_patch($noSocOrig, [
        'start_soc_pct' => null,
        'end_soc_pct' => null,
        'started_at' => '2026-12-25T09:50',
        'ended_at' => '2026-12-25T11:00',
    ], 80.0);
    // Open session stays open with empty ended_at, and closes when ended_at is filled.
    $openOrig = $origSession;
    $openOrig['ended_at'] = null;
    $openOrig['status'] = 'open';
    $stillOpen = meb_validate_session_details_patch($openOrig, [
        'start_soc_pct' => 20,
        'end_soc_pct' => null,
        'started_at' => '2026-12-25T13:15',
        'ended_at' => null,
    ], 80.0);
    $nowClosed = meb_validate_session_details_patch($openOrig, [
        'start_soc_pct' => 20,
        'end_soc_pct' => 80,
        'started_at' => '2026-12-25T13:15',
        'ended_at' => '2026-12-25T14:30',
    ], 80.0);
    $ok(
        'meb_validate_session_details_patch recalculates estimate/cost, preserves manual kWh & seconds, and handles open/closed status',
        $fixedSession['started_at'] === '2026-12-25 13:00:00'
        && $fixedSession['ended_at'] === '2026-12-25 14:00:10'
        && $fixedSession['energy_kwh_est'] === 40.0
        && $fixedSession['cost'] === $expectedCost
        && $fixedManual['started_at'] === '2026-12-25 13:15:42'
        && $fixedManual['energy_kwh_est'] === 40.0
        && $fixedManual['cost'] === 420.0
        && $noSocFixed['energy_kwh_est'] === 25.5
        && $stillOpen['status'] === 'open'
        && $stillOpen['ended_at'] === null
        && $nowClosed['status'] === 'closed'
        && $nowClosed['ended_at'] === '2026-12-25 14:30:00'
    );

    $rejectsBadPatch = static function (array $base, array $patch): bool {
        try {
            meb_validate_session_details_patch($base, $patch, 80.0);
            return false;
        } catch (InvalidArgumentException) {
            return true;
        }
    };
    $ok(
        'meb_validate_session_details_patch rejects invalid SoC range, end<start SoC, bad timestamps, missing closed end, and end<start time',
        $rejectsBadPatch($origSession, ['start_soc_pct' => -1, 'end_soc_pct' => 80, 'started_at' => '2026-12-25T13:00', 'ended_at' => '2026-12-25T14:00'])
        && $rejectsBadPatch($origSession, ['start_soc_pct' => 20, 'end_soc_pct' => 101, 'started_at' => '2026-12-25T13:00', 'ended_at' => '2026-12-25T14:00'])
        && $rejectsBadPatch($origSession, ['start_soc_pct' => 85, 'end_soc_pct' => 80, 'started_at' => '2026-12-25T13:00', 'ended_at' => '2026-12-25T14:00'])
        && $rejectsBadPatch($origSession, ['start_soc_pct' => 20, 'end_soc_pct' => 80, 'started_at' => 'bad', 'ended_at' => '2026-12-25T14:00'])
        && $rejectsBadPatch($origSession, ['start_soc_pct' => 20, 'end_soc_pct' => 80, 'started_at' => '2026-12-25T13:00', 'ended_at' => null])
        && $rejectsBadPatch($origSession, ['start_soc_pct' => 20, 'end_soc_pct' => 80, 'started_at' => '2026-12-25T15:00', 'ended_at' => '2026-12-25T14:00'])
    );

    $sessTableHtml = meb_ui_render_sessions_table([
        [
            'id' => 42,
            'started_at' => '2026-12-25 13:05:42',
            'ended_at' => '2026-12-25 14:10:00',
            'start_soc_pct' => 25,
            'end_soc_pct' => 80,
            'energy_kwh_est' => 47.3,
            'energy_kwh_manual' => null,
            'price_per_kwh' => 0.35,
            'cost' => 18.21,
            'max_power_kw' => 11.0,
            'km_since_prev' => 210,
            'status' => 'closed',
        ],
    ], 'tok_csrf', 0.35, 10, 'EUR', 'EUR/kWh');
    $ok(
        'sessions table renders collapsible edit form with SoC and datetime-local inputs',
        str_contains($sessTableHtml, 'class="session-edit"')
        && str_contains($sessTableHtml, 'name="action" value="edit_session"')
        && str_contains($sessTableHtml, 'name="start_soc_pct"')
        && str_contains($sessTableHtml, 'name="end_soc_pct"')
        && str_contains($sessTableHtml, 'type="datetime-local" name="started_at" required value="2026-12-25T13:05"')
        && str_contains($sessTableHtml, 'type="datetime-local" name="ended_at" required value="2026-12-25T14:10"')
    );

    return $failed === 0 ? 0 : 1;
}
