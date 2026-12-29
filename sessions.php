<?php
declare(strict_types=1);

/**
 * Full paginated list of charging sessions with inline manual kWh and price editing.
 */

require __DIR__ . '/meb_ui.php';

meb_ui_bootstrap();
$appName = meb_app_name();
$pageTitle = meb_t('title.sessions', ['app' => $appName]);
meb_ui_require_unlock($pageTitle);

$postResult = meb_ui_handle_session_post();
$flash = $postResult['flash'];
$flashErr = $postResult['err'];

$dbOk = false;
$dbError = '';
$sessionsList = [
    'rows' => [],
    'total' => 0,
    'page' => 1,
    'pages' => 1,
    'per_page' => MEB_SESSIONS_PER_PAGE,
];
$sessions = [];
$defaultPrice = 0.35;
$lossPct = 10;

try {
    meb_ensure_schema();
    $dbOk = true;
    $defaultPrice = meb_default_price_per_kwh();
    $lossPct = (int) round(meb_charging_loss_factor() * 100);
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $sessionsList = meb_list_sessions($page, MEB_SESSIONS_PER_PAGE);
    $sessions = $sessionsList['rows'];
} catch (Throwable $e) {
    meb_log('sessions DB: ' . $e->getMessage(), false);
    $dbError = meb_t('common.err_db_unavailable');
}

$csrf = meb_ui_csrf();
$currency = meb_currency();
$priceUnit = meb_price_per_kwh_unit();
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
  <?= meb_ui_nav('sessions.php') ?>
  <p class="lede"><?= meb_h(meb_t('sessions.lede', [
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
  <?php if (!$dbOk && $dbError !== ''): ?>
    <p class="msg err"><?= meb_h(meb_t('index.db_error') . ': ' . $dbError) ?></p>
  <?php endif; ?>

  <h2 id="sessions"><?= meb_h(meb_t('index.sessions_heading')) ?></h2>
  <?php if ($sessions === []): ?>
    <div class="empty"><?= meb_h(meb_t('index.no_sessions')) ?></div>
  <?php else: ?>
    <?php if ($sessionsList['pages'] > 1): ?>
      <p class="meta" style="margin-bottom:0.75rem">
        <?= meb_h(meb_t('common.total')) ?> <strong class="num"><?= (int) $sessionsList['total'] ?></strong>
        · <?= meb_h(meb_t('common.page')) ?> <strong class="num"><?= (int) $sessionsList['page'] ?></strong>
        / <?= (int) $sessionsList['pages'] ?>
      </p>
    <?php endif; ?>

    <?= meb_ui_render_sessions_table($sessions, $csrf, $defaultPrice, $lossPct, $currency, $priceUnit) ?>

    <?php if ($sessionsList['pages'] > 1): ?>
      <div class="actions" style="margin-top:1rem">
        <?php if ($sessionsList['page'] > 1): ?>
          <a class="btn secondary" href="sessions.php?page=<?= (int) ($sessionsList['page'] - 1) ?>#sessions"><?= meb_h(meb_t('common.newer')) ?></a>
        <?php endif; ?>
        <?php if ($sessionsList['page'] < $sessionsList['pages']): ?>
          <a class="btn secondary" href="sessions.php?page=<?= (int) ($sessionsList['page'] + 1) ?>#sessions"><?= meb_h(meb_t('common.older')) ?></a>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  <?php endif; ?>
</main>
</body>
</html>
