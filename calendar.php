<?php
declare(strict_types=1);

/**
 * Monthly calendar — driving days (green), charging days (blue), and monthly statistics.
 */

require __DIR__ . '/meb_ui.php';

meb_ui_bootstrap();
$appName = meb_app_name();
$pageTitle = meb_t('title.calendar', ['app' => $appName]);
meb_ui_require_unlock($pageTitle);

$error = '';
$cal = null;
$monthYm = trim((string) ($_GET['month'] ?? ''));
if ($monthYm !== '' && !preg_match('/^\d{4}-\d{2}$/', $monthYm)) {
    $monthYm = '';
}

$dayYmd = trim((string) ($_GET['day'] ?? ''));
$postResult = meb_ui_handle_trip_temp_post($monthYm, $dayYmd);
$flash = $postResult['flash'];
$flashErr = $postResult['err'];
$csrf = meb_ui_csrf();
$dayDetail = null;

try {
    meb_ensure_schema();
    if ($monthYm === '') {
        $monthYm = (new DateTimeImmutable('now', meb_tz()))->format('Y-m');
    }
    $cal = meb_calendar_month($monthYm);
    if (
        preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dayYmd, $dm)
        && checkdate((int) $dm[2], (int) $dm[3], (int) $dm[1])
        && str_starts_with($dayYmd, $monthYm)
        && (isset($cal['drive_days'][$dayYmd]) || isset($cal['charge_days'][$dayYmd]))
    ) {
        $dayDetail = meb_calendar_day_detail($dayYmd);
    }
} catch (Throwable $e) {
    meb_log('calendar DB: ' . $e->getMessage(), false);
    $error = meb_t('common.err_db_unavailable');
}

/**
 * @param array<string,mixed> $s
 * @return list<array{label:string,value:string}>
 */
function meb_calendar_metric_rows(array $s): array
{
    $currency = meb_currency();
    $rows = [];
    if ($s['energy_kwh'] !== null) {
        $rows[] = [
            'label' => meb_t('calendar.charged'),
            'value' => meb_fmt_num((float) $s['energy_kwh'], 1) . ' kWh',
        ];
    }
    if ($s['consumption_kwh_per_100km'] !== null) {
        $rows[] = [
            'label' => meb_t('stats.consumption'),
            'value' => meb_fmt_num((float) $s['consumption_kwh_per_100km'], 1)
                . ' kWh/100 km',
        ];
    }
    if (isset($s['avg_drive_temp_c']) && $s['avg_drive_temp_c'] !== null) {
        $rows[] = [
            'label' => meb_t('stats.drive_temp'),
            'value' => meb_fmt_num((float) $s['avg_drive_temp_c'], 1) . ' °C',
        ];
    }
    if ($s['cost'] !== null) {
        $rows[] = [
            'label' => meb_t('calendar.charging_cost'),
            'value' => meb_fmt_num((float) $s['cost'], 0) . ' ' . $currency,
        ];
    }
    if ($s['avg_price_per_kwh'] !== null) {
        $rows[] = [
            'label' => meb_price_per_kwh_unit_spaced(),
            'value' => meb_fmt_num((float) $s['avg_price_per_kwh'], 2) . ' ' . $currency,
        ];
    }
    $costPer100Km = null;
    if ($s['consumption_kwh_per_100km'] !== null && $s['avg_price_per_kwh'] !== null) {
        $costPer100Km = (float) $s['consumption_kwh_per_100km'] * (float) $s['avg_price_per_kwh'];
    } elseif ($s['cost'] !== null && $s['km'] !== null && (int) $s['km'] > 0) {
        $costPer100Km = (float) $s['cost'] / (int) $s['km'] * 100.0;
    }
    if ($costPer100Km !== null) {
        $rows[] = [
            'label' => meb_cost_per_100km_unit_spaced(),
            'value' => meb_fmt_num($costPer100Km, 0) . ' ' . $currency,
        ];
    }
    if (!empty($s['charge_duration_label'])) {
        $rows[] = [
            'label' => meb_t('calendar.charging_duration'),
            'value' => (string) $s['charge_duration_label'],
        ];
    }
    if ($s['km'] !== null && (int) $s['km'] > 0) {
        $rows[] = [
            'label' => meb_t('calendar.distance'),
            'value' => meb_fmt_num((int) $s['km'], 0) . ' km',
        ];
    }
    if ((int) ($s['sessions'] ?? 0) > 0) {
        $rows[] = [
            'label' => meb_t('stats.charges'),
            'value' => (string) (int) $s['sessions'],
        ];
    }
    if ((int) ($s['drive_days'] ?? 0) > 0) {
        $rows[] = [
            'label' => meb_t('calendar.drive_days'),
            'value' => (string) (int) $s['drive_days'],
        ];
    }
    if ((int) ($s['charge_days'] ?? 0) > 0) {
        $rows[] = [
            'label' => meb_t('calendar.charge_days'),
            'value' => (string) (int) $s['charge_days'],
        ];
    }
    return $rows;
}

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');

$weekdays = meb_lang_list('weekdays_short');
$currency = meb_currency();
$priceColLabel = meb_t('table.price_per_kwh', ['currency' => $currency]);
$batteryCap = (float) (meb_config()['weconnect']['battery_capacity_kwh'] ?? 77.0);
$batteryCapLabel = rtrim(rtrim(number_format($batteryCap, 1, '.', ''), '0'), '.');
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
    main { width: min(640px, calc(100% - 2rem)); }
    .cal-nav {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 0.75rem;
      margin: 0 0 1rem;
      flex-wrap: wrap;
    }
    .cal-nav .title {
      font-size: clamp(1.35rem, 4vw, 1.75rem);
      color: var(--accent);
      letter-spacing: -0.03em;
      margin: 0;
      text-transform: capitalize;
    }
    .cal-nav a {
      color: var(--accent);
      text-decoration: none;
      border: 1px solid var(--line);
      padding: 0.35rem 0.7rem;
      background: var(--card);
    }
    .cal-nav a:hover { border-color: var(--accent); }
    .calendar {
      width: 100%;
      border-collapse: collapse;
      background: var(--card);
      border: 1px solid var(--line);
      margin: 0 0 1.25rem;
      table-layout: fixed;
    }
    .calendar th {
      font-size: 0.72rem;
      text-transform: uppercase;
      letter-spacing: 0.04em;
      color: var(--muted);
      font-weight: 600;
      padding: 0.55rem 0.2rem;
      border-bottom: 1px solid var(--line);
      text-align: center;
    }
    .calendar th.cw, .calendar td.cw {
      width: 2.1rem;
      color: var(--muted);
      font-size: 0.7rem;
      text-align: center;
    }
    .calendar td.day {
      height: 3.1rem;
      vertical-align: top;
      padding: 0.35rem 0.3rem 0.45rem;
      border-top: 1px solid var(--line);
      position: relative;
    }
    .calendar td.day.empty { background: var(--empty-day); }
    .day-num {
      display: block;
      font-variant-numeric: tabular-nums;
      font-size: 0.95rem;
      line-height: 1.2;
    }
    .day-marks {
      display: flex;
      gap: 0.25rem;
      margin-top: 0.35rem;
      min-height: 0.55rem;
    }
    .calendar td.day.has-data { padding: 0; }
    .day-link {
      display: block;
      height: 100%;
      padding: 0.35rem 0.3rem 0.45rem;
      color: inherit;
      text-decoration: none;
    }
    .day-link:hover { background: var(--accent-tint); }
    .calendar td.day.selected { background: var(--accent-tint-strong); outline: 2px solid var(--accent); outline-offset: -2px; }
    .mark {
      width: 0;
      height: 0;
      border-style: solid;
    }
    .mark.drive {
      border-width: 0 0 0.55rem 0.55rem;
      border-color: transparent transparent var(--mark-drive) transparent;
    }
    .mark.charge {
      width: 0.5rem;
      height: 0.5rem;
      border-radius: 0.08rem;
      background: var(--mark-charge);
      border: 0;
    }
    .legend {
      display: flex;
      gap: 1rem;
      flex-wrap: wrap;
      color: var(--muted);
      font-size: 0.88rem;
      margin: -0.5rem 0 1.25rem;
    }
    .legend span { display: inline-flex; align-items: center; gap: 0.4rem; }
    .month-card {
      background: var(--card);
      border: 1px solid var(--line);
      padding: 1.1rem 1.2rem 1.15rem;
    }
    .month-card h2 {
      margin: 0 0 0.85rem;
      font-size: clamp(1.4rem, 4vw, 1.85rem);
      color: var(--accent);
      letter-spacing: -0.03em;
      text-transform: capitalize;
    }
    .metrics {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 0.65rem 1rem;
    }
    .metric-label {
      display: block;
      color: var(--muted);
      font-size: 0.75rem;
      text-transform: uppercase;
      letter-spacing: 0.04em;
      margin-bottom: 0.1rem;
    }
    .metric-value {
      font-size: 1.05rem;
      font-variant-numeric: tabular-nums;
    }
    @media (max-width: 520px) {
      .metrics { grid-template-columns: 1fr; }
      .calendar td.day { height: 2.7rem; padding: 0.25rem 0.15rem 0.35rem; }
      .calendar td.day.has-data { padding: 0; }
      .day-link { padding: 0.25rem 0.15rem 0.35rem; }
      .day-num { font-size: 0.85rem; }
    }
  </style>
</head>
<body>
<main>
  <?= meb_ui_brand_bar($appName) ?>
  <?= meb_ui_nav('calendar.php') ?>

  <?php if ($error !== ''): ?>
    <p class="msg err"><?= meb_h($error) ?></p>
  <?php elseif ($cal !== null): ?>
    <?php
      $s = $cal['stats'];
      $metrics = meb_calendar_metric_rows($s);
      $cells = [];
      // Leading empty cells before the 1st of the month (Monday = 1).
      for ($i = 1; $i < (int) $cal['first_weekday']; $i++) {
          $cells[] = null;
      }
      for ($d = 1; $d <= (int) $cal['days_in_month']; $d++) {
          $key = sprintf('%04d-%02d-%02d', $cal['year'], $cal['month'], $d);
          $cells[] = [
              'day' => $d,
              'key' => $key,
              'drive' => isset($cal['drive_days'][$key]),
              'charge' => isset($cal['charge_days'][$key]),
              'km' => (int) ($cal['drive_days'][$key] ?? 0),
          ];
      }
      while (count($cells) % 7 !== 0) {
          $cells[] = null;
      }
      $weeks = array_chunk($cells, 7);
    ?>

    <div class="cal-nav">
      <a href="calendar.php?month=<?= meb_h(rawurlencode($cal['prev_ym'])) ?>" aria-label="<?= meb_h(meb_t('calendar.prev_month')) ?>">←</a>
      <h2 class="title"><?= meb_h($cal['label_long']) ?></h2>
      <a href="calendar.php?month=<?= meb_h(rawurlencode($cal['next_ym'])) ?>" aria-label="<?= meb_h(meb_t('calendar.next_month')) ?>">→</a>
    </div>

    <p class="legend">
      <span><i class="mark drive" aria-hidden="true"></i> <?= meb_h(meb_t('calendar.legend_drive')) ?></span>
      <span><i class="mark charge" aria-hidden="true"></i> <?= meb_h(meb_t('calendar.legend_charge')) ?></span>
    </p>

    <table class="calendar" role="grid" aria-label="<?= meb_h(meb_t('calendar.table_aria', ['month' => $cal['label_long']])) ?>">
      <thead>
        <tr>
          <th class="cw" scope="col"><?= meb_h(meb_t('calendar.week_col')) ?></th>
          <?php foreach ($weekdays as $wd): ?>
            <th scope="col"><?= meb_h($wd) ?></th>
          <?php endforeach; ?>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($weeks as $week): ?>
          <?php
            $weekNum = '';
            foreach ($week as $cell) {
                if ($cell !== null) {
                    $dt = DateTimeImmutable::createFromFormat(
                        'Y-m-d',
                        $cell['key'],
                        meb_tz()
                    );
                    if ($dt !== false) {
                        $weekNum = $dt->format('W');
                    }
                    break;
                }
            }
          ?>
          <tr>
            <td class="cw"><?= meb_h($weekNum) ?></td>
            <?php foreach ($week as $cell): ?>
              <?php if ($cell === null): ?>
                <td class="day empty"></td>
              <?php else: ?>
                <?php
                  $hasData = $cell['drive'] || $cell['charge'];
                  $selected = $dayDetail !== null && $dayDetail['ymd'] === $cell['key'];
                  $cellTitle = $cell['key']
                      . ($cell['drive'] ? ' · ' . meb_t('calendar.cell_drive', ['km' => $cell['km']]) : '')
                      . ($cell['charge'] ? ' · ' . meb_t('calendar.cell_charge') : '');
                ?>
                <td class="day<?= $hasData ? ' has-data' : '' ?><?= $selected ? ' selected' : '' ?>"
                    title="<?= meb_h($cellTitle) ?>">
                  <?php if ($hasData): ?>
                  <a class="day-link"
                     href="calendar.php?month=<?= meb_h(rawurlencode($cal['ym'])) ?>&amp;day=<?= meb_h(rawurlencode($cell['key'])) ?>#day">
                  <?php endif; ?>
                  <span class="day-num"><?= (int) $cell['day'] ?></span>
                  <div class="day-marks">
                    <?php if ($cell['drive']): ?><i class="mark drive" title="<?= meb_h(meb_t('calendar.mark_drive')) ?>"></i><?php endif; ?>
                    <?php if ($cell['charge']): ?><i class="mark charge" title="<?= meb_h(meb_t('calendar.mark_charge')) ?>"></i><?php endif; ?>
                  </div>
                  <?php if ($hasData): ?></a><?php endif; ?>
                </td>
              <?php endif; ?>
            <?php endforeach; ?>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>

    <?php if ($dayDetail !== null): ?>
      <?php
        $dayLabel = meb_format_day_label($dayDetail['ymd']);
        $hm = static fn (?string $dt): string => ($dt !== null && $dt !== '' && strlen($dt) >= 16) ? substr($dt, 11, 5) : '—';
        $tripCount = count($dayDetail['trips']);
      ?>
      <section class="day-detail" id="day">
        <h2><?= meb_h($dayLabel) ?></h2>
        <p class="sum">
          <?php if ($dayDetail['km'] > 0): ?>
            <?php
              $kmHtml = '<strong class="num">' . meb_h(meb_fmt_num($dayDetail['km'], 0)) . ' km</strong>';
              echo strtr(meb_h(meb_tp('calendar.day_driven', $tripCount)), ['{km}' => $kmHtml]);
            ?>
          <?php else: ?>
            <?= meb_h(meb_t('calendar.no_drive')) ?>
          <?php endif; ?>
          · <?= meb_h(meb_t('calendar.day_charges', ['count' => count($dayDetail['sessions'])])) ?>
        </p>

        <?php if ($flash !== ''): ?>
          <p class="msg ok"><?= meb_h($flash) ?></p>
        <?php endif; ?>
        <?php if ($flashErr !== ''): ?>
          <p class="msg err"><?= meb_h($flashErr) ?></p>
        <?php endif; ?>

        <?php if ($dayDetail['trips'] !== []): ?>
          <h3><?= meb_h(meb_t('calendar.trips_heading')) ?></h3>
          <?= meb_ui_render_trips_table($dayDetail['trips'], $batteryCapLabel, $csrf) ?>
        <?php endif; ?>

        <?php if ($dayDetail['sessions'] !== []): ?>
          <h3><?= meb_h(meb_t('calendar.charges_heading')) ?></h3>
          <table class="responsive">
            <thead>
              <tr>
                <th><?= meb_h(meb_t('table.time')) ?></th>
                <th><?= meb_h($priceColLabel) ?></th>
                <th><?= meb_h(meb_t('table.soc')) ?></th>
                <th><?= meb_h(meb_t('table.kwh')) ?></th>
                <th><?= meb_h(meb_t('table.cost')) ?></th>
                <th><?= meb_h(meb_t('table.max_kw')) ?></th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($dayDetail['sessions'] as $s): ?>
                <?php
                  $sStart = (string) ($s['started_at'] ?? '');
                  $sEnd = (string) ($s['ended_at'] ?? '');
                  $sPrice = isset($s['price_per_kwh'])
                      ? (float) $s['price_per_kwh']
                      : meb_default_price_per_kwh();
                  $sKwh = meb_session_billed_energy_kwh($s);
                  $sCost = meb_session_recalc_cost($s);
                  $startDay = substr($sStart, 0, 10);
                  $endDay = substr($sEnd, 0, 10);
                ?>
                <tr>
                  <td class="num" data-label="<?= meb_h(meb_t('table.time')) ?>">
                    <?= $startDay !== $dayDetail['ymd'] ? meb_h(substr($sStart, 5, 5)) . ' ' : '' ?><?= meb_h($hm($sStart)) ?>–<?= $sEnd === '' ? meb_h(meb_t('common.in_progress')) : (
                        ($endDay !== $dayDetail['ymd'] ? meb_h(substr($sEnd, 5, 5)) . ' ' : '') . meb_h($hm($sEnd))
                    ) ?>
                  </td>
                  <td class="num" data-label="<?= meb_h($priceColLabel) ?>"><?= meb_h(meb_fmt_num($sPrice, 2) . ' ' . $currency) ?></td>
                  <td class="num" data-label="<?= meb_h(meb_t('table.soc')) ?>">
                    <?= meb_h((string) ($s['start_soc_pct'] ?? '—')) ?>% → <?= meb_h((string) ($s['end_soc_pct'] ?? '—')) ?>%
                  </td>
                  <td class="num" data-label="<?= meb_h(meb_t('table.kwh')) ?>"><?= $sKwh !== null ? meb_h((string) $sKwh) : '—' ?></td>
                  <td class="num" data-label="<?= meb_h(meb_t('table.cost')) ?>">
                    <?= $sCost !== null ? meb_h(meb_fmt_num($sCost, 0) . ' ' . $currency) : '—' ?>
                  </td>
                  <td class="num" data-label="<?= meb_h(meb_t('table.max_kw')) ?>"><?= meb_h((string) ($s['max_power_kw'] ?? '—')) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </section>
    <?php endif; ?>

    <div class="month-card">
      <h2><?= meb_h($cal['label_long']) ?></h2>
      <?php if ($metrics === []): ?>
        <p class="hint" style="margin:0"><?= meb_h(meb_t('calendar.month_empty')) ?></p>
      <?php else: ?>
        <div class="metrics">
          <?php foreach ($metrics as $row): ?>
            <div>
              <span class="metric-label"><?= meb_h($row['label']) ?></span>
              <span class="metric-value"><?= meb_h($row['value']) ?></span>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</main>
</body>
</html>
