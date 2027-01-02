<?php
declare(strict_types=1);

/**
 * Configuration template.
 * Copy this file to config.php and fill in your own credentials and settings.
 * Never commit config.php to git — it is blocked from HTTP via .htaccess.
 */

return [
    // Application language: 'en' | 'cs' | 'de' (packs in app/lang/).
    'lang' => 'en',

    // General application and vehicle display settings.
    'app' => [
        // Short brand/header title shown in the UI (e.g. 'MEB Log', 'ID.7', 'Enyaq').
        'name' => 'MEB Log',
        // Full vehicle description included in AI JSON export metadata.
        'vehicle_name' => 'Volkswagen ID.7 Pro S',
        // PHP timezone identifier (e.g. 'Europe/Prague', 'Europe/Berlin', 'UTC').
        'timezone' => 'Europe/Prague',
        // Currency label (e.g. 'EUR', 'USD', 'CZK', or '' for language default).
        'currency' => 'EUR',
        // Merge consecutive trips separated by a pause shorter than this many seconds without charging
        // (default 900 = 15 min; set to 0 to disable merging).
        'trip_merge_gap_seconds' => 900,
    ],

    // Optional hourly weather sync via Open-Meteo (free, no API key required).
    // The VW web portal API does not return vehicle GPS position or ambient temperature, so hourly
    // temperatures are fetched for a configured home location and can be overridden per trip in calendar.php.
    // Set 'enabled' => false if you do not want weather/temperature tracking.
    'weather' => [
        'enabled' => true,
        // Key stored in <prefix>weather_hourly.location_key (default: meb_weather_hourly).
        'location_key' => 'home',
        // Human-readable location label shown in AI export metadata.
        'location_label' => 'Berlin',
        // Home GPS coordinates (decimal degrees).
        'latitude' => 52.5200,
        'longitude' => 13.4050,
        // Radius (km) within which optional/imported snapshot GPS coordinates map to the default location
        // (not used for live polls, as the VW web portal API does not return GPS).
        'nearby_km' => 30.0,
    ],

    // MySQL / MariaDB connection (tables are created automatically via meb_ensure_schema()).
    'db' => [
        'host' => '127.0.0.1',
        'username' => 'db_user',
        'password' => 'change-me',
        'database' => 'meb_log',
        'charset' => 'utf8mb4',
        // Table name prefix (default: 'meb_'). Set to 'id7_' when migrating an older database.
        'prefix' => 'meb_',
    ],

    // Volkswagen We Connect account and vehicle parameters.
    // email and password are OPTIONAL:
    // - Leave them empty to enter your credentials manually in login.php when needed (they are
    //   used in memory only and never written to disk — only the resulting session cookies are saved).
    // - Filling them in makes sign-in easier (one-click in login.php) and allows cron.php to
    //   automatically re-authenticate in the background when the portal session expires without OTP.
    'weconnect' => [
        'email' => '',
        'password' => '',
        // Leave empty to auto-detect the first vehicle in your account.
        'vin' => '',
        // Optional VW portal backend cluster override (e.g. 'wcar', 'mod5', 'mbb').
        // Leave empty to auto-detect from vehicle relations with automatic fallback (wcar -> mod5 -> mbb).
        'gdc' => '',
        // Usable (net) battery capacity in kWh (e.g. 77.0 or 86.0).
        'battery_capacity_kwh' => 77.0,
        // Default electricity price for newly detected charging sessions.
        'default_price_per_kwh' => 0.35,
        // Charging loss factor applied to SoC-based estimates (0.10 = +10%).
        // Ignored when manual charger kWh is entered for a session.
        'charging_loss_factor' => 0.10,
    ],

    // Access control for web UI, HTTP cron, and read-only AI JSON export.
    'security' => [
        // IP addresses allowed to trigger cron.php via HTTP without a token (CLI is always allowed).
        'allowed_ips' => [
            '127.0.0.1',
            '::1',
        ],
        // Long random token for HTTP cron / cookie import (cron.php?token=...).
        'cron_token' => 'change-me-long-random-cron-token',
        // Password protecting the web dashboard (leave empty only on a private LAN).
        'ui_password' => 'change-me-strong-password',
        // Optional read-only token for AI JSON export (export.php?token=... or Authorization: Bearer).
        'ai_token' => 'change-me-long-random-ai-token',
    ],

    'paths' => [
        'token_store' => __DIR__ . '/data/tokens/weconnect.json',
        'log' => __DIR__ . '/logs/meb.log',
        'log_max_bytes' => 50_000,
    ],

    // Optional SMTP alerting when the We Connect session expires (SMTPS / port 465).
    'mail' => [
        'to' => 'you@example.com',
        'from' => 'noreply@example.com',
        'from_name' => 'MEB Log',
        'subject_prefix' => '[MEB Log]',
        'dry_run' => true,
        'login_url' => 'https://your-domain.example/login.php',
        'smtp' => [
            'host' => 'smtp.example.com',
            'port' => 465,
            'username' => 'noreply@example.com',
            'password' => 'change-me',
            'timeout' => 30,
        ],
    ],
];
