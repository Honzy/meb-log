<?php
declare(strict_types=1);

/**
 * Entrypoint for scheduled cron (~every 5 min) and CLI commands.
 *
 *   php cron.php
 *   php cron.php --self-test
 *   php cron.php --login
 *   php cron.php --otp 123456
 *   php cron.php --probe
 *   php cron.php --weather-sync [--full]
 *   php cron.php --import-tronity --charges=Charges.xlsx --trips=Trips.xlsx [--dry-run] [--before=YYYY-MM-DD] [--all] [--import-weather] [--vin=...]
 *   https://your-domain.example/cron.php?token=...
 */

require __DIR__ . '/meb_lib.php';
require_once __DIR__ . '/vw_portal.php';

$isCli = PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg';

if ($isCli) {
    $argvList = $argv ?? [];
    foreach ($argvList as $i => $arg) {
        if ($arg === '--self-test') {
            exit(meb_run_self_test());
        }
        if ($arg === '--probe') {
            try {
                meb_ensure_schema();
                echo json_encode(vw_portal_probe_endpoints(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
                exit(0);
            } catch (Throwable $e) {
                fwrite(STDERR, $e->getMessage() . "\n");
                exit(1);
            }
        }
        if ($arg === '--import-tronity') {
            require_once __DIR__ . '/meb_tronity.php';
            $getOpt = static function (string $name) use ($argvList): ?string {
                $prefix = '--' . $name . '=';
                foreach ($argvList as $idx => $a) {
                    if (str_starts_with($a, $prefix)) {
                        return substr($a, strlen($prefix));
                    }
                    if ($a === '--' . $name && isset($argvList[$idx + 1]) && !str_starts_with((string) $argvList[$idx + 1], '--')) {
                        return (string) $argvList[$idx + 1];
                    }
                }
                return null;
            };
            $beforeOpt = $getOpt('before');
            $allOpt = in_array('--all', $argvList, true);
            $cutoffMode = $allOpt ? 'all' : ($beforeOpt !== null ? 'before' : 'auto');
            try {
                $res = meb_tronity_import([
                    'charges_path' => $getOpt('charges'),
                    'trips_path' => $getOpt('trips'),
                    'cutoff_mode' => $cutoffMode,
                    'before' => $beforeOpt,
                    'dry_run' => in_array('--dry-run', $argvList, true),
                    'import_weather' => in_array('--import-weather', $argvList, true),
                    'vin' => $getOpt('vin'),
                ]);
                echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
                exit(0);
            } catch (Throwable $e) {
                fwrite(STDERR, $e->getMessage() . "\n");
                exit(1);
            }
        }
        if ($arg === '--weather-sync') {
            try {
                meb_ensure_schema();
                echo json_encode(meb_weather_sync(null, null, in_array('--full', $argvList, true)), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
                exit(0);
            } catch (Throwable $e) {
                fwrite(STDERR, $e->getMessage() . "\n");
                exit(1);
            }
        }
        if ($arg === '--login') {
            try {
                meb_ensure_schema();
                $result = vw_portal_begin_login(vw_portal_load_cookies());
                if ($result['status'] === 'ok') {
                    meb_clear_weconnect_disconnect_alert();
                }
                echo $result['status'] . ': ' . $result['message'] . "\n";
                exit($result['status'] === 'ok' ? 0 : 2);
            } catch (Throwable $e) {
                fwrite(STDERR, $e->getMessage() . "\n");
                exit(1);
            }
        }
        if ($arg === '--otp') {
            $code = (string) ($argvList[$i + 1] ?? '');
            try {
                meb_ensure_schema();
                $result = vw_portal_submit_otp($code);
                if ($result['status'] === 'ok') {
                    meb_clear_weconnect_disconnect_alert();
                }
                echo $result['status'] . ': ' . $result['message'] . "\n";
                exit($result['status'] === 'ok' ? 0 : 1);
            } catch (Throwable $e) {
                fwrite(STDERR, $e->getMessage() . "\n");
                exit(1);
            }
        }
    }
}

if (!$isCli) {
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');

    $clientIp = meb_client_ip();
    if (meb_rate_limit_check('cron_auth', $clientIp, 20, 600)) {
        http_response_code(429);
        echo "Too many requests\n";
        exit(1);
    }
    if (!meb_cron_allowed()) {
        meb_rate_limit_hit('cron_auth', $clientIp, 600);
        http_response_code(403);
        echo "Forbidden\n";
        exit(1);
    }
    meb_rate_limit_clear('cron_auth', $clientIp);
}

// Diagnostics for available API endpoints (uses the same cron token).
if (!$isCli && isset($_GET['probe'])) {
    header('Content-Type: application/json; charset=UTF-8');
    try {
        meb_ensure_schema();
        echo json_encode(vw_portal_probe_endpoints(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit(0);
    } catch (Throwable $e) {
        meb_log('probe: ' . $e->getMessage(), false);
        http_response_code(500);
        echo json_encode(['error' => 'Probe failed'], JSON_UNESCAPED_UNICODE);
        exit(1);
    }
}

// Manual / one-off hourly weather sync (uses the same cron token).
if (!$isCli && isset($_GET['weather_sync'])) {
    header('Content-Type: application/json; charset=UTF-8');
    try {
        meb_ensure_schema();
        $res = meb_weather_sync(null, null, !empty($_GET['full']));
        echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit(0);
    } catch (Throwable $e) {
        meb_log('weather_sync: ' . $e->getMessage(), false);
        http_response_code(500);
        echo json_encode(['error' => 'Weather sync failed'], JSON_UNESCAPED_UNICODE);
        exit(1);
    }
}

try {
    meb_ensure_schema();
} catch (Throwable $e) {
    $msg = 'schema: ' . $e->getMessage();
    meb_log($msg, false);
    try {
        meb_set_last_cron_run(false, $msg);
    } catch (Throwable) {
    }
    if (!$isCli) {
        http_response_code(500);
        echo "DB error\n";
    } else {
        echo "DB error: " . $e->getMessage() . "\n";
    }
    exit(1);
}

// One-off portal cookies import (HTTP POST JSON + token).
if (!$isCli && isset($_GET['import_cookies'])) {
    $raw = (string) file_get_contents('php://input', false, null, 0, 131073);
    if (strlen($raw) > 131072) {
        http_response_code(413);
        echo "Payload too large\n";
        exit(1);
    }
    $json = json_decode($raw, true);
    $valid = [];
    if (is_array($json) && array_is_list($json) && count($json) <= 200) {
        foreach ($json as $entry) {
            if (
                !is_array($entry)
                || !isset($entry['name'], $entry['value'])
                || !is_string($entry['name'])
                || !is_string($entry['value'])
                || trim($entry['name']) === ''
                || preg_match('/[\r\n\0]/', $entry['name'] . $entry['value'])
            ) {
                $valid = [];
                break;
            }
            $clean = [
                'name' => trim($entry['name']),
                'value' => $entry['value'],
            ];
            if (isset($entry['domain']) && is_string($entry['domain']) && trim($entry['domain']) !== '') {
                $dom = ltrim(strtolower(trim($entry['domain'])), '.');
                if (!preg_match('/^[a-z0-9.-]+$/', $dom) || !str_contains($dom, '.')) {
                    $valid = [];
                    break;
                }
                $clean['domain'] = $dom;
            }
            if (!empty($entry['host_only'])) {
                $clean['host_only'] = '1';
            }
            $valid[] = $clean;
        }
    }
    if ($valid === []) {
        http_response_code(400);
        echo "Bad cookies JSON\n";
        exit(1);
    }
    vw_portal_save_cookies($valid);
    meb_clear_weconnect_disconnect_alert();
    echo "cookies imported: " . count($valid) . "\n";
    exit(0);
}

$savedCookies = vw_portal_load_cookies();
if (!meb_weconnect_configured() && $savedCookies === []) {
    $msg = 'We Connect not signed in yet — open login.php (or set optional weconnect.email/password in config.php). Schema OK.';
    meb_log($msg, false);
    meb_set_last_cron_run(false, $msg);
    echo $msg . "\n";
    exit(0);
}

// Prevent overlapping poll runs from racing on cookies or opening duplicate sessions.
$lockDir = dirname(vw_portal_cookie_file());
if (!is_dir($lockDir)) {
    @mkdir($lockDir, 0700, true);
}
$lockFp = @fopen($lockDir . '/cron.lock', 'c');
if ($lockFp !== false && !flock($lockFp, LOCK_EX | LOCK_NB)) {
    fclose($lockFp);
    echo "skipped: already running\n";
    exit(0);
}

try {
    $result = vw_portal_poll_once();
    meb_clear_weconnect_disconnect_alert();
    // Unchanged vehicle state is keep-alive only — skip adding another row to logs.php.
    if (!empty($result['saved'])) {
        meb_log($result['message'], true);
    }
    meb_set_last_cron_run(true, $result['message']);
    meb_weather_sync_if_due();
    echo $result['message'] . "\n";
    $exitCode = 0;
} catch (Throwable $e) {
    $msg = 'poll: ' . $e->getMessage();
    meb_log($msg, false);
    meb_set_last_cron_run(false, $msg);
    if (meb_is_weconnect_disconnect_error($msg)) {
        meb_notify_weconnect_disconnect_once($msg);
    }
    if (!$isCli) {
        http_response_code(500);
        echo "Poll error\n";
    } else {
        echo $msg . "\n";
    }
    $exitCode = 1;
} finally {
    if ($lockFp !== false) {
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
    }
}
exit($exitCode);
