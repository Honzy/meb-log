<?php
declare(strict_types=1);

/**
 * Vehicle overview: latest status snapshot, most recent driving day trips, and latest 5 charging sessions.
 */

require __DIR__ . '/meb_ui.php';
require_once __DIR__ . '/vw_portal.php';

meb_ui_bootstrap();
$appName = meb_app_name();
$pageTitle = meb_t('title.index', ['app' => $appName]);
meb_ui_require_unlock($pageTitle);

$postResult = meb_ui_handle_session_post();
$flash = $postResult['flash'];
$flashErr = $postResult['err'];

$dbOk = false;
$dbError = '';
$latest = null;
$latestTrips = null;
$sessionsList = [
    'rows' => [],
    'total' => 0,
    'page' => 1,
    'pages' => 1,
    'per_page' => MEB_OVERVIEW_SESSIONS_LIMIT,
];
$sessions = [];
$sessionCount = 0;
$lastCron = null;
$defaultPrice = 0.35;
$lossPct = 10;
$sessionOk = false;

try {
    meb_ensure_schema();
    $dbOk = true;
    $defaultPrice = meb_default_price_per_kwh();
    $lossPct = (int) round(meb_charging_loss_factor() * 100);
    $latest = meb_latest_snapshot();
    $latestTrips = meb_latest_trip_day_detail();
    $sessionsList = meb_list_sessions(1, MEB_OVERVIEW_SESSIONS_LIMIT);
    $sessions = $sessionsList['rows'];
    $sessionCount = $sessionsList['total'];
    $lastCron = meb_last_cron_run();
    $sessionOk = vw_portal_csrf(vw_portal_load_cookies()) !== null;
} catch (Throwable $e) {
    meb_log('index DB: ' . $e->getMessage(), false);
    $dbError = meb_t('common.err_db_unavailable');
}

$csrf = meb_ui_csrf();
$currency = meb_currency();
$priceUnit = meb_price_per_kwh_unit();
$batteryCap = (float) (meb_config()['weconnect']['battery_capacity_kwh'] ?? 77.0);
$batteryCapLabel = rtrim(rtrim(number_format($batteryCap, 1, '.', ''), '0'), '.');
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
?>
<!DOCTYPE html>
<html lang="<?= meb_h(meb_t('meta.html_lang')) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= meb_h($pageTitle) ?></title>
  <?= meb_ui_theme_init_script() ?>
  <style>
    <?= meb_ui_shared_css() ?>
  </style>
</head>
<body>
<main>
  <?= meb_ui_brand_bar($appName) ?>
  <?= meb_ui_nav('index.php') ?>
  <p class="lede"><?= meb_h(meb_t('index.lede', [
      'price' => (string) $defaultPrice,
      'unit' => $priceUnit,
      'loss' => (string) $lossPct,
  ])) ?></p>

  <?php if ($flash !== ''): ?>
    <p class="msg ok"><?= meb_h($flash) ?></p>
  <?php endif; ?>
  <?php if ($flashErr !== ''): ?>
    <p class="msg err"><?= meb_h($flashErr) ?></p>
  <?php endif; ?>

  <div class="status">
    <?php if ($dbOk): ?>
      <div><span class="pill ok"><?= meb_h(meb_t('index.db_connected')) ?></span>
        <span class="pill"><?= meb_h(meb_tp('index.sessions_count', $sessionCount)) ?></span>
        <?php if ($sessionOk): ?>
          <span class="pill ok"><?= meb_h(meb_t('index.wc_connected')) ?></span>
        <?php else: ?>
          <a class="pill warn" href="login.php" style="text-decoration:none"><?= meb_h(meb_t('index.wc_not_signed_in')) ?></a>
        <?php endif; ?>
      </div>
    <?php else: ?>
      <div><span class="pill warn"><?= meb_h(meb_t('index.db_error')) ?></span>
        <span class="meta"><?= meb_h($dbError) ?></span>
      </div>
    <?php endif; ?>

    <?php if ($lastCron): ?>
      <p class="meta">
        <?= meb_h(meb_t('index.last_cron')) ?>
        <span class="pill <?= $lastCron['ok'] ? 'ok' : 'err' ?>">
          <?= meb_h($lastCron['ok'] ? meb_t('common.ok') : meb_t('common.error')) ?>
        </span>
        <strong class="num"><?= meb_h($lastCron['at']) ?></strong>
        · <?= meb_h($lastCron['message'] !== '' ? $lastCron['message'] : '—') ?>
      </p>
    <?php elseif ($dbOk): ?>
      <p class="meta"><?= meb_h(meb_t('index.no_cron_yet')) ?></p>
    <?php endif; ?>

    <?php if ($latest): ?>
      <p class="meta">
        <?= meb_h(meb_t('index.last_snapshot')) ?>
        <strong class="num"><?= meb_h((string) $latest['captured_at']) ?></strong>
        · SoC <strong class="num"><?= meb_h((string) ($latest['soc_pct'] ?? '—')) ?>%</strong>
        · <?= meb_h(meb_t('index.range')) ?> <strong class="num"><?= meb_h((string) ($latest['range_km'] ?? '—')) ?> km</strong>
        · <?= meb_h(((int) $latest['is_charging'] === 1) ? meb_t('index.charging') : meb_t('index.not_charging')) ?>
        · <?= meb_h((string) ($latest['charge_power_kw'] ?? '0')) ?> kW
        · <?= meb_h((string) ($latest['charging_state'] ?? '—')) ?>
        <?php if (!empty($latest['odometer_km'])): ?>
          · <?= meb_h(meb_t('index.odometer')) ?> <strong class="num"><?= meb_h((string) $latest['odometer_km']) ?> km</strong>
        <?php endif; ?>
      </p>
    <?php elseif ($dbOk): ?>
      <p class="meta"><?= meb_h(meb_t('index.no_snapshot_yet')) ?></p>
    <?php endif; ?>
  </div>

  <?php if ($latestTrips !== null): ?>
    <?php
      $tripDay = (string) $latestTrips['ymd'];
      $tripMonth = substr($tripDay, 0, 7);
      $calDayHref = 'calendar.php?month=' . rawurlencode($tripMonth) . '&day=' . rawurlencode($tripDay) . '#day';
      $dayLabel = meb_format_day_label($tripDay);
      $tripCount = count($latestTrips['trips']);
      $kmHtml = '<strong class="num">' . meb_h(meb_fmt_num($latestTrips['km'], 0)) . ' km</strong>';
    ?>
    <section class="day-detail" id="latest-trips">
      <div class="day-detail-head">
        <h2>
          <a href="<?= meb_h($calDayHref) ?>">
            <?= meb_h(meb_t('index.latest_trips_heading', ['day' => $dayLabel])) ?>
          </a>
        </h2>
        <a class="day-detail-link" href="<?= meb_h($calDayHref) ?>"><?= meb_h(meb_t('index.open_in_calendar')) ?></a>
      </div>
      <p class="sum">
        <?= strtr(meb_h(meb_tp('calendar.day_driven', $tripCount)), ['{km}' => $kmHtml]) ?>
        · <?= meb_h(meb_t('calendar.day_charges', ['count' => count($latestTrips['sessions'])])) ?>
      </p>
      <?= meb_ui_render_trips_table($latestTrips['trips'], $batteryCapLabel) ?>
    </section>
  <?php elseif ($dbOk): ?>
    <h2><?= meb_h(meb_t('calendar.trips_heading')) ?></h2>
    <div class="empty" style="margin-bottom:1.5rem"><?= meb_h(meb_t('index.no_trips_yet')) ?></div>
  <?php endif; ?>

  <section class="day-detail" id="sessions">
    <div class="day-detail-head">
      <h2>
        <a href="sessions.php"><?= meb_h(meb_t('index.recent_sessions_heading')) ?></a>
      </h2>
      <a class="day-detail-link" href="sessions.php"><?= meb_h(meb_t('common.more')) ?></a>
    </div>
    <?php if ($sessions === []): ?>
      <div class="empty"><?= meb_h(meb_t('index.no_sessions')) ?></div>
    <?php else: ?>
      <?php if ($sessionCount > count($sessions)): ?>
        <p class="sum">
          <?= meb_h(meb_t('index.recent_sessions_meta', [
              'shown' => (string) count($sessions),
              'total' => (string) $sessionCount,
          ])) ?>
        </p>
      <?php endif; ?>

      <?= meb_ui_render_sessions_table($sessions, $csrf, $defaultPrice, $lossPct, $currency, $priceUnit, false) ?>
    <?php endif; ?>
  </section>
</main>
</body>
</html>
