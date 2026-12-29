<?php
declare(strict_types=1);

/**
 * Monthly charging and consumption statistics — overview + month detail view.
 */

require __DIR__ . '/meb_ui.php';

meb_ui_bootstrap();
$appName = meb_app_name();
$pageTitle = meb_t('title.stats', ['app' => $appName]);
meb_ui_require_unlock($pageTitle);

$error = '';
$months = [];
$monthYm = trim((string) ($_GET['month'] ?? ''));
if ($monthYm !== '' && !preg_match('/^\d{4}-\d{2}$/', $monthYm)) {
    $monthYm = '';
}
$monthDetail = null;
$monthSessions = [];

try {
    meb_ensure_schema();
    $months = meb_monthly_stats();
    if ($monthYm !== '') {
        foreach ($months as $m) {
            if ($m['ym'] === $monthYm) {
                $monthDetail = $m;
                break;
            }
        }
        if ($monthDetail !== null) {
            $monthSessions = meb_sessions_for_month($monthYm);
        } else {
            $monthYm = '';
        }
    }
} catch (Throwable $e) {
    meb_log('stats DB: ' . $e->getMessage(), false);
    $error = meb_t('common.err_db_unavailable');
}

/**
 * @param array<string,mixed> $m
 * @return list<array{label:string,value:string}>
 */
function meb_stats_metric_rows(array $m): array
{
    $currency = meb_currency();
    $priceUnit = meb_price_per_kwh_unit();
    $rows = [];
    if ((int) ($m['sessions'] ?? 0) > 0) {
        $rows[] = ['label' => meb_t('stats.charges'), 'value' => (string) (int) $m['sessions']];
    }
    if ((int) ($m['snapshots'] ?? 0) > 0) {
        $rows[] = ['label' => meb_t('stats.snapshots'), 'value' => (string) (int) $m['snapshots']];
    }
    if ($m['energy_kwh'] !== null) {
        $rows[] = [
            'label' => meb_t('stats.total_kwh'),
            'value' => meb_fmt_num((float) $m['energy_kwh'], 1) . ' kWh',
        ];
    }
    if ($m['cost'] !== null) {
        $rows[] = [
            'label' => meb_t('stats.total_cost'),
            'value' => meb_fmt_num((float) $m['cost'], 0) . ' ' . $currency,
        ];
    }
    if ($m['avg_price_per_kwh'] !== null) {
        $rows[] = [
            'label' => meb_t('stats.avg_price_kwh', ['unit' => $priceUnit]),
            'value' => meb_fmt_num((float) $m['avg_price_per_kwh'], 2) . ' ' . $currency,
        ];
    }
    if ($m['km'] !== null && (int) $m['km'] > 0) {
        $rows[] = [
            'label' => meb_t('stats.distance'),
            'value' => meb_fmt_num((int) $m['km'], 0) . ' km',
        ];
    }
    if ($m['odo_end'] !== null) {
        $rows[] = [
            'label' => meb_t('stats.odometer'),
            'value' => meb_fmt_num((int) $m['odo_end'], 0) . ' km',
        ];
    }
    if ($m['consumption_kwh_per_100km'] !== null) {
        $rows[] = [
            'label' => meb_t('stats.consumption'),
            'value' => meb_fmt_num((float) $m['consumption_kwh_per_100km'], 1) . ' kWh/100 km',
        ];
    }
    if (isset($m['avg_drive_temp_c']) && $m['avg_drive_temp_c'] !== null) {
        $rows[] = [
            'label' => meb_t('stats.drive_temp'),
            'value' => meb_fmt_num((float) $m['avg_drive_temp_c'], 1) . ' °C',
        ];
    }
    if ($m['avg_energy_per_session'] !== null) {
        $rows[] = [
            'label' => meb_t('stats.avg_kwh_session'),
            'value' => meb_fmt_num((float) $m['avg_energy_per_session'], 1) . ' kWh',
        ];
    }
    if ($m['avg_cost_per_session'] !== null) {
        $rows[] = [
            'label' => meb_t('stats.avg_cost_session', ['currency' => $currency]),
            'value' => meb_fmt_num((float) $m['avg_cost_per_session'], 0) . ' ' . $currency,
        ];
    }
    return $rows;
}

$currency = meb_currency();
$priceColLabel = meb_t('table.price_per_kwh', ['currency' => $currency]);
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
    main { width: min(640px, calc(100% - 2rem)); }
    .month-list { display: grid; gap: 1rem; }
    .month-card {
      display: block;
      background: var(--card);
      border: 1px solid var(--line);
      padding: 1.1rem 1.2rem 1.15rem;
      color: inherit;
      text-decoration: none;
    }
    .month-card:hover { border-color: var(--accent); }
    .month-card h2 {
      margin: 0 0 0.85rem;
      font-size: clamp(1.6rem, 4vw, 2rem);
      color: var(--accent);
      letter-spacing: -0.03em;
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
    .back { margin: 0 0 1rem; }
    .back a { color: var(--accent); }
    @media (max-width: 520px) {
      .metrics { grid-template-columns: 1fr; }
    }
  </style>
</head>
<body>
<main>
  <?= meb_ui_brand_bar($appName) ?>
  <?= meb_ui_nav('stats.php') ?>

  <?php if ($error !== ''): ?>
    <p class="msg err"><?= meb_h($error) ?></p>

  <?php elseif ($monthDetail !== null): ?>
    <p class="back"><a href="stats.php"><?= meb_h(meb_t('stats.all_months')) ?></a></p>
    <p class="lede"><?= meb_h(meb_t('stats.month_lede', ['month' => $monthDetail['label']])) ?></p>

    <div class="month-card" style="margin-bottom:1.5rem">
      <h2><?= meb_h($monthDetail['label']) ?></h2>
      <div class="metrics">
        <?php foreach (meb_stats_metric_rows($monthDetail) as $row): ?>
          <div>
            <span class="metric-label"><?= meb_h($row['label']) ?></span>
            <span class="metric-value"><?= meb_h($row['value']) ?></span>
          </div>
        <?php endforeach; ?>
      </div>
    </div>

    <h2><?= meb_h(meb_t('stats.month_charges_heading')) ?></h2>
    <?php if ($monthSessions === []): ?>
      <div class="empty"><?= meb_h(meb_t('stats.month_empty')) ?></div>
    <?php else: ?>
      <table class="responsive">
        <thead>
          <tr>
            <th><?= meb_h(meb_t('table.start')) ?></th>
            <th><?= meb_h(meb_t('table.km_diff')) ?></th>
            <th><?= meb_h(meb_t('table.soc')) ?></th>
            <th><?= meb_h(meb_t('table.kwh')) ?></th>
            <th><?= meb_h(meb_t('table.cost')) ?></th>
            <th><?= meb_h($priceColLabel) ?></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($monthSessions as $s): ?>
          <?php
            $kmDelta = isset($s['km_since_prev']) && $s['km_since_prev'] !== null ? (int) $s['km_since_prev'] : null;
            $sPrice = isset($s['price_per_kwh']) ? (float) $s['price_per_kwh'] : meb_default_price_per_kwh();
          ?>
          <tr>
            <td class="num" data-label="<?= meb_h(meb_t('table.start')) ?>"><?= meb_h((string) $s['started_at']) ?></td>
            <td class="num" data-label="<?= meb_h(meb_t('table.km_diff')) ?>">
              <?= $kmDelta !== null ? meb_h(meb_fmt_num($kmDelta, 0)) . ' km' : '—' ?>
            </td>
            <td class="num" data-label="<?= meb_h(meb_t('table.soc')) ?>">
              <?= meb_h((string) ($s['start_soc_pct'] ?? '—')) ?>%
              →
              <?= meb_h((string) ($s['end_soc_pct'] ?? '—')) ?>%
            </td>
            <?php $billedKwh = meb_session_billed_energy_kwh($s); ?>
            <td class="num" data-label="<?= meb_h(meb_t('table.kwh')) ?>">
              <?= $billedKwh !== null ? meb_h((string) $billedKwh) : '—' ?>
              <?php if (meb_nullable_float($s['energy_kwh_manual'] ?? null) !== null): ?>
                <span style="color:var(--muted);font-size:0.75rem"> <?= meb_h(meb_t('stats.manual_tag')) ?></span>
              <?php endif; ?>
            </td>
            <td class="num" data-label="<?= meb_h(meb_t('table.cost')) ?>">
              <?= isset($s['cost']) && $s['cost'] !== null
                ? meb_h(meb_fmt_num((float) $s['cost'], 0) . ' ' . $currency)
                : '—' ?>
            </td>
            <td class="num" data-label="<?= meb_h($priceColLabel) ?>"><?= meb_h(meb_fmt_num($sPrice, 2) . ' ' . $currency) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>

  <?php else: ?>
    <p class="lede"><?= meb_h(meb_t('stats.list_lede')) ?></p>

    <?php if ($months === []): ?>
      <div class="empty"><?= meb_h(meb_t('stats.list_empty')) ?></div>
    <?php else: ?>
      <div class="month-list">
        <?php foreach ($months as $m): ?>
          <?php $metrics = meb_stats_metric_rows($m); ?>
          <?php if ($metrics === []) {
              continue;
          } ?>
          <a class="month-card" href="stats.php?month=<?= meb_h(rawurlencode($m['ym'])) ?>">
            <h2><?= meb_h($m['label']) ?></h2>
            <div class="metrics">
              <?php foreach ($metrics as $row): ?>
                <div>
                  <span class="metric-label"><?= meb_h($row['label']) ?></span>
                  <span class="metric-value"><?= meb_h($row['value']) ?></span>
                </div>
              <?php endforeach; ?>
            </div>
          </a>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  <?php endif; ?>
</main>
</body>
</html>
