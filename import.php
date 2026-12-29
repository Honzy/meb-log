<?php
declare(strict_types=1);

/**
 * Web UI for importing historical charging sessions and trips from Tronity (.xlsx).
 */

require __DIR__ . '/meb_ui.php';
require_once __DIR__ . '/meb_tronity.php';

meb_ui_bootstrap();
$appName = meb_app_name();
$pageTitle = meb_t('title.import', ['app' => $appName]);
meb_ui_require_unlock($pageTitle);

/**
 * @param array<string,mixed>|null $file
 */
function meb_import_extract_upload(?array $file): ?string
{
    if ($file === null || !isset($file['error'])) {
        return null;
    }
    $err = (int) $file['error'];
    if ($err === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        throw new RuntimeException(meb_t('import.err_file_size'));
    }
    if ($err !== UPLOAD_ERR_OK) {
        throw new RuntimeException(meb_t('import.err_upload'));
    }
    $tmp = (string) ($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        throw new RuntimeException(meb_t('import.err_upload'));
    }
    return $tmp;
}

$error = '';
$dbOk = false;
$overview = [
    'sessions_count' => 0,
    'snapshots_count' => 0,
    'earliest_session' => null,
    'earliest_snapshot' => null,
    'auto_cutoff' => null,
    'resolved_vin' => MEB_TRONITY_FALLBACK_VIN,
];

try {
    meb_ensure_schema();
    $dbOk = true;
    $overview = meb_tronity_db_overview();
} catch (Throwable $e) {
    meb_log('import DB: ' . $e->getMessage(), false);
    $error = meb_t('common.err_db_unavailable');
}

$result = null;
if (!empty($_SESSION['import_result']) && is_array($_SESSION['import_result'])) {
    $result = $_SESSION['import_result'];
    unset($_SESSION['import_result']);
}

$selectedMode = (string) ($_POST['cutoff_mode'] ?? 'auto');
if (!in_array($selectedMode, ['auto', 'before', 'all'], true)) {
    $selectedMode = 'auto';
}
$beforeValue = trim((string) ($_POST['before'] ?? ''));
$importWeather = !empty($_POST['import_weather']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $dbOk) {
    if (!meb_ui_csrf_ok()) {
        $error = meb_t('login.err_invalid_form');
    } else {
        $runMode = (string) ($_POST['run_mode'] ?? 'preview');
        $dryRun = $runMode !== 'import';
        try {
            $chargesTmp = meb_import_extract_upload(isset($_FILES['charges_file']) && is_array($_FILES['charges_file']) ? $_FILES['charges_file'] : null);
            $tripsTmp = meb_import_extract_upload(isset($_FILES['trips_file']) && is_array($_FILES['trips_file']) ? $_FILES['trips_file'] : null);

            $res = meb_tronity_import([
                'charges_path' => $chargesTmp,
                'trips_path' => $tripsTmp,
                'cutoff_mode' => $selectedMode,
                'before' => $beforeValue,
                'dry_run' => $dryRun,
                'import_weather' => $importWeather,
            ]);

            if (!$dryRun) {
                $_SESSION['import_result'] = $res;
                header('Location: import.php', true, 303);
                exit;
            }
            $result = $res;
        } catch (Throwable $e) {
            $error = $e->getMessage();
            meb_log('import UI: ' . $error, false);
        }
    }
}

$csrf = meb_ui_csrf();
$hasExisting = ($overview['sessions_count'] > 0 || $overview['snapshots_count'] > 0);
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
    .import-field { margin-bottom: 1rem; }
    .import-field input[type="file"] {
      width: 100%;
      padding: 0.55rem 0.65rem;
      font-size: 0.9rem;
      border: 1px dashed var(--line);
      border-radius: 6px;
      background: var(--input-bg);
      color: var(--ink);
    }
    .import-group { margin: 1.1rem 0; }
    .import-group-title {
      display: block;
      font-size: 0.85rem;
      font-weight: 600;
      margin-bottom: 0.45rem;
    }
    .import-opt {
      display: flex;
      align-items: flex-start;
      gap: 0.5rem;
      margin: 0.4rem 0;
      font-weight: 400;
      font-size: 0.9rem;
      cursor: pointer;
    }
    .import-opt input[type="radio"],
    .import-opt input[type="checkbox"] {
      width: auto;
      margin-top: 0.2rem;
      flex: 0 0 auto;
    }
    .import-before {
      margin: 0.35rem 0 0.5rem 1.5rem;
      max-width: 18rem;
    }
    .import-before input[type="text"] {
      padding: 0.45rem 0.6rem;
      font-size: 0.9rem;
    }
    .import-summary {
      margin-top: 1.4rem;
    }
  </style>
</head>
<body>
<main class="narrow">
  <?= meb_ui_brand_bar($appName) ?>
  <?= meb_ui_nav('import.php') ?>
  <p class="lede"><?= meb_h(meb_t('import.lede')) ?></p>

  <?php if ($error !== ''): ?>
    <p class="msg err"><?= meb_h($error) ?></p>
  <?php endif; ?>

  <?php if (is_array($result)): ?>
    <?php $isPreview = !empty($result['dry_run']); ?>
    <p class="msg <?= $isPreview ? '' : 'ok' ?>">
      <?php if ($isPreview): ?>
        <?= meb_h(meb_t('import.preview_banner')) ?>
      <?php else: ?>
        <?= meb_h(meb_t('import.done_banner', [
            'charges' => (string) ($result['charges']['inserted'] ?? 0),
            'trips' => (string) ($result['trips']['inserted'] ?? 0),
            'snapshots' => (string) ($result['snapshots_inserted_total'] ?? 0),
        ])) ?>
      <?php endif; ?>
    </p>
  <?php endif; ?>

  <?php if ($dbOk): ?>
    <div class="panel">
      <div class="status" style="display:flex;flex-wrap:wrap;gap:0.4rem">
        <?php if ($hasExisting): ?>
          <span class="pill"><?= meb_h(meb_t('import.db_stats', [
              'sessions' => meb_fmt_num((float) $overview['sessions_count'], 0),
              'snapshots' => meb_fmt_num((float) $overview['snapshots_count'], 0),
          ])) ?></span>
          <?php if ($overview['auto_cutoff'] !== null): ?>
            <span class="pill ok"><?= meb_h(meb_t('import.db_cutoff', ['cutoff' => (string) $overview['auto_cutoff']])) ?></span>
          <?php endif; ?>
        <?php else: ?>
          <span class="pill ok"><?= meb_h(meb_t('import.db_empty')) ?></span>
        <?php endif; ?>
      </div>

      <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf" value="<?= meb_h($csrf) ?>">

        <div class="import-field">
          <label for="charges_file"><?= meb_h(meb_t('import.charges_label')) ?></label>
          <input id="charges_file" type="file" name="charges_file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet">
        </div>

        <div class="import-field">
          <label for="trips_file"><?= meb_h(meb_t('import.trips_label')) ?></label>
          <input id="trips_file" type="file" name="trips_file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet">
          <p class="hint"><?= meb_h(meb_t('import.files_hint')) ?></p>
        </div>

        <div class="import-group">
          <span class="import-group-title"><?= meb_h(meb_t('import.mode_label')) ?></span>
          <label class="import-opt">
            <input type="radio" name="cutoff_mode" value="auto"<?= $selectedMode === 'auto' ? ' checked' : '' ?>>
            <span><?= meb_h($hasExisting ? meb_t('import.mode_auto') : meb_t('import.mode_auto_empty')) ?></span>
          </label>
          <label class="import-opt">
            <input type="radio" name="cutoff_mode" value="before"<?= $selectedMode === 'before' ? ' checked' : '' ?>>
            <span><?= meb_h(meb_t('import.mode_before')) ?></span>
          </label>
          <div class="import-before">
            <input type="text" name="before" value="<?= meb_h($beforeValue) ?>" placeholder="<?= meb_h(meb_t('import.before_placeholder')) ?>">
          </div>
          <label class="import-opt">
            <input type="radio" name="cutoff_mode" value="all"<?= $selectedMode === 'all' ? ' checked' : '' ?>>
            <span><?= meb_h(meb_t('import.mode_all')) ?></span>
          </label>
        </div>

        <div class="import-group">
          <label class="import-opt">
            <input type="checkbox" name="import_weather" value="1"<?= $importWeather ? ' checked' : '' ?>>
            <span><?= meb_h(meb_t('import.weather_label')) ?></span>
          </label>
          <p class="hint" style="margin-left:1.5rem"><?= meb_h(meb_t('import.weather_hint')) ?></p>
        </div>

        <div class="actions">
          <button type="submit" name="run_mode" value="preview" class="secondary"><?= meb_h(meb_t('import.btn_preview')) ?></button>
          <button type="submit" name="run_mode" value="import"><?= meb_h(meb_t('import.btn_import')) ?></button>
        </div>
      </form>
    </div>
  <?php endif; ?>

  <?php if (is_array($result)): ?>
    <?php
      $isPreview = !empty($result['dry_run']);
      $insCol = $isPreview ? meb_t('import.sum_to_insert') : meb_t('import.sum_inserted');
      $cutoffTxt = !empty($result['cutoff']) ? (string) $result['cutoff'] : meb_t('import.cutoff_none');
      $cSum = $result['charges'] ?? [];
      $tSum = $result['trips'] ?? [];
    ?>
    <section class="import-summary">
      <h2><?= meb_h(meb_t('import.summary_title')) ?></h2>
      <p class="note" style="margin-top:0">
        <?= meb_h(meb_t('import.meta_line', [
            'vin' => (string) ($result['vin'] ?? ''),
            'cutoff' => $cutoffTxt,
        ])) ?>
      </p>
      <div class="table-wrap">
        <table class="responsive">
          <thead>
            <tr>
              <th><?= meb_h(meb_t('import.sum_type')) ?></th>
              <th class="num"><?= meb_h(meb_t('import.sum_parsed')) ?></th>
              <th class="num"><?= meb_h($insCol) ?></th>
              <th class="num"><?= meb_h(meb_t('import.sum_skipped_cutoff')) ?></th>
              <th class="num"><?= meb_h(meb_t('import.sum_skipped_dup')) ?></th>
              <th class="num"><?= meb_h(meb_t('import.sum_snapshots')) ?></th>
            </tr>
          </thead>
          <tbody>
            <tr>
              <td data-label="<?= meb_h(meb_t('import.sum_type')) ?>"><?= meb_h(meb_t('import.row_charges')) ?></td>
              <td class="num" data-label="<?= meb_h(meb_t('import.sum_parsed')) ?>"><?= (int) ($cSum['parsed'] ?? 0) ?></td>
              <td class="num" data-label="<?= meb_h($insCol) ?>"><?= (int) ($cSum['inserted'] ?? 0) ?></td>
              <td class="num" data-label="<?= meb_h(meb_t('import.sum_skipped_cutoff')) ?>"><?= (int) ($cSum['skipped_cutoff'] ?? 0) ?></td>
              <td class="num" data-label="<?= meb_h(meb_t('import.sum_skipped_dup')) ?>"><?= (int) ($cSum['skipped_duplicate'] ?? 0) ?></td>
              <td class="num" data-label="<?= meb_h(meb_t('import.sum_snapshots')) ?>"><?= (int) ($cSum['snapshots_inserted'] ?? 0) ?></td>
            </tr>
            <tr>
              <td data-label="<?= meb_h(meb_t('import.sum_type')) ?>"><?= meb_h(meb_t('import.row_trips')) ?></td>
              <td class="num" data-label="<?= meb_h(meb_t('import.sum_parsed')) ?>"><?= (int) ($tSum['parsed'] ?? 0) ?></td>
              <td class="num" data-label="<?= meb_h($insCol) ?>"><?= (int) ($tSum['inserted'] ?? 0) ?></td>
              <td class="num" data-label="<?= meb_h(meb_t('import.sum_skipped_cutoff')) ?>"><?= (int) ($tSum['skipped_cutoff'] ?? 0) ?></td>
              <td class="num" data-label="<?= meb_h(meb_t('import.sum_skipped_dup')) ?>"><?= (int) ($tSum['skipped_duplicate'] ?? 0) ?></td>
              <td class="num" data-label="<?= meb_h(meb_t('import.sum_snapshots')) ?>"><?= (int) ($tSum['snapshots_inserted'] ?? 0) ?></td>
            </tr>
          </tbody>
        </table>
      </div>
      <?php if (!empty($result['import_weather'])): ?>
        <p class="note"><?= meb_h(meb_t('import.weather_count', ['count' => (string) (int) ($tSum['weather_inserted'] ?? 0)])) ?></p>
      <?php elseif (!$isPreview && ((int) ($tSum['inserted'] ?? 0) > 0)): ?>
        <p class="note"><?= meb_h(meb_t('import.post_weather_hint')) ?></p>
      <?php endif; ?>
    </section>
  <?php endif; ?>
</main>
</body>
</html>
