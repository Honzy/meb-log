<?php
declare(strict_types=1);

/**
 * Read-only JSON export (summary, charging sessions, merged trips < 15 min) for AI analysis.
 *
 * Usage:
 *   https://your-domain.example/export.php?token=...
 *   https://your-domain.example/export.php?token=...&year=2026
 *   https://your-domain.example/export.php?token=...&section=summary|trips|charges|all
 *   https://your-domain.example/export.php?token=...&download=1
 */

require __DIR__ . '/meb_lib.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
    header('Strict-Transport-Security: max-age=31536000');
}

$clientIp = meb_client_ip();
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    if (meb_rate_limit_check('export_auth', $clientIp, 20, 600)) {
        http_response_code(429);
        echo json_encode(['error' => 'Too many requests'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

if (!meb_ai_export_allowed()) {
    if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
        meb_rate_limit_hit('export_auth', $clientIp, 600);
    }
    http_response_code(403);
    echo json_encode(['error' => 'Forbidden'], JSON_UNESCAPED_UNICODE);
    exit;
}

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    meb_rate_limit_clear('export_auth', $clientIp);
}

$year = null;
if (isset($_GET['year']) && trim((string) $_GET['year']) !== '') {
    $y = (int) $_GET['year'];
    if ($y >= 2000 && $y <= 2100) {
        $year = $y;
    }
}

$section = strtolower(trim((string) ($_GET['section'] ?? 'all')));
if (!in_array($section, ['all', 'summary', 'trips', 'charges'], true)) {
    $section = 'all';
}

try {
    meb_ensure_schema();
    $payload = meb_build_ai_export_db($year);
} catch (Throwable $e) {
    meb_log('export DB: ' . $e->getMessage(), false);
    http_response_code(500);
    echo json_encode(['error' => 'Internal server error'], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($section !== 'all') {
    $payload = [
        'meta' => $payload['meta'],
        $section => $payload[$section],
    ];
}

if (!empty($_GET['download'])) {
    $slug = trim((string) preg_replace('/[^a-z0-9]+/i', '_', strtolower(meb_app_name())), '_');
    if ($slug === '') {
        $slug = 'meb_log';
    }
    $suffix = $year !== null ? ('_' . $year) : '';
    $fname = $slug . '_export' . $suffix . '_' . (new DateTimeImmutable('now', meb_tz()))->format('Y-m-d') . '.json';
    header('Content-Disposition: attachment; filename="' . $fname . '"');
}

echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
