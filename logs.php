<?php
declare(strict_types=1);

/**
 * Cron logs — password-protected, keeps up to 100 entries, paginated by 10.
 */

require __DIR__ . '/meb_ui.php';

meb_ui_bootstrap();
$appName = meb_app_name();
$pageTitle = meb_t('title.logs', ['app' => $appName]);
meb_ui_require_unlock($pageTitle);

$error = '';
$list = [
    'rows' => [],
    'total' => 0,
    'page' => 1,
    'pages' => 1,
    'per_page' => MEB_LOGS_PER_PAGE,
];
$pruned = 0;

try {
    meb_ensure_schema();
    // Prune entries older than the retention limit on load (keeps latest by created_at DESC, id DESC).
    $pruned = meb_prune_logs(MEB_LOGS_KEEP);
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $list = meb_list_logs($page, MEB_LOGS_PER_PAGE);
} catch (Throwable $e) {
    meb_log('logs DB: ' . $e->getMessage(), false);
    $error = meb_t('common.err_db_unavailable');
}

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
  <style><?= meb_ui_shared_css() ?></style>
</head>
<body>
<main>
  <?= meb_ui_brand_bar($appName) ?>
  <?= meb_ui_nav('logs.php') ?>
  <p class="lede"><?= meb_h(meb_t('logs.lede', ['keep' => MEB_LOGS_KEEP, 'per_page' => MEB_LOGS_PER_PAGE])) ?></p>

  <?php if ($error !== ''): ?>
    <p class="msg err"><?= meb_h($error) ?></p>
  <?php elseif ($list['total'] === 0): ?>
    <div class="empty"><?= meb_h(meb_t('logs.empty')) ?></div>
  <?php else: ?>
    <p class="meta" style="margin-bottom:0.75rem">
      <?= meb_h(meb_t('common.total')) ?> <strong class="num"><?= (int) $list['total'] ?></strong>
      · <?= meb_h(meb_t('common.page')) ?> <strong class="num"><?= (int) $list['page'] ?></strong>
      / <?= (int) $list['pages'] ?>
      <?php if ($pruned > 0): ?>
        · <?= meb_h(meb_t('logs.pruned')) ?> <strong class="num"><?= (int) $pruned ?></strong>
      <?php endif; ?>
    </p>

    <table class="responsive">
      <thead>
        <tr>
          <th><?= meb_h(meb_t('table.time')) ?></th>
          <th><?= meb_h(meb_t('table.status')) ?></th>
          <th><?= meb_h(meb_t('table.output')) ?></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($list['rows'] as $row): ?>
        <tr>
          <td class="num" data-label="<?= meb_h(meb_t('table.time')) ?>"><?= meb_h((string) $row['created_at']) ?></td>
          <td data-label="<?= meb_h(meb_t('table.status')) ?>">
            <span class="pill <?= ((int) $row['ok'] === 1) ? 'ok' : 'err' ?>">
              <?= meb_h(((int) $row['ok'] === 1) ? meb_t('common.ok') : meb_t('common.error')) ?>
            </span>
          </td>
          <td data-label="<?= meb_h(meb_t('table.output')) ?>"><?= meb_h((string) $row['message']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>

    <?php if ($list['pages'] > 1): ?>
      <div class="actions" style="margin-top:1rem">
        <?php if ($list['page'] > 1): ?>
          <a class="btn secondary" href="logs.php?page=<?= (int) ($list['page'] - 1) ?>"><?= meb_h(meb_t('common.newer')) ?></a>
        <?php endif; ?>
        <?php if ($list['page'] < $list['pages']): ?>
          <a class="btn secondary" href="logs.php?page=<?= (int) ($list['page'] + 1) ?>"><?= meb_h(meb_t('common.older')) ?></a>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  <?php endif; ?>
</main>
</body>
</html>
