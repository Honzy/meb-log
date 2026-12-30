<?php
declare(strict_types=1);

/**
 * Simple We Connect login wizard (start button -> email OTP -> done).
 */

require __DIR__ . '/meb_ui.php';
require_once __DIR__ . '/vw_portal.php';

meb_ui_bootstrap();
$appName = meb_app_name();
$pageTitle = meb_t('title.login', ['app' => $appName]);
meb_ui_require_unlock($pageTitle);

/**
 * @return never
 */
function meb_login_redirect(): void
{
    header('Location: login.php', true, 303);
    exit;
}

function meb_portal_session_ok(): bool
{
    $cookies = vw_portal_load_cookies();
    return vw_portal_csrf($cookies) !== null;
}

function meb_login_rate_limited(): bool
{
    $file = __DIR__ . '/data/tokens/login_rate.json';
    if (!is_file($file)) {
        return false;
    }
    $data = json_decode((string) file_get_contents($file), true);
    if (!is_array($data)) {
        return false;
    }
    $at = (int) ($data['at'] ?? 0);
    return $at > time() - 120;
}

function meb_login_rate_mark(): void
{
    meb_write_private_file(__DIR__ . '/data/tokens/login_rate.json', (string) json_encode(['at' => time()]));
}

$error = '';
$info = '';
$step = (string) ($_SESSION['login_step'] ?? 'ready');
$configured = meb_weconnect_configured();
$submittedEmail = trim((string) (meb_config()['weconnect']['email'] ?? ''));

try {
    meb_ensure_schema();
} catch (Throwable $e) {
    meb_log('login DB: ' . $e->getMessage(), false);
    $error = meb_t('common.err_db_unavailable');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $error === '') {
    if (!meb_ui_csrf_ok()) {
        $error = meb_t('login.err_invalid_form');
    } else {
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'start_login') {
            $overrideEmail = null;
            $overridePassword = null;
            if (!$configured) {
                $submittedEmail = trim((string) ($_POST['wc_email'] ?? ''));
                $overrideEmail = $submittedEmail;
                $overridePassword = (string) ($_POST['wc_password'] ?? '');
            }

            if (!$configured && ($overrideEmail === '' || $overridePassword === '')) {
                $error = meb_t('login.err_credentials_required');
            } elseif (meb_login_rate_limited()) {
                $error = meb_t('login.err_rate_limited');
            } else {
                try {
                    $result = vw_portal_begin_login(vw_portal_load_cookies(), $overrideEmail, $overridePassword);
                    if ($result['status'] === 'ok') {
                        meb_clear_weconnect_disconnect_alert();
                        $_SESSION['login_step'] = 'done';
                        $_SESSION['login_flash'] = meb_t('login.flash_no_otp');
                        meb_login_redirect();
                    }
                    // Apply rate-limit only when VW actually sent an OTP email (not on 5xx outages).
                    meb_login_rate_mark();
                    $_SESSION['login_step'] = 'otp';
                    $_SESSION['login_flash'] = meb_t('login.flash_otp_sent');
                    meb_login_redirect();
                } catch (Throwable $e) {
                    $error = $e->getMessage();
                    meb_log('login UI start: ' . $error, false);
                }
            }
        } elseif ($action === 'submit_otp') {
            $otpClientKey = meb_client_ip();
            $code = trim((string) ($_POST['otp'] ?? ''));
            if (meb_rate_limit_check('otp_submit', $otpClientKey, 5, 600)) {
                @unlink(vw_portal_otp_pending_file());
                $_SESSION['login_step'] = 'ready';
                $step = 'ready';
                $error = meb_t('login.err_otp_rate_limited');
            } elseif ($code === '') {
                $error = meb_t('login.err_empty_otp');
                $step = 'otp';
            } else {
                try {
                    $result = vw_portal_submit_otp($code);
                    meb_rate_limit_clear('otp_submit', $otpClientKey);
                    meb_clear_weconnect_disconnect_alert();
                    $_SESSION['login_step'] = 'done';
                    $_SESSION['login_flash'] = $result['message'];
                    try {
                        $poll = vw_portal_poll_once();
                        meb_clear_weconnect_disconnect_alert();
                        meb_log($poll['message'], true);
                        meb_set_last_cron_run(true, $poll['message']);
                        $_SESSION['login_flash'] .= ' · ' . $poll['message'];
                    } catch (Throwable $pollErr) {
                        $pollMsg = 'poll: ' . $pollErr->getMessage();
                        meb_log($pollMsg, false);
                        meb_set_last_cron_run(false, $pollMsg);
                        $_SESSION['login_flash'] .= ' · ' . meb_t('login.flash_poll_later', ['error' => $pollErr->getMessage()]);
                    }
                    meb_login_redirect();
                } catch (Throwable $e) {
                    $hits = meb_rate_limit_hit('otp_submit', $otpClientKey, 600);
                    if ($hits >= 5) {
                        @unlink(vw_portal_otp_pending_file());
                        $error = meb_t('login.err_otp_rate_limited');
                        $step = 'ready';
                        $_SESSION['login_step'] = 'ready';
                        meb_log('login UI otp rate-limited: ' . $e->getMessage(), false);
                    } else {
                        $error = $e->getMessage();
                        // Stay on the OTP form only while the pending transaction still exists (e.g. code typo).
                        $stillPending = is_file(vw_portal_otp_pending_file());
                        $step = $stillPending ? 'otp' : 'ready';
                        $_SESSION['login_step'] = $step;
                        meb_log('login UI otp: ' . $error, false);
                    }
                }
            }
        } elseif ($action === 'reset') {
            unset($_SESSION['login_step'], $_SESSION['login_flash']);
            @unlink(vw_portal_otp_pending_file());
            meb_login_redirect();
        }
    }
}

if (!empty($_SESSION['login_flash']) && is_string($_SESSION['login_flash'])) {
    $info = $_SESSION['login_flash'];
    unset($_SESSION['login_flash']);
}
$step = (string) ($_SESSION['login_step'] ?? 'ready');
if ($step === 'otp' && !is_file(vw_portal_otp_pending_file())) {
    $step = 'ready';
    $_SESSION['login_step'] = 'ready';
}
$sessionOk = meb_portal_session_ok();
$csrf = meb_ui_csrf();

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
<main class="narrow">
  <?= meb_ui_brand_bar($appName) ?>
  <?= meb_ui_nav('login.php') ?>
  <p class="lede"><?= meb_h(meb_t('login.lede')) ?></p>

  <?php if ($error !== ''): ?>
    <p class="msg err"><?= meb_h($error) ?></p>
  <?php endif; ?>
  <?php if ($info !== ''): ?>
    <p class="msg ok"><?= meb_h($info) ?></p>
  <?php endif; ?>

  <div class="panel">
    <div class="status" style="display:flex;flex-wrap:wrap;gap:0.4rem">
      <?php if ($configured): ?>
        <span class="pill ok"><?= meb_h(meb_t('login.account_ok')) ?></span>
      <?php else: ?>
        <span class="pill"><?= meb_h(meb_t('login.account_manual')) ?></span>
      <?php endif; ?>
      <?php if ($sessionOk): ?>
        <span class="pill ok"><?= meb_h(meb_t('login.session_ok')) ?></span>
      <?php else: ?>
        <span class="pill warn"><?= meb_h(meb_t('login.session_missing')) ?></span>
      <?php endif; ?>
    </div>

    <?php if ($step === 'otp'): ?>
      <form method="post" class="otp" autocomplete="one-time-code" onsubmit="var b=this.querySelector('button[data-submit-otp]');if(b){b.disabled=true;b.textContent=b.dataset.verifying||'…';}">
        <input type="hidden" name="csrf" value="<?= meb_h($csrf) ?>">
        <input type="hidden" name="action" value="submit_otp">
        <label for="otp"><?= meb_h(meb_t('login.otp_label')) ?></label>
        <input id="otp" type="text" name="otp" inputmode="numeric" pattern="[0-9]*" maxlength="8" required autofocus placeholder="••••••">
        <div class="actions">
          <button type="submit" data-submit-otp="1" data-verifying="<?= meb_h(meb_t('login.verifying')) ?>"><?= meb_h(meb_t('login.otp_submit')) ?></button>
          <button type="submit" name="action" value="reset" class="secondary" formnovalidate><?= meb_h(meb_t('common.cancel')) ?></button>
        </div>
        <p class="hint"><?= meb_h(meb_t('login.otp_hint')) ?></p>
      </form>

    <?php elseif ($step === 'done' && $sessionOk): ?>
      <p class="hint" style="margin-top:0"><?= meb_h(meb_t('login.done_hint')) ?></p>
      <div class="actions">
        <a class="btn" href="index.php"><?= meb_h(meb_t('login.show_overview')) ?></a>
        <form method="post" style="display:inline">
          <input type="hidden" name="csrf" value="<?= meb_h($csrf) ?>">
          <button type="submit" name="action" value="reset" class="secondary"><?= meb_h(meb_t('login.login_again')) ?></button>
        </form>
      </div>

    <?php else: ?>
      <p class="hint" style="margin-top:0">
        <?= meb_h($sessionOk ? meb_t('login.ready_hint_active') : meb_t('login.ready_hint_inactive')) ?>
      </p>
      <form method="post" autocomplete="on">
        <input type="hidden" name="csrf" value="<?= meb_h($csrf) ?>">
        <?php if (!$configured): ?>
          <label for="wc_email"><?= meb_h(meb_t('login.email_label')) ?></label>
          <input id="wc_email" type="email" name="wc_email" value="<?= meb_h($submittedEmail) ?>" required autocomplete="username">
          <label for="wc_password"><?= meb_h(meb_t('login.password_label')) ?></label>
          <input id="wc_password" type="password" name="wc_password" required autocomplete="current-password">
          <p class="hint"><?= meb_h(meb_t('login.manual_credentials_hint')) ?></p>
        <?php endif; ?>
        <div class="actions">
          <button type="submit" name="action" value="start_login">
            <?= meb_h(meb_t('login.start_button')) ?>
          </button>
        </div>
      </form>
    <?php endif; ?>
  </div>
</main>
</body>
</html>
