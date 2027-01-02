<?php
declare(strict_types=1);

/**
 * Charts — distance (km), consumption vs. temperature, distance x temperature,
 * charging spend, cost per 100 km, and price tiers (yearly and monthly views).
 */

require __DIR__ . '/meb_ui.php';

meb_ui_bootstrap();
meb_ui_send_security_headers(true);
$appName = meb_app_name();
$pageTitle = meb_t('title.charts', ['app' => $appName]);
meb_ui_require_unlock($pageTitle);

$error = '';
$years = [];
$year = isset($_GET['year']) ? (int) $_GET['year'] : 0;
$monthYm = trim((string) ($_GET['month'] ?? ''));
if ($monthYm !== '' && !preg_match('/^\d{4}-\d{2}$/', $monthYm)) {
    $monthYm = '';
}

$daily = [];
$dailyDuration = [];
$dailyCharging = [];
$socReadings = [];
$yearSeries = null;
$monthSeries = null;
$driveTimeYearSeries = null;
$driveTimeMonthSeries = null;
$driveTimeAllSeries = null;
$chgYearSeries = null;
$chgMonthSeries = null;
$cost100YearSeries = null;
$cost100MonthSeries = null;
$consTempSeries = null;
$distTempSeries = null;
$pricePie = null;
$view = 'years'; // years | year | month

try {
    meb_ensure_schema();
    $daily = meb_trips_daily_km();
    $dailyDuration = meb_trips_daily_duration();
    $dailyCharging = meb_charging_daily_stats();

    $yearSet = [];
    foreach (meb_trips_years($daily) as $y) {
        $yearSet[$y] = true;
    }
    foreach (array_keys($dailyCharging) as $day) {
        $yearSet[(int) substr($day, 0, 4)] = true;
    }
    $years = array_map('intval', array_keys($yearSet));
    rsort($years);

    if ($monthYm !== '') {
        $socReadings = meb_soc_readings();
        $monthSeries = meb_trips_month_series($monthYm, $daily);
        $driveTimeMonthSeries = meb_drive_time_month_series($monthYm, $dailyDuration);
        $chgMonthSeries = meb_charging_month_series($monthYm, $dailyCharging);
        $year = (int) substr($monthYm, 0, 4);
        $mIdx = (int) substr($monthYm, 5, 2) - 1;
        $tmpYear = meb_cost_per_100km_year_series(
            $year,
            meb_trips_year_series($year, $daily),
            meb_charging_year_series($year, $dailyCharging),
            meb_monthly_soc_bounds($socReadings)
        );
        $monthAvg100 = $tmpYear['values'][$mIdx] ?? null;
        $cost100MonthSeries = meb_cost_per_100km_month_series(
            $monthYm,
            $monthSeries,
            $chgMonthSeries,
            meb_daily_soc_bounds($socReadings),
            $monthAvg100
        );
        $pricePie = meb_kwh_by_price_for_period(null, $monthYm);
        $view = 'month';
    } elseif ($year >= 2000 && $year <= 2100) {
        $socReadings = meb_soc_readings();
        $yearSeries = meb_trips_year_series($year, $daily);
        $driveTimeYearSeries = meb_drive_time_year_series($year, $dailyDuration);
        $chgYearSeries = meb_charging_year_series($year, $dailyCharging);
        $cost100YearSeries = meb_cost_per_100km_year_series(
            $year,
            $yearSeries,
            $chgYearSeries,
            meb_monthly_soc_bounds($socReadings)
        );
        $consTempSeries = meb_consumption_temp_series($year, null, $daily);
        $distTempSeries = meb_consumption_by_distance_temp_db($year);
        $pricePie = meb_kwh_by_price_for_period($year, null);
        $priceStacked = meb_price_stacked_for_year($year, $pricePie['slices']);
        $view = 'year';
    } elseif (count($years) === 1) {
        $socReadings = meb_soc_readings();
        $year = $years[0];
        $yearSeries = meb_trips_year_series($year, $daily);
        $driveTimeYearSeries = meb_drive_time_year_series($year, $dailyDuration);
        $chgYearSeries = meb_charging_year_series($year, $dailyCharging);
        $cost100YearSeries = meb_cost_per_100km_year_series(
            $year,
            $yearSeries,
            $chgYearSeries,
            meb_monthly_soc_bounds($socReadings)
        );
        $consTempSeries = meb_consumption_temp_series($year, null, $daily);
        $distTempSeries = meb_consumption_by_distance_temp_db($year);
        $pricePie = meb_kwh_by_price_for_period($year, null);
        $priceStacked = meb_price_stacked_for_year($year, $pricePie['slices']);
        $view = 'year';
    } else {
        $socReadings = meb_soc_readings();
        $monthlySocBounds = meb_monthly_soc_bounds($socReadings);
        $driveTimeAllSeries = meb_drive_time_all_series($dailyDuration);
        $consTempSeries = meb_consumption_temp_series(null, null, $daily);
        $distTempSeries = meb_consumption_by_distance_temp_db(null);
        $pricePie = meb_kwh_by_price_for_period(null, null);
    }
} catch (Throwable $e) {
    meb_log('trips DB: ' . $e->getMessage(), false);
    $error = meb_t('common.err_db_unavailable');
}

$currency = meb_currency();
$priceUnit = meb_price_per_kwh_unit();
$cost100Unit = meb_cost_per_100km_unit();

$chartsPayload = [];
if ($view === 'year' && $yearSeries !== null && $chgYearSeries !== null && $cost100YearSeries !== null) {
    $monthLinks = array_map(
        static fn (int $i): ?string => (($yearSeries['km'][$i] ?? null) !== null || ($chgYearSeries['cost'][$i] ?? null) !== null)
            ? 'trips.php?month=' . rawurlencode(sprintf('%04d-%02d', $year, $i + 1))
            : null,
        range(0, 11)
    );
    $chartsPayload = [
        [
            'id' => 'tripsChart',
            'label' => meb_t('charts.mileage'),
            'labels' => $yearSeries['labels'],
            'values' => $yearSeries['km'],
            'avg' => $yearSeries['avg'],
            'unit' => 'km',
            'decimals' => 0,
            'avgDecimals' => 1,
            'emptyLabel' => meb_t('charts.no_drive'),
            'barColor' => '#5f8f6a',
            'hoverColor' => '#0f4c3a',
            'avgColor' => '#3d6f8c',
            'links' => $monthLinks,
        ],
        [
            'id' => 'cost100Chart',
            'label' => meb_t('charts.cost_100km'),
            'labels' => $cost100YearSeries['labels'],
            'values' => $cost100YearSeries['values'],
            'avg' => $cost100YearSeries['avg'],
            'unit' => $cost100Unit,
            'decimals' => 0,
            'avgDecimals' => 0,
            'emptyLabel' => meb_t('charts.no_data'),
            'barColor' => '#8b5a7c',
            'hoverColor' => '#5f3753',
            'avgColor' => '#3d6f8c',
            'links' => $monthLinks,
        ],
        [
            'id' => 'costChart',
            'label' => meb_t('charts.spent'),
            'labels' => $chgYearSeries['labels'],
            'values' => $chgYearSeries['cost'],
            'avg' => $chgYearSeries['cost_avg'],
            'unit' => $currency,
            'decimals' => 0,
            'avgDecimals' => 0,
            'emptyLabel' => meb_t('charts.no_charging'),
            'barColor' => '#c27d38',
            'hoverColor' => '#8f561d',
            'avgColor' => '#3d6f8c',
            'links' => $monthLinks,
        ],
        [
            'id' => 'priceChart',
            'label' => meb_t('charts.avg_price'),
            'labels' => $chgYearSeries['labels'],
            'values' => $chgYearSeries['price'],
            'avg' => $chgYearSeries['price_avg'],
            'unit' => $priceUnit,
            'decimals' => 2,
            'avgDecimals' => 2,
            'emptyLabel' => meb_t('charts.no_charging'),
            'barColor' => '#4a7c9b',
            'hoverColor' => '#28526e',
            'avgColor' => '#3d6f8c',
            'links' => $monthLinks,
            'stacked' => isset($priceStacked) && $priceStacked['datasets'] !== [],
            'monthAvg' => $priceStacked['month_avg'] ?? $chgYearSeries['price'],
            'stackedDatasets' => $priceStacked['datasets'] ?? [],
        ],
    ];
    if ($driveTimeYearSeries !== null) {
        $chartsPayload[] = [
            'id' => 'driveTimeChart',
            'label' => meb_t('charts.drive_time'),
            'labels' => $driveTimeYearSeries['labels'],
            'values' => $driveTimeYearSeries['hours'],
            'avg' => $driveTimeYearSeries['avg_hours'],
            'unit' => meb_t('unit.hour_short'),
            'decimals' => 1,
            'avgDecimals' => 1,
            'durationScale' => 3600,
            'emptyLabel' => meb_t('charts.no_drive'),
            'barColor' => '#5b6ca8',
            'hoverColor' => '#3b4878',
            'avgColor' => '#3d6f8c',
            'links' => $monthLinks,
        ];
    }
} elseif ($view === 'month' && $monthSeries !== null && $chgMonthSeries !== null && $cost100MonthSeries !== null) {
    $chartsPayload = [
        [
            'id' => 'tripsChart',
            'label' => meb_t('charts.mileage'),
            'labels' => $monthSeries['labels'],
            'values' => $monthSeries['km'],
            'avg' => $monthSeries['avg'],
            'unit' => 'km',
            'decimals' => 0,
            'avgDecimals' => 1,
            'emptyLabel' => meb_t('charts.no_drive'),
            'barColor' => '#5f8f6a',
            'hoverColor' => '#0f4c3a',
            'avgColor' => '#3d6f8c',
            'links' => null,
        ],
        [
            'id' => 'cost100Chart',
            'label' => meb_t('charts.cost_100km'),
            'labels' => $cost100MonthSeries['labels'],
            'values' => $cost100MonthSeries['values'],
            'avg' => $cost100MonthSeries['avg'],
            'unit' => $cost100Unit,
            'decimals' => 0,
            'avgDecimals' => 0,
            'emptyLabel' => meb_t('charts.no_data_min_km'),
            'barColor' => '#8b5a7c',
            'hoverColor' => '#5f3753',
            'avgColor' => '#3d6f8c',
            'links' => null,
        ],
        [
            'id' => 'costChart',
            'label' => meb_t('charts.spent'),
            'labels' => $chgMonthSeries['labels'],
            'values' => $chgMonthSeries['cost'],
            'avg' => $chgMonthSeries['cost_avg'],
            'unit' => $currency,
            'decimals' => 0,
            'avgDecimals' => 0,
            'emptyLabel' => meb_t('charts.no_charging'),
            'barColor' => '#c27d38',
            'hoverColor' => '#8f561d',
            'avgColor' => '#3d6f8c',
            'links' => null,
        ],
        [
            'id' => 'priceChart',
            'label' => meb_t('charts.avg_price'),
            'labels' => $chgMonthSeries['labels'],
            'values' => $chgMonthSeries['price'],
            'avg' => $chgMonthSeries['price_avg'],
            'unit' => $priceUnit,
            'decimals' => 2,
            'avgDecimals' => 2,
            'emptyLabel' => meb_t('charts.no_charging'),
            'barColor' => '#4a7c9b',
            'hoverColor' => '#28526e',
            'avgColor' => '#b84a39',
            'links' => null,
        ],
    ];
    if ($driveTimeMonthSeries !== null) {
        $chartsPayload[] = [
            'id' => 'driveTimeChart',
            'label' => meb_t('charts.drive_time'),
            'labels' => $driveTimeMonthSeries['labels'],
            'values' => $driveTimeMonthSeries['minutes'],
            'avg' => $driveTimeMonthSeries['avg_minutes'],
            'unit' => 'min',
            'decimals' => 0,
            'avgDecimals' => 0,
            'durationScale' => 60,
            'emptyLabel' => meb_t('charts.no_drive'),
            'barColor' => '#5b6ca8',
            'hoverColor' => '#3b4878',
            'avgColor' => '#3d6f8c',
            'links' => null,
        ];
    }
} elseif ($view === 'years' && $driveTimeAllSeries !== null && $driveTimeAllSeries['labels'] !== []) {
    $chartsPayload = [
        [
            'id' => 'driveTimeChart',
            'label' => meb_t('charts.drive_time'),
            'labels' => $driveTimeAllSeries['labels'],
            'values' => $driveTimeAllSeries['hours'],
            'avg' => $driveTimeAllSeries['avg_hours'],
            'unit' => meb_t('unit.hour_short'),
            'decimals' => 1,
            'avgDecimals' => 1,
            'durationScale' => 3600,
            'emptyLabel' => meb_t('charts.no_drive'),
            'barColor' => '#5b6ca8',
            'hoverColor' => '#3b4878',
            'avgColor' => '#3d6f8c',
            'links' => $driveTimeAllSeries['links'],
        ],
    ];
}

$piePayload = null;
if ($pricePie !== null && $pricePie['slices'] !== []) {
    $piePayload = [
        'labels' => array_map(
            static fn (array $s): string => $s['label'] . ' (' . meb_fmt_num($s['pct'], 1) . ' %)',
            $pricePie['slices']
        ),
        'rawLabels' => array_column($pricePie['slices'], 'label'),
        'values' => array_column($pricePie['slices'], 'kwh'),
        'pcts' => array_column($pricePie['slices'], 'pct'),
        'total' => $pricePie['total_kwh'],
    ];
}

$consTempPayload = null;
if ($consTempSeries !== null && $consTempSeries['labels'] !== []) {
    $hasAny = false;
    foreach ($consTempSeries['consumption'] as $v) {
        if ($v !== null) {
            $hasAny = true;
            break;
        }
    }
    if (!$hasAny) {
        foreach ($consTempSeries['temp'] as $v) {
            if ($v !== null) {
                $hasAny = true;
                break;
            }
        }
    }
    if ($hasAny) {
        $consTempPayload = [
            'labels' => $consTempSeries['labels'],
            'consumption' => $consTempSeries['consumption'],
            'temp' => $consTempSeries['temp'],
            'links' => $consTempSeries['links'],
        ];
    }
}

$distTempPayload = null;
if ($distTempSeries !== null && $distTempSeries['labels'] !== []) {
    $hasAnyDt = false;
    foreach (['short', 'medium'] as $bk) {
        foreach ($distTempSeries[$bk]['values'] as $v) {
            if ($v !== null) {
                $hasAnyDt = true;
                break 2;
            }
        }
    }
    if ($hasAnyDt) {
        $distTempPayload = [
            'labels' => $distTempSeries['labels'],
            'fullLabels' => $distTempSeries['full_labels'],
            'short' => [
                'values' => $distTempSeries['short']['values'],
                'trips' => $distTempSeries['short']['trips'],
                'km' => $distTempSeries['short']['km'],
            ],
            'medium' => [
                'values' => $distTempSeries['medium']['values'],
                'trips' => $distTempSeries['medium']['trips'],
                'km' => $distTempSeries['medium']['km'],
            ],
        ];
    }
}

$jsI18n = [
    'lang' => meb_lang(),
    'locale' => meb_t('meta.js_locale'),
    'avgLabel' => meb_t('charts.js_avg'),
    'consLegend' => meb_t('charts.js_cons_legend'),
    'tempLegend' => meb_t('charts.js_temp_legend'),
    'consPrefix' => meb_t('charts.js_cons_prefix'),
    'tempPrefix' => meb_t('charts.js_temp_prefix'),
    'distShort' => meb_t('charts.dist_short'),
    'distMedium' => meb_t('charts.dist_medium'),
    'lowData' => meb_t('charts.js_low_data'),
    'noData' => meb_t('charts.js_no_data'),
    'diffPrefix' => meb_t('charts.js_diff_prefix'),
    'tempAxis' => meb_t('charts.js_temp_axis'),
    'unitDay' => meb_t('unit.day_short'),
    'unitHour' => meb_t('unit.hour_short'),
    'unitMin' => meb_t('unit.min_short'),
    'tripsForms' => meb_lang_catalog()['charts.trips_count'] ?? ['one' => '{count} trip', 'other' => '{count} trips'],
];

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
    main { width: min(720px, calc(100% - 2rem)); }
    .back { margin: 0 0 1rem; }
    .back a { color: var(--accent); }
    .year-list { display: grid; gap: 0.75rem; }
    .year-card {
      display: block;
      background: var(--card);
      border: 1px solid var(--line);
      padding: 1rem 1.15rem;
      color: inherit;
      text-decoration: none;
    }
    .year-card:hover { border-color: var(--accent); }
    .year-card strong {
      font-size: clamp(1.5rem, 4vw, 1.9rem);
      color: var(--accent);
      letter-spacing: -0.03em;
    }
    .chart-title {
      margin: 1.5rem 0 0.4rem;
      font-size: 1.1rem;
      font-weight: 700;
      letter-spacing: -0.01em;
    }
    .chart-title:first-of-type { margin-top: 0.5rem; }
    .chart-panel {
      background: var(--card);
      border: 1px solid var(--line);
      padding: 1rem 0.75rem 0.5rem;
      margin: 0 0 1.25rem;
    }
    .chart-wrap {
      position: relative;
      height: min(340px, 56vw);
      min-height: 230px;
    }
    .pie-wrap {
      position: relative;
      height: min(360px, 78vw);
      min-height: 260px;
    }
    .chart-meta {
      display: flex;
      flex-wrap: wrap;
      gap: 0.5rem 1.25rem;
      margin: 0 0 0.65rem;
      color: var(--muted);
      font-size: 0.92rem;
    }
    .chart-meta strong { color: var(--ink); font-variant-numeric: tabular-nums; }
    .month-links {
      display: flex;
      flex-wrap: wrap;
      gap: 0.45rem;
      margin: 0 0 1.25rem;
    }
    .month-links a, .month-links span {
      display: inline-block;
      padding: 0.25rem 0.55rem;
      border: 1px solid var(--line);
      font-size: 0.85rem;
      text-decoration: none;
      color: var(--accent);
      background: var(--card);
    }
    .month-links span { color: var(--muted); }
    .hint-tap { margin: 0.35rem 0 0; color: var(--muted); font-size: 0.85rem; }
  </style>
</head>
<body>
<main>
  <?= meb_ui_brand_bar($appName) ?>
  <?= meb_ui_nav('trips.php') ?>

  <?php if ($error !== ''): ?>
    <p class="msg err"><?= meb_h($error) ?></p>

  <?php elseif ($view === 'month' && $monthSeries !== null && $chgMonthSeries !== null && $cost100MonthSeries !== null): ?>
    <p class="back">
      <a href="trips.php?year=<?= (int) $year ?>"><?= meb_h(meb_t('charts.back_year', ['year' => $year])) ?></a>
    </p>
    <p class="lede"><?= meb_h(meb_t('charts.month_lede', ['month' => $monthSeries['label']])) ?></p>

    <h2 class="chart-title"><?= meb_h(meb_t('charts.title_km')) ?></h2>
    <div class="chart-meta">
      <span><?= meb_h(meb_t('common.total')) ?> <strong class="num"><?= meb_h(meb_fmt_num($monthSeries['total'], 0)) ?> km</strong></span>
      <?php if ($monthSeries['avg'] !== null): ?>
        <span><?= meb_h(meb_t('charts.avg_drive_day')) ?> <strong class="num"><?= meb_h(meb_fmt_num($monthSeries['avg'], 1)) ?> km</strong></span>
      <?php endif; ?>
    </div>
    <div class="chart-panel">
      <div class="chart-wrap"><canvas id="tripsChart" aria-label="<?= meb_h(meb_t('charts.aria_daily_km')) ?>"></canvas></div>
      <p class="hint-tap"><?= meb_h(meb_t('charts.hint_tap_day')) ?></p>
    </div>

    <h2 class="chart-title"><?= meb_h(meb_t('charts.title_cost_100km')) ?></h2>
    <div class="chart-meta">
      <?php if ($cost100MonthSeries['avg'] !== null): ?>
        <span><?= meb_h(meb_t('charts.month_avg')) ?> <strong class="num"><?= meb_h(meb_fmt_num($cost100MonthSeries['avg'], 0) . ' ' . $cost100Unit) ?></strong></span>
      <?php else: ?>
        <span><?= meb_h(meb_t('charts.not_enough_data')) ?></span>
      <?php endif; ?>
    </div>
    <div class="chart-panel">
      <div class="chart-wrap"><canvas id="cost100Chart" aria-label="<?= meb_h(meb_t('charts.aria_daily_cost100')) ?>"></canvas></div>
      <p class="hint-tap"><?= meb_h(meb_t('charts.hint_daily_cost100', ['unit' => $priceUnit])) ?></p>
    </div>

    <h2 class="chart-title"><?= meb_h(meb_t('charts.title_spent')) ?></h2>
    <div class="chart-meta">
      <span><?= meb_h(meb_t('common.total')) ?> <strong class="num"><?= meb_h(meb_fmt_num($chgMonthSeries['cost_total'], 0) . ' ' . $currency) ?></strong></span>
      <?php if ($chgMonthSeries['cost_avg'] !== null): ?>
        <span><?= meb_h(meb_t('charts.avg_charge_day')) ?> <strong class="num"><?= meb_h(meb_fmt_num($chgMonthSeries['cost_avg'], 0) . ' ' . $currency) ?></strong></span>
      <?php endif; ?>
    </div>
    <div class="chart-panel">
      <div class="chart-wrap"><canvas id="costChart" aria-label="<?= meb_h(meb_t('charts.aria_daily_spent')) ?>"></canvas></div>
    </div>

    <h2 class="chart-title"><?= meb_h(meb_t('charts.title_avg_price')) ?></h2>
    <div class="chart-meta">
      <?php if ($chgMonthSeries['price_avg'] !== null): ?>
        <span><?= meb_h(meb_t('charts.month_weighted_avg')) ?> <strong class="num"><?= meb_h(meb_fmt_num($chgMonthSeries['price_avg'], 2) . ' ' . $priceUnit) ?></strong></span>
      <?php else: ?>
        <span><?= meb_h(meb_t('charts.no_charging_month')) ?></span>
      <?php endif; ?>
    </div>
    <div class="chart-panel">
      <div class="chart-wrap"><canvas id="priceChart" aria-label="<?= meb_h(meb_t('charts.aria_daily_price')) ?>"></canvas></div>
    </div>

  <?php elseif ($view === 'year' && $yearSeries !== null && $chgYearSeries !== null && $cost100YearSeries !== null): ?>
    <p class="back"><a href="trips.php"><?= meb_h(meb_t('charts.back_all_years')) ?></a></p>
    <p class="lede"><?= meb_h(meb_t('charts.year_lede', ['year' => (int) $yearSeries['year']])) ?></p>

    <div class="month-links">
      <?php for ($i = 0; $i < 12; $i++): ?>
        <?php
          $mKm = $yearSeries['km'][$i] ?? null;
          $mCost = $chgYearSeries['cost'][$i] ?? null;
          $ymLink = sprintf('%04d-%02d', $yearSeries['year'], $i + 1);
          $lab = $yearSeries['labels'][$i];
        ?>
        <?php if ($mKm !== null || $mCost !== null): ?>
          <a href="trips.php?month=<?= meb_h($ymLink) ?>"><?= meb_h($lab) ?><?= $mKm !== null ? ' · ' . meb_h((string) $mKm) : '' ?></a>
        <?php else: ?>
          <span><?= meb_h($lab) ?></span>
        <?php endif; ?>
      <?php endfor; ?>
    </div>

    <h2 class="chart-title"><?= meb_h(meb_t('charts.title_km')) ?></h2>
    <div class="chart-meta">
      <span><?= meb_h(meb_t('common.total')) ?> <strong class="num"><?= meb_h(meb_fmt_num($yearSeries['total'], 0)) ?> km</strong></span>
      <?php if ($yearSeries['avg'] !== null): ?>
        <span><?= meb_h(meb_t('charts.avg_drive_month')) ?> <strong class="num"><?= meb_h(meb_fmt_num($yearSeries['avg'], 1)) ?> km</strong></span>
      <?php endif; ?>
    </div>
    <div class="chart-panel">
      <div class="chart-wrap"><canvas id="tripsChart" aria-label="<?= meb_h(meb_t('charts.aria_monthly_km')) ?>"></canvas></div>
      <p class="hint-tap"><?= meb_h(meb_t('charts.hint_tap_month')) ?></p>
    </div>

    <?php if ($consTempPayload !== null && $consTempSeries !== null): ?>
      <h2 class="chart-title"><?= meb_h(meb_t('charts.title_cons_temp')) ?></h2>
      <div class="chart-meta">
        <?php if ($consTempSeries['avg_consumption'] !== null): ?>
          <span><?= meb_h(meb_t('charts.year_avg')) ?> <strong class="num"><?= meb_h(meb_fmt_num($consTempSeries['avg_consumption'], 1)) ?> kWh/100 km</strong></span>
        <?php endif; ?>
        <?php if ($consTempSeries['avg_temp'] !== null): ?>
          <span><?= meb_h(meb_t('stats.drive_temp')) ?> <strong class="num"><?= meb_h(meb_fmt_num($consTempSeries['avg_temp'], 1)) ?> °C</strong></span>
        <?php endif; ?>
        <?php foreach ($consTempSeries['bands'] as $b): ?>
          <?php if ($b['consumption'] !== null): ?>
            <span><?= meb_h($b['label']) ?>: <strong class="num"><?= meb_h(meb_fmt_num($b['consumption'], 1)) ?></strong></span>
          <?php endif; ?>
        <?php endforeach; ?>
      </div>
      <div class="chart-panel">
        <div class="chart-wrap"><canvas id="consTempChart" aria-label="<?= meb_h(meb_t('charts.aria_cons_temp')) ?>"></canvas></div>
      </div>
    <?php endif; ?>

    <?php if ($distTempPayload !== null && $distTempSeries !== null): ?>
      <h2 class="chart-title"><?= meb_h(meb_t('charts.title_dist_temp')) ?></h2>
      <div class="chart-meta">
        <?php if ($distTempSeries['short']['avg'] !== null): ?>
          <span><?= meb_h(meb_t('charts.dist_short')) ?> <strong class="num"><?= meb_h(meb_fmt_num($distTempSeries['short']['avg'], 1)) ?> kWh/100 km</strong> (<?= meb_h(meb_tp('charts.trips_count', (int) $distTempSeries['short']['total_trips'])) ?> · <?= meb_h(meb_fmt_num($distTempSeries['short']['total_km'], 0)) ?> km)</span>
        <?php endif; ?>
        <?php if ($distTempSeries['medium']['avg'] !== null): ?>
          <span><?= meb_h(meb_t('charts.dist_medium')) ?> <strong class="num"><?= meb_h(meb_fmt_num($distTempSeries['medium']['avg'], 1)) ?> kWh/100 km</strong> (<?= meb_h(meb_tp('charts.trips_count', (int) $distTempSeries['medium']['total_trips'])) ?> · <?= meb_h(meb_fmt_num($distTempSeries['medium']['total_km'], 0)) ?> km)</span>
        <?php endif; ?>
      </div>
      <div class="chart-panel">
        <div class="chart-wrap"><canvas id="distTempChart" aria-label="<?= meb_h(meb_t('charts.aria_dist_temp')) ?>"></canvas></div>
        <p class="hint-tap"><?= meb_h(meb_t('charts.hint_dist_temp', ['min_trips' => (int) $distTempSeries['min_trips'], 'min_km' => (int) $distTempSeries['min_km']])) ?></p>
      </div>
    <?php endif; ?>

    <h2 class="chart-title"><?= meb_h(meb_t('charts.title_cost_100km')) ?></h2>
    <div class="chart-meta">
      <?php if ($cost100YearSeries['avg'] !== null): ?>
        <span><?= meb_h(meb_t('charts.year_weighted_avg')) ?> <strong class="num"><?= meb_h(meb_fmt_num($cost100YearSeries['avg'], 0) . ' ' . $cost100Unit) ?></strong></span>
      <?php else: ?>
        <span><?= meb_h(meb_t('charts.not_enough_data')) ?></span>
      <?php endif; ?>
    </div>
    <div class="chart-panel">
      <div class="chart-wrap"><canvas id="cost100Chart" aria-label="<?= meb_h(meb_t('charts.aria_monthly_cost100')) ?>"></canvas></div>
    </div>

    <h2 class="chart-title"><?= meb_h(meb_t('charts.title_spent')) ?></h2>
    <div class="chart-meta">
      <span><?= meb_h(meb_t('common.total')) ?> <strong class="num"><?= meb_h(meb_fmt_num($chgYearSeries['cost_total'], 0) . ' ' . $currency) ?></strong></span>
      <?php if ($chgYearSeries['cost_avg'] !== null): ?>
        <span><?= meb_h(meb_t('charts.avg_charge_month')) ?> <strong class="num"><?= meb_h(meb_fmt_num($chgYearSeries['cost_avg'], 0) . ' ' . $currency) ?></strong></span>
      <?php endif; ?>
    </div>
    <div class="chart-panel">
      <div class="chart-wrap"><canvas id="costChart" aria-label="<?= meb_h(meb_t('charts.aria_monthly_spent')) ?>"></canvas></div>
    </div>

    <h2 class="chart-title"><?= meb_h(meb_t('charts.title_avg_price')) ?></h2>
    <div class="chart-meta">
      <?php if ($chgYearSeries['price_avg'] !== null): ?>
        <span><?= meb_h(meb_t('charts.year_weighted_avg')) ?> <strong class="num"><?= meb_h(meb_fmt_num($chgYearSeries['price_avg'], 2) . ' ' . $priceUnit) ?></strong></span>
      <?php else: ?>
        <span><?= meb_h(meb_t('charts.no_charging_year')) ?></span>
      <?php endif; ?>
    </div>
    <div class="chart-panel">
      <div class="chart-wrap"><canvas id="priceChart" aria-label="<?= meb_h(meb_t('charts.aria_monthly_price')) ?>"></canvas></div>
    </div>

  <?php else: ?>
    <p class="lede"><?= meb_h(meb_t('charts.years_lede')) ?></p>
    <?php if ($years === []): ?>
      <div class="empty"><?= meb_h(meb_t('charts.years_empty')) ?></div>
    <?php else: ?>
      <div class="year-list">
        <?php foreach ($years as $y): ?>
          <?php
            $ys = meb_trips_year_series((int) $y, $daily);
            $dtY = meb_drive_time_year_series((int) $y, $dailyDuration);
            $cs = meb_charging_year_series((int) $y, $dailyCharging);
            $c100 = meb_cost_per_100km_year_series((int) $y, $ys, $cs, $monthlySocBounds ?? []);
          ?>
          <a class="year-card" href="trips.php?year=<?= (int) $y ?>">
            <strong><?= (int) $y ?></strong>
            <span class="meta">
              · <?= meb_h(meb_fmt_num($ys['total'], 0)) ?> km
              <?php if ($dtY['total_seconds'] > 0): ?>
                · <?= meb_h(meb_format_duration_seconds($dtY['total_seconds'])) ?>
              <?php endif; ?>
              <?php if ($cs['cost_total'] > 0): ?>
                · <?= meb_h(meb_fmt_num($cs['cost_total'], 0) . ' ' . $currency) ?>
              <?php endif; ?>
              <?php if ($cs['price_avg'] !== null): ?>
                · <?= meb_h(meb_fmt_num($cs['price_avg'], 2) . ' ' . $priceUnit) ?>
              <?php endif; ?>
              <?php if ($c100['avg'] !== null): ?>
                · <?= meb_h(meb_fmt_num($c100['avg'], 0) . ' ' . $cost100Unit) ?>
              <?php endif; ?>
            </span>
          </a>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <?php if ($consTempPayload !== null && $consTempSeries !== null): ?>
      <h2 class="chart-title"><?= meb_h(meb_t('charts.title_cons_temp_all')) ?></h2>
      <div class="chart-meta">
        <?php if ($consTempSeries['avg_consumption'] !== null): ?>
          <span><?= meb_h(meb_t('common.total')) ?> <strong class="num"><?= meb_h(meb_fmt_num($consTempSeries['avg_consumption'], 1)) ?> kWh/100 km</strong></span>
        <?php endif; ?>
        <?php if ($consTempSeries['avg_temp'] !== null): ?>
          <span><?= meb_h(meb_t('stats.drive_temp')) ?> <strong class="num"><?= meb_h(meb_fmt_num($consTempSeries['avg_temp'], 1)) ?> °C</strong></span>
        <?php endif; ?>
        <?php foreach ($consTempSeries['bands'] as $b): ?>
          <?php if ($b['consumption'] !== null): ?>
            <span><?= meb_h($b['label']) ?>: <strong class="num"><?= meb_h(meb_fmt_num($b['consumption'], 1)) ?></strong></span>
          <?php endif; ?>
        <?php endforeach; ?>
      </div>
      <div class="chart-panel">
        <div class="chart-wrap"><canvas id="consTempChart" aria-label="<?= meb_h(meb_t('charts.aria_cons_temp_all')) ?>"></canvas></div>
        <p class="hint-tap"><?= meb_h(meb_t('charts.hint_tap_month_short')) ?></p>
      </div>
    <?php endif; ?>

    <?php if ($distTempPayload !== null && $distTempSeries !== null): ?>
      <h2 class="chart-title"><?= meb_h(meb_t('charts.title_dist_temp_all')) ?></h2>
      <div class="chart-meta">
        <?php if ($distTempSeries['short']['avg'] !== null): ?>
          <span><?= meb_h(meb_t('charts.dist_short')) ?> <strong class="num"><?= meb_h(meb_fmt_num($distTempSeries['short']['avg'], 1)) ?> kWh/100 km</strong> (<?= meb_h(meb_tp('charts.trips_count', (int) $distTempSeries['short']['total_trips'])) ?> · <?= meb_h(meb_fmt_num($distTempSeries['short']['total_km'], 0)) ?> km)</span>
        <?php endif; ?>
        <?php if ($distTempSeries['medium']['avg'] !== null): ?>
          <span><?= meb_h(meb_t('charts.dist_medium')) ?> <strong class="num"><?= meb_h(meb_fmt_num($distTempSeries['medium']['avg'], 1)) ?> kWh/100 km</strong> (<?= meb_h(meb_tp('charts.trips_count', (int) $distTempSeries['medium']['total_trips'])) ?> · <?= meb_h(meb_fmt_num($distTempSeries['medium']['total_km'], 0)) ?> km)</span>
        <?php endif; ?>
      </div>
      <div class="chart-panel">
        <div class="chart-wrap"><canvas id="distTempChart" aria-label="<?= meb_h(meb_t('charts.aria_dist_temp_all')) ?>"></canvas></div>
        <p class="hint-tap"><?= meb_h(meb_t('charts.hint_dist_temp', ['min_trips' => (int) $distTempSeries['min_trips'], 'min_km' => (int) $distTempSeries['min_km']])) ?></p>
      </div>
    <?php endif; ?>
  <?php endif; ?>

  <?php if ($error === '' && $pricePie !== null && $pricePie['slices'] !== []): ?>
    <h2 class="chart-title"><?= meb_h(meb_t('charts.title_pie')) ?></h2>
    <div class="chart-meta">
      <span><?= meb_h(meb_t('common.total')) ?> <strong class="num"><?= meb_h(meb_fmt_num($pricePie['total_kwh'], 1)) ?> kWh</strong></span>
      <span><?= meb_h(meb_t('charts.price_tiers')) ?> <strong class="num"><?= (int) count($pricePie['slices']) ?></strong></span>
    </div>
    <div class="chart-panel">
      <div class="pie-wrap"><canvas id="pricePieChart" aria-label="<?= meb_h(meb_t('charts.aria_pie')) ?>"></canvas></div>
    </div>
  <?php endif; ?>

  <?php if ($error === '' && $view === 'month' && $driveTimeMonthSeries !== null): ?>
    <h2 class="chart-title"><?= meb_h(meb_t('charts.title_drive_time')) ?></h2>
    <div class="chart-meta">
      <span><?= meb_h(meb_t('common.total')) ?> <strong class="num"><?= meb_h(meb_format_duration_seconds($driveTimeMonthSeries['total_seconds'])) ?></strong></span>
      <?php if ($driveTimeMonthSeries['avg_seconds'] !== null): ?>
        <span><?= meb_h(meb_t('charts.avg_drive_day')) ?> <strong class="num"><?= meb_h(meb_format_duration_seconds($driveTimeMonthSeries['avg_seconds'])) ?></strong></span>
      <?php endif; ?>
    </div>
    <div class="chart-panel">
      <div class="chart-wrap"><canvas id="driveTimeChart" aria-label="<?= meb_h(meb_t('charts.aria_daily_drive_time')) ?>"></canvas></div>
      <p class="hint-tap"><?= meb_h(meb_t('charts.hint_drive_time')) ?></p>
    </div>
  <?php elseif ($error === '' && $view === 'year' && $driveTimeYearSeries !== null): ?>
    <h2 class="chart-title"><?= meb_h(meb_t('charts.title_drive_time')) ?></h2>
    <div class="chart-meta">
      <span><?= meb_h(meb_t('common.total')) ?> <strong class="num"><?= meb_h(meb_format_duration_seconds($driveTimeYearSeries['total_seconds'])) ?></strong></span>
      <?php if ($driveTimeYearSeries['avg_seconds'] !== null): ?>
        <span><?= meb_h(meb_t('charts.avg_drive_month')) ?> <strong class="num"><?= meb_h(meb_format_duration_seconds($driveTimeYearSeries['avg_seconds'])) ?></strong></span>
      <?php endif; ?>
    </div>
    <div class="chart-panel">
      <div class="chart-wrap"><canvas id="driveTimeChart" aria-label="<?= meb_h(meb_t('charts.aria_monthly_drive_time')) ?>"></canvas></div>
      <p class="hint-tap"><?= meb_h(meb_t('charts.hint_drive_time')) ?></p>
    </div>
  <?php elseif ($error === '' && $view === 'years' && $driveTimeAllSeries !== null && $driveTimeAllSeries['labels'] !== []): ?>
    <h2 class="chart-title"><?= meb_h(meb_t('charts.title_drive_time_all')) ?></h2>
    <div class="chart-meta">
      <span><?= meb_h(meb_t('common.total')) ?> <strong class="num"><?= meb_h(meb_format_duration_seconds($driveTimeAllSeries['total_seconds'])) ?></strong></span>
      <?php if ($driveTimeAllSeries['avg_seconds'] !== null): ?>
        <span><?= meb_h(meb_t('charts.avg_drive_month')) ?> <strong class="num"><?= meb_h(meb_format_duration_seconds($driveTimeAllSeries['avg_seconds'])) ?></strong></span>
      <?php endif; ?>
    </div>
    <div class="chart-panel">
      <div class="chart-wrap"><canvas id="driveTimeChart" aria-label="<?= meb_h(meb_t('charts.aria_all_drive_time')) ?>"></canvas></div>
      <p class="hint-tap"><?= meb_h(meb_t('charts.hint_drive_time')) ?> <?= meb_h(meb_t('charts.hint_tap_month_short')) ?></p>
    </div>
  <?php endif; ?>
</main>

<?php if ($chartsPayload !== [] || $piePayload !== null || $consTempPayload !== null || $distTempPayload !== null): ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js" integrity="sha384-vsrfeLOOY6KuIYKDlmVH5UiBmgIdB1oEf7p01YgWHuqmOHfZr374+odEv96n9tNC" crossorigin="anonymous"></script>
<script>
(() => {
  if (typeof Chart === 'undefined') return;
  const i18n = <?= json_encode($jsI18n, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;
  const charts = <?= json_encode($chartsPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;
  const consTemp = <?= json_encode($consTempPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;
  const distTemp = <?= json_encode($distTempPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;
  const pie = <?= json_encode($piePayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;
  const readTheme = () => {
    const cs = getComputedStyle(document.documentElement);
    const isDark = document.documentElement.getAttribute('data-theme') === 'dark';
    const v = (name, fb) => (cs.getPropertyValue(name) || '').trim() || fb;
    return {
      isDark,
      ink: v('--ink', isDark ? '#ece8df' : '#1c1a16'),
      muted: v('--muted', isDark ? '#a39c8f' : '#6b6458'),
      line: v('--line', isDark ? '#2d322e' : '#d7d0c3'),
      card: v('--card', isDark ? '#1c201e' : '#fffdf8'),
      grid: v('--chart-grid', isDark ? 'rgba(163,156,143,0.22)' : 'rgba(107,100,88,0.25)'),
      consAxis: isDark ? '#52b788' : '#3d8c7a',
      tempAxis: isDark ? '#f08a65' : '#b84a39',
      tempTitle: isDark ? '#f29370' : '#d95f36',
    };
  };
  let theme = readTheme();
  const chartEntries = [];
  const palette = [
    '#5f8f6a', '#4a7c9b', '#c27d38', '#8b5a7c', '#b84a39',
    '#3d8c7a', '#d4a843', '#6b6458', '#7a9a5a', '#5b6ca8',
  ];

  const fmt = (val, decimals) => Number(val).toLocaleString(i18n.locale, {
    minimumFractionDigits: decimals,
    maximumFractionDigits: decimals,
  });

  const fmtDuration = (totalSeconds) => {
    const s = Math.max(0, Math.round(Number(totalSeconds)));
    const days = Math.floor(s / 86400);
    const hours = Math.floor((s % 86400) / 3600);
    const mins = Math.floor((s % 3600) / 60);
    const parts = [];
    if (days > 0) parts.push(days + (i18n.unitDay || 'd'));
    if (hours > 0 || days > 0) parts.push(hours + (i18n.unitHour || 'h'));
    parts.push(mins + (i18n.unitMin || 'm'));
    return parts.join(' ');
  };

  const fmtTrips = (n) => {
    const abs = Math.abs(Number(n));
    const forms = i18n.tripsForms || {};
    let tpl;
    if (i18n.lang === 'cs') {
      tpl = abs === 1 ? forms.one : (abs >= 2 && abs <= 4 ? forms.few : forms.other);
    } else {
      tpl = abs === 1 ? forms.one : forms.other;
    }
    return String(tpl || forms.other || '{count}').replace('{count}', String(n));
  };

  charts.forEach((cfg) => {
    const el = document.getElementById(cfg.id);
    if (!el) return;
    const labels = cfg.labels;
    const avg = cfg.avg === null || cfg.avg === undefined ? null : Number(cfg.avg);
    const avgLine = avg === null ? labels.map(() => null) : labels.map(() => avg);
    const isStacked = Boolean(cfg.stacked && cfg.stackedDatasets && cfg.stackedDatasets.length);

    let datasets;
    if (isStacked) {
      datasets = cfg.stackedDatasets.map((ds, i) => ({
        type: 'bar',
        label: ds.label,
        data: ds.values.map((v) => (v === null ? null : Number(v))),
        backgroundColor: palette[i % palette.length],
        borderWidth: 0,
        borderRadius: 0,
        maxBarThickness: 28,
        stack: 'prices',
        order: 2,
        _kwh: ds.kwh,
        _pct: ds.pct,
      }));
      datasets.push({
        type: 'line',
        label: i18n.avgLabel,
        _isAvg: true,
        data: avgLine,
        borderColor: cfg.avgColor,
        backgroundColor: cfg.avgColor,
        borderWidth: 2,
        pointRadius: 0,
        pointHoverRadius: 0,
        tension: 0,
        stack: 'avg',
        order: 1,
      });
    } else {
      const values = cfg.values.map((v) => (v === null ? null : Number(v)));
      datasets = [
        {
          type: 'bar',
          label: cfg.label,
          data: values,
          backgroundColor: cfg.barColor,
          hoverBackgroundColor: cfg.hoverColor,
          borderWidth: 0,
          borderRadius: 2,
          maxBarThickness: 28,
          order: 2,
        },
        {
          type: 'line',
          label: i18n.avgLabel,
          _isAvg: true,
          data: avgLine,
          borderColor: cfg.avgColor,
          backgroundColor: cfg.avgColor,
          borderWidth: 2,
          pointRadius: 0,
          pointHoverRadius: 0,
          tension: 0,
          order: 1,
        },
      ];
    }

    const chart = new Chart(el, {
      data: { labels, datasets },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: isStacked ? {
            display: true,
            position: 'top',
            labels: {
              color: theme.ink,
              boxWidth: 10,
              padding: 10,
              font: { size: 11 },
            },
          } : { display: false },
          tooltip: {
            enabled: true,
            callbacks: {
              title(items) {
                if (!items.length) return '';
                const idx = items[0].dataIndex;
                const lbl = labels[idx] || '';
                if (isStacked && cfg.monthAvg && cfg.monthAvg[idx] != null) {
                  return lbl + ' — ' + fmt(cfg.monthAvg[idx], cfg.decimals) + ' ' + cfg.unit;
                }
                return lbl;
              },
              label(ctx) {
                if (ctx.dataset._isAvg) {
                  if (ctx.parsed.y == null) return null;
                  if (cfg.durationScale) {
                    return i18n.avgLabel + ': ' + fmtDuration(ctx.parsed.y * cfg.durationScale);
                  }
                  return i18n.avgLabel + ': ' + fmt(ctx.parsed.y, cfg.avgDecimals) + ' ' + cfg.unit;
                }
                if (isStacked) {
                  if (ctx.parsed.y == null) return null;
                  const idx = ctx.dataIndex;
                  const kwh = ctx.dataset._kwh ? ctx.dataset._kwh[idx] : null;
                  const pct = ctx.dataset._pct ? ctx.dataset._pct[idx] : null;
                  if (kwh != null && pct != null) {
                    return ctx.dataset.label + ': ' + fmt(kwh, 1) + ' kWh (' + fmt(pct, 1) + ' %)';
                  }
                  return ctx.dataset.label;
                }
                if (ctx.parsed.y == null) return cfg.emptyLabel;
                if (cfg.durationScale) {
                  return fmtDuration(ctx.parsed.y * cfg.durationScale);
                }
                return fmt(ctx.parsed.y, cfg.decimals) + ' ' + cfg.unit;
              },
            },
          },
        },
        scales: {
          x: {
            stacked: isStacked,
            grid: { display: false },
            ticks: { color: theme.muted, maxRotation: 0, autoSkip: true, maxTicksLimit: 16 },
            border: { color: theme.line },
          },
          y: {
            stacked: isStacked,
            beginAtZero: true,
            grace: '8%',
            grid: { color: theme.grid, borderDash: [4, 4] },
            ticks: {
              color: theme.muted,
              callback(v) { return fmt(v, cfg.decimals > 0 ? 1 : 0); },
            },
            border: { display: false },
            title: { display: true, text: cfg.unit, color: theme.muted, font: { size: 12 } },
          },
        },
        onClick(_evt, elements) {
          if (!cfg.links || !elements.length) return;
          const href = cfg.links[elements[0].index];
          if (href) window.location.href = href;
        },
      },
    });
    chartEntries.push({ chart, kind: 'bar', isStacked });
  });

  if (consTemp) {
    const ctEl = document.getElementById('consTempChart');
    if (ctEl) {
      const chart = new Chart(ctEl, {
        data: {
          labels: consTemp.labels,
          datasets: [
            {
              type: 'bar',
              label: i18n.consLegend,
              data: consTemp.consumption.map((v) => (v === null ? null : Number(v))),
              backgroundColor: '#3d8c7a',
              hoverBackgroundColor: '#0f4c3a',
              borderWidth: 0,
              borderRadius: 2,
              maxBarThickness: 28,
              yAxisID: 'y',
              order: 2,
            },
            {
              type: 'line',
              label: i18n.tempLegend,
              data: consTemp.temp.map((v) => (v === null ? null : Number(v))),
              borderColor: '#d95f36',
              backgroundColor: '#d95f36',
              borderWidth: 2.5,
              pointRadius: 3.5,
              pointHoverRadius: 5,
              tension: 0.25,
              spanGaps: true,
              yAxisID: 'y1',
              order: 1,
            },
          ],
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          interaction: { mode: 'index', intersect: false },
          plugins: {
            legend: {
              display: true,
              position: 'top',
              labels: { color: theme.ink, boxWidth: 12, padding: 10, font: { size: 11 } },
            },
            tooltip: {
              callbacks: {
                label(ctx) {
                  if (ctx.parsed.y == null) return null;
                  if (ctx.dataset.yAxisID === 'y1') {
                    return i18n.tempPrefix + ': ' + fmt(ctx.parsed.y, 1) + ' °C';
                  }
                  return i18n.consPrefix + ': ' + fmt(ctx.parsed.y, 1) + ' kWh/100 km';
                },
              },
            },
          },
          scales: {
            x: {
              grid: { display: false },
              ticks: { color: theme.muted, maxRotation: 0, autoSkip: true, maxTicksLimit: 16 },
              border: { color: theme.line },
            },
            y: {
              type: 'linear',
              position: 'left',
              beginAtZero: true,
              grace: '10%',
              grid: { color: theme.grid, borderDash: [4, 4] },
              ticks: { color: theme.muted, callback(v) { return fmt(v, 0); } },
              border: { display: false },
              title: { display: true, text: 'kWh/100 km', color: theme.consAxis, font: { size: 12 } },
            },
            y1: {
              type: 'linear',
              position: 'right',
              grace: '12%',
              grid: { drawOnChartArea: false },
              ticks: { color: theme.tempAxis, callback(v) { return fmt(v, 0) + ' °C'; } },
              border: { display: false },
              title: { display: true, text: '°C', color: theme.tempTitle, font: { size: 12 } },
            },
          },
          onClick(_evt, elements) {
            if (!consTemp.links || !elements.length) return;
            const href = consTemp.links[elements[0].index];
            if (href) window.location.href = href;
          },
        },
      });
      chartEntries.push({ chart, kind: 'consTemp' });
    }
  }

  if (distTemp) {
    const dtEl = document.getElementById('distTempChart');
    if (dtEl) {
      const chart = new Chart(dtEl, {
        type: 'bar',
        data: {
          labels: distTemp.labels,
          datasets: [
            {
              label: i18n.distShort,
              data: distTemp.short.values.map((v) => (v === null ? null : Number(v))),
              backgroundColor: '#c27d38',
              hoverBackgroundColor: '#8f561d',
              borderWidth: 0,
              borderRadius: 2,
              maxBarThickness: 22,
              _trips: distTemp.short.trips,
              _km: distTemp.short.km,
            },
            {
              label: i18n.distMedium,
              data: distTemp.medium.values.map((v) => (v === null ? null : Number(v))),
              backgroundColor: '#4a7c9b',
              hoverBackgroundColor: '#28526e',
              borderWidth: 0,
              borderRadius: 2,
              maxBarThickness: 22,
              _trips: distTemp.medium.trips,
              _km: distTemp.medium.km,
            },
          ],
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          interaction: { mode: 'index', intersect: false },
          plugins: {
            legend: {
              display: true,
              position: 'top',
              labels: { color: theme.ink, boxWidth: 12, padding: 12, font: { size: 11 } },
            },
            tooltip: {
              callbacks: {
                title(items) {
                  if (!items.length) return '';
                  const idx = items[0].dataIndex;
                  return (distTemp.fullLabels && distTemp.fullLabels[idx]) || distTemp.labels[idx] || '';
                },
                label(ctx) {
                  const idx = ctx.dataIndex;
                  const n = ctx.dataset._trips ? ctx.dataset._trips[idx] : 0;
                  const km = ctx.dataset._km ? ctx.dataset._km[idx] : 0;
                  if (ctx.parsed.y == null) {
                    if (n > 0) {
                      return ctx.dataset.label + ': ' + i18n.lowData + ' (' + fmtTrips(n) + ' · ' + fmt(km, 0) + ' km)';
                    }
                    return ctx.dataset.label + ': ' + i18n.noData;
                  }
                  return ctx.dataset.label + ': ' + fmt(ctx.parsed.y, 1) + ' kWh/100 km (' + fmtTrips(n) + ' · ' + fmt(km, 0) + ' km)';
                },
                footer(items) {
                  if (!items.length) return '';
                  const idx = items[0].dataIndex;
                  const sv = distTemp.short.values[idx];
                  const mv = distTemp.medium.values[idx];
                  if (sv == null || mv == null) return '';
                  const diff = Number(sv) - Number(mv);
                  const sign = diff > 0 ? '+' : '';
                  return i18n.diffPrefix + ': ' + sign + fmt(diff, 1) + ' kWh/100 km';
                },
              },
            },
          },
          scales: {
            x: {
              grid: { display: false },
              ticks: { color: theme.muted, maxRotation: 0, autoSkip: false },
              border: { color: theme.line },
              title: { display: true, text: i18n.tempAxis, color: theme.muted, font: { size: 12 } },
            },
            y: {
              beginAtZero: true,
              grace: '10%',
              grid: { color: theme.grid, borderDash: [4, 4] },
              ticks: { color: theme.muted, callback(v) { return fmt(v, 0); } },
              border: { display: false },
              title: { display: true, text: 'kWh/100 km', color: theme.muted, font: { size: 12 } },
            },
          },
        },
      });
      chartEntries.push({ chart, kind: 'distTemp' });
    }
  }

  if (pie) {
    const pieEl = document.getElementById('pricePieChart');
    if (pieEl) {
      const colors = pie.values.map((_, i) => palette[i % palette.length]);
      const chart = new Chart(pieEl, {
        type: 'pie',
        data: {
          labels: pie.labels,
          datasets: [{
            data: pie.values.map(Number),
            backgroundColor: colors,
            borderColor: theme.card,
            borderWidth: 2,
          }],
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          plugins: {
            legend: {
              position: 'bottom',
              labels: { color: theme.ink, boxWidth: 12, padding: 12 },
            },
            tooltip: {
              callbacks: {
                label(ctx) {
                  const idx = ctx.dataIndex;
                  const lbl = pie.rawLabels[idx] || '';
                  const kwh = fmt(pie.values[idx], 1);
                  const pct = fmt(pie.pcts[idx], 1);
                  return lbl + ': ' + kwh + ' kWh (' + pct + ' %)';
                },
              },
            },
          },
        },
      });
      chartEntries.push({ chart, kind: 'pie' });
    }
  }

  window.addEventListener('meb:themechange', () => {
    theme = readTheme();
    chartEntries.forEach(({ chart, kind }) => {
      const opts = chart.options;
      if (opts.plugins && opts.plugins.legend && opts.plugins.legend.labels) {
        opts.plugins.legend.labels.color = theme.ink;
      }
      if (opts.scales) {
        if (opts.scales.x) {
          if (opts.scales.x.ticks) opts.scales.x.ticks.color = theme.muted;
          if (opts.scales.x.border) opts.scales.x.border.color = theme.line;
          if (opts.scales.x.title) opts.scales.x.title.color = theme.muted;
        }
        if (opts.scales.y) {
          if (opts.scales.y.ticks) opts.scales.y.ticks.color = theme.muted;
          if (opts.scales.y.grid) opts.scales.y.grid.color = theme.grid;
          if (opts.scales.y.title) opts.scales.y.title.color = kind === 'consTemp' ? theme.consAxis : theme.muted;
        }
        if (opts.scales.y1) {
          if (opts.scales.y1.ticks) opts.scales.y1.ticks.color = theme.tempAxis;
          if (opts.scales.y1.title) opts.scales.y1.title.color = theme.tempTitle;
        }
      }
      if (kind === 'pie' && chart.data.datasets[0]) {
        chart.data.datasets[0].borderColor = theme.card;
      }
      chart.update('none');
    });
  });
})();
</script>
<?php endif; ?>
</body>
</html>
