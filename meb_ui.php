<?php
declare(strict_types=1);

/**
 * Shared web UI helpers: session, password gate, CSRF, unlock form, CSS, navigation.
 */

require_once __DIR__ . '/meb_lib.php';

const MEB_UI_SESSION_SECONDS = 60 * 60 * 24 * 30;

function meb_request_is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    $proto = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
    return $proto === 'https' || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
}

function meb_ui_password(): string
{
    return (string) (meb_config()['security']['ui_password'] ?? '');
}

function meb_ui_unlocked(): bool
{
    $pw = meb_ui_password();
    if ($pw === '') {
        return true;
    }
    $exp = (int) ($_SESSION['ui_expires'] ?? 0);
    return !empty($_SESSION['ui_ok']) && $exp >= time();
}

function meb_ui_csrf(): string
{
    if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return (string) $_SESSION['csrf'];
}

function meb_ui_csrf_ok(): bool
{
    $sent = (string) ($_POST['csrf'] ?? '');
    $known = (string) ($_SESSION['csrf'] ?? '');
    return $sent !== '' && $known !== '' && hash_equals($known, $sent);
}

/**
 * Whitelist of valid top-level UI page filenames for safe redirects.
 *
 * @return list<string>
 */
function meb_ui_allowed_pages(): array
{
    return [
        'index.php',
        'sessions.php',
        'login.php',
        'stats.php',
        'trips.php',
        'calendar.php',
        'logs.php',
        'import.php',
    ];
}

/**
 * Emits defensive HTTP security headers for web UI responses.
 */
function meb_ui_send_security_headers(bool $allowChartCdn = false): void
{
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg' || headers_sent()) {
        return;
    }
    header('X-Frame-Options: DENY', true);
    header('X-Content-Type-Options: nosniff', true);
    header('Referrer-Policy: no-referrer', true);
    $scriptSrc = $allowChartCdn
        ? "'self' 'unsafe-inline' https://cdn.jsdelivr.net"
        : "'self' 'unsafe-inline'";
    header(
        "Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; script-src {$scriptSrc}; img-src 'self' data:; base-uri 'self'; form-action 'self'; frame-ancestors 'none'",
        true
    );
    if (meb_request_is_https()) {
        header('Strict-Transport-Security: max-age=31536000', true);
    }
}

/**
 * Starts the PHP session and handles password unlock / logout submitted via POST.
 */
function meb_ui_bootstrap(): void
{
    meb_ui_send_security_headers(false);

    if (session_status() === PHP_SESSION_ACTIVE) {
        meb_ui_csrf();
        return;
    }

    $sessionDir = __DIR__ . '/data/sessions';
    if (!is_dir($sessionDir)) {
        @mkdir($sessionDir, 0700, true);
    }
    if (is_dir($sessionDir) && is_writable($sessionDir)) {
        session_save_path($sessionDir);
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string) MEB_UI_SESSION_SECONDS);
    session_set_cookie_params([
        'lifetime' => MEB_UI_SESSION_SECONDS,
        'path' => '/',
        'secure' => meb_request_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_name('meb_log_session');
    session_start();
    meb_ui_csrf();

    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !meb_ui_csrf_ok()) {
        return;
    }

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'ui_logout') {
        $_SESSION = [];
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => (string) ($params['path'] ?? '/'),
            'domain' => (string) ($params['domain'] ?? ''),
            'secure' => !empty($params['secure']),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_destroy();
        header('Location: index.php', true, 303);
        exit;
    }

    if ($action === 'ui_unlock') {
        $clientIp = meb_client_ip();
        if (meb_rate_limit_check('ui_unlock', $clientIp, 10, 600)) {
            $_SESSION['ui_unlock_error'] = meb_t('auth.rate_limited');
            $_SESSION['ui_unlock_status'] = 429;
            return;
        }
        $given = (string) ($_POST['ui_password'] ?? '');
        if (meb_ui_password() !== '' && hash_equals(meb_ui_password(), $given)) {
            meb_rate_limit_clear('ui_unlock', $clientIp);
            session_regenerate_id(true);
            $_SESSION['csrf'] = bin2hex(random_bytes(16));
            $_SESSION['ui_ok'] = true;
            $_SESSION['ui_expires'] = time() + MEB_UI_SESSION_SECONDS;
            $target = basename((string) ($_POST['return'] ?? ''));
            if (!in_array($target, meb_ui_allowed_pages(), true)) {
                $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'index.php'));
                $target = in_array($script, meb_ui_allowed_pages(), true) ? $script : 'index.php';
            }
            header('Location: ' . $target, true, 303);
            exit;
        }
        meb_rate_limit_hit('ui_unlock', $clientIp, 600);
        $_SESSION['ui_unlock_error'] = meb_t('auth.wrong_password');
    }
}

/**
 * Renders the login screen and exits if the UI session is not unlocked.
 */
function meb_ui_require_unlock(string $pageTitle): void
{
    if (meb_ui_unlocked()) {
        return;
    }

    $error = '';
    if (!empty($_SESSION['ui_unlock_error']) && is_string($_SESSION['ui_unlock_error'])) {
        $error = $_SESSION['ui_unlock_error'];
        unset($_SESSION['ui_unlock_error']);
    }
    if (!empty($_SESSION['ui_unlock_status']) && is_int($_SESSION['ui_unlock_status'])) {
        http_response_code($_SESSION['ui_unlock_status']);
        unset($_SESSION['ui_unlock_status']);
    }
    $csrf = meb_ui_csrf();
    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'index.php'));
    $return = in_array($script, meb_ui_allowed_pages(), true) ? $script : 'index.php';
    $css = meb_ui_shared_css();
    $themeScript = meb_ui_theme_init_script();

    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store');
    echo '<!DOCTYPE html><html lang="' . meb_h(meb_t('meta.html_lang')) . '"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>' . meb_h($pageTitle) . '</title>' . $themeScript . '<style>' . $css . '</style></head><body><main>';
    echo meb_ui_brand_bar(meb_app_name());
    echo '<p class="lede">' . meb_h(meb_t('auth.lede')) . '</p>';
    if ($error !== '') {
        echo '<p class="msg err">' . meb_h($error) . '</p>';
    }
    echo '<div class="panel"><form method="post" autocomplete="current-password">';
    echo '<input type="hidden" name="csrf" value="' . meb_h($csrf) . '">';
    echo '<input type="hidden" name="action" value="ui_unlock">';
    echo '<input type="hidden" name="return" value="' . meb_h($return) . '">';
    echo '<label for="ui_password">' . meb_h(meb_t('auth.password')) . '</label>';
    echo '<input id="ui_password" type="password" name="ui_password" required autofocus>';
    echo '<div class="actions"><button type="submit">' . meb_h(meb_t('auth.unlock')) . '</button></div>';
    echo '</form></div></main></body></html>';
    exit;
}

/**
 * Emits a tiny synchronous <head> script that restores the saved light/dark theme from
 * localStorage (falling back to prefers-color-scheme) before first paint and wires up
 * all [data-theme-toggle] buttons across the page.
 */
function meb_ui_theme_init_script(): string
{
    $labelsJson = (string) json_encode([
        'dark' => meb_t('theme.dark'),
        'light' => meb_t('theme.light'),
        'toDark' => meb_t('theme.switch_to_dark'),
        'toLight' => meb_t('theme.switch_to_light'),
    ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);

    return '<script>(function(){'
        . 'var KEY="meb_theme",L=' . $labelsJson . ',root=document.documentElement;'
        . 'function readSaved(){try{var v=localStorage.getItem(KEY);return(v==="dark"||v==="light")?v:null;}catch(e){return null;}}'
        . 'function sysTheme(){return(window.matchMedia&&window.matchMedia("(prefers-color-scheme: dark)").matches)?"dark":"light";}'
        . 'var sun="<svg viewBox=\\"0 0 24 24\\" width=\\"15\\" height=\\"15\\" fill=\\"none\\" stroke=\\"currentColor\\" stroke-width=\\"2\\" stroke-linecap=\\"round\\" stroke-linejoin=\\"round\\"><circle cx=\\"12\\" cy=\\"12\\" r=\\"4\\"/><path d=\\"M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41\\"/></svg>";'
        . 'var moon="<svg viewBox=\\"0 0 24 24\\" width=\\"15\\" height=\\"15\\" fill=\\"none\\" stroke=\\"currentColor\\" stroke-width=\\"2\\" stroke-linecap=\\"round\\" stroke-linejoin=\\"round\\"><path d=\\"M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z\\"/></svg>";'
        . 'function syncButtons(t){var isDark=t==="dark";document.querySelectorAll("[data-theme-toggle]").forEach(function(b){'
        . 'var ic=b.querySelector(".theme-icon"),lb=b.querySelector(".theme-label");'
        . 'if(ic)ic.innerHTML=isDark?sun:moon;'
        . 'if(lb)lb.textContent=isDark?L.light:L.dark;'
        . 'var tip=isDark?L.toLight:L.toDark;'
        . 'b.setAttribute("aria-label",tip);b.setAttribute("title",tip);b.setAttribute("aria-pressed",isDark?"true":"false");'
        . '});}'
        . 'function apply(t,emit){root.setAttribute("data-theme",t);syncButtons(t);'
        . 'if(emit){try{window.dispatchEvent(new CustomEvent("meb:themechange",{detail:{theme:t}}));}catch(e){}}}'
        . 'var initial=readSaved()||sysTheme();'
        . 'root.setAttribute("data-theme",initial);'
        . 'document.addEventListener("DOMContentLoaded",function(){syncButtons(root.getAttribute("data-theme")||initial);});'
        . 'document.addEventListener("click",function(ev){var btn=ev.target&&ev.target.closest?ev.target.closest("[data-theme-toggle]"):null;if(!btn)return;'
        . 'var next=(root.getAttribute("data-theme")==="dark")?"light":"dark";'
        . 'try{localStorage.setItem(KEY,next);}catch(e){}'
        . 'apply(next,true);});'
        . 'if(window.matchMedia){var mq=window.matchMedia("(prefers-color-scheme: dark)");'
        . 'var onSys=function(e){if(!readSaved())apply(e.matches?"dark":"light",true);};'
        . 'if(mq.addEventListener)mq.addEventListener("change",onSys);}'
        . '})();</script>';
}

/**
 * Renders the top brand heading row with the light/dark mode toggle button on the right.
 */
function meb_ui_brand_bar(string $appName): string
{
    return '<header class="topbar">'
        . '<h1 class="brand">' . meb_h($appName) . '</h1>'
        . '<button type="button" class="theme-toggle" data-theme-toggle aria-label="' . meb_h(meb_t('theme.switch_to_dark')) . '">'
        . '<span class="theme-icon" aria-hidden="true"></span>'
        . '<span class="theme-label">' . meb_h(meb_t('theme.dark')) . '</span>'
        . '</button>'
        . '</header>';
}

function meb_ui_shared_css(): string
{
    return <<<'CSS'
:root {
  color-scheme: light;
  --bg: #f3efe6;
  --bg-top: #f7f3eb;
  --bg-bottom: #ebe4d7;
  --bg-glow: #e7f0ea;
  --ink: #1c1a16;
  --muted: #6b6458;
  --line: #d7d0c3;
  --card: #fffdf8;
  --input-bg: #ffffff;
  --soft-bg: rgba(255, 253, 248, 0.78);
  --accent: #0f4c3a;
  --accent-ink: #f7f3eb;
  --accent-tint: rgba(15, 76, 58, 0.07);
  --accent-tint-strong: rgba(15, 76, 58, 0.12);
  --ok: #1f7a4c;
  --ok-line: #b7d7c4;
  --warn: #9a6b12;
  --warn-line: #e2d1a4;
  --danger: #8b2e2e;
  --danger-line: #e0b4b4;
  --empty-day: rgba(0, 0, 0, 0.015);
  --mark-drive: #3d9a4a;
  --mark-charge: #3b82c4;
  --chart-grid: rgba(107, 100, 88, 0.25);
}
:root[data-theme="dark"] {
  color-scheme: dark;
  --bg: #141615;
  --bg-top: #181b19;
  --bg-bottom: #101211;
  --bg-glow: rgba(82, 183, 136, 0.12);
  --ink: #ece8df;
  --muted: #a39c8f;
  --line: #2d322e;
  --card: #1c201e;
  --input-bg: #151816;
  --soft-bg: rgba(28, 32, 30, 0.85);
  --accent: #52b788;
  --accent-ink: #0d1612;
  --accent-tint: rgba(82, 183, 136, 0.12);
  --accent-tint-strong: rgba(82, 183, 136, 0.22);
  --ok: #5ec28c;
  --ok-line: #2b5941;
  --warn: #e0b050;
  --warn-line: #5f4b22;
  --danger: #e27878;
  --danger-line: #613131;
  --empty-day: rgba(255, 255, 255, 0.025);
  --mark-drive: #5ec28c;
  --mark-charge: #63a4e8;
  --chart-grid: rgba(163, 156, 143, 0.22);
}
* { box-sizing: border-box; }
body {
  margin: 0;
  font-family: "Iowan Old Style", "Palatino Linotype", Palatino, Georgia, serif;
  background:
    radial-gradient(1200px 500px at 10% -10%, var(--bg-glow) 0%, transparent 55%),
    linear-gradient(180deg, var(--bg-top) 0%, var(--bg) 40%, var(--bg-bottom) 100%);
  color: var(--ink);
  min-height: 100vh;
}
main {
  width: min(920px, calc(100% - 2rem));
  margin: 0 auto;
  padding: 2.5rem 0 4rem;
}
main.narrow { width: min(560px, calc(100% - 2rem)); }
.topbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  margin: 0 0 0.35rem;
}
.brand {
  font-size: clamp(2.2rem, 5.5vw, 3.4rem);
  letter-spacing: -0.03em;
  margin: 0;
  color: var(--accent);
  line-height: 1;
}
.theme-toggle {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  padding: 0.38rem 0.68rem;
  border: 1px solid var(--line);
  border-radius: 999px;
  background: var(--card);
  color: var(--muted);
  font: inherit;
  font-size: 0.85rem;
  line-height: 1;
  cursor: pointer;
  white-space: nowrap;
  flex-shrink: 0;
}
.theme-toggle:hover {
  border-color: var(--accent);
  color: var(--accent);
}
.theme-icon {
  display: inline-flex;
  align-items: center;
}
.lede { margin: 0 0 1.25rem; color: var(--muted); font-size: 1.05rem; }
.nav { margin: 0 0 1.25rem; font-size: 0.95rem; display: flex; flex-wrap: wrap; align-items: baseline; gap: 0.75rem 1.1rem; }
.nav a { color: var(--accent); }
.nav-logout { display: inline; margin: 0 0 0 auto; }
.nav-logout button {
  background: transparent;
  border: 0;
  padding: 0;
  color: var(--muted);
  font: inherit;
  font-size: 0.95rem;
  cursor: pointer;
  text-decoration: underline;
}
.nav-logout button:hover { color: var(--danger); }
.panel {
  background: var(--card);
  border: 1px solid var(--line);
  padding: 1.25rem 1.35rem;
}
.status { display: grid; gap: 0.75rem; margin-bottom: 1.5rem; }
.pill {
  display: inline-block;
  padding: 0.2rem 0.55rem;
  border: 1px solid var(--line);
  background: var(--card);
  font-size: 0.85rem;
}
.pill.ok { color: var(--ok); border-color: var(--ok-line); }
.pill.warn { color: var(--warn); border-color: var(--warn-line); }
.pill.err { color: var(--danger); border-color: var(--danger-line); }
.meta { color: var(--muted); font-size: 0.95rem; }
h2 { font-size: 1.35rem; margin: 0 0 0.75rem; letter-spacing: -0.02em; }
table {
  width: 100%;
  border-collapse: collapse;
  background: var(--card);
  border: 1px solid var(--line);
}
th, td {
  text-align: left;
  padding: 0.65rem 0.75rem;
  border-bottom: 1px solid var(--line);
  font-size: 0.95rem;
  vertical-align: top;
}
th {
  font-weight: 600;
  color: var(--muted);
  font-size: 0.8rem;
  text-transform: uppercase;
  letter-spacing: 0.04em;
}
tr:last-child td { border-bottom: 0; }
.empty {
  padding: 1.25rem;
  border: 1px dashed var(--line);
  background: var(--soft-bg);
  color: var(--muted);
}
.num { font-variant-numeric: tabular-nums; }
label {
  display: block;
  margin: 0.75rem 0 0.35rem;
  color: var(--muted);
  font-size: 0.9rem;
}
input[type="email"],
input[type="password"],
input[type="text"] {
  width: 100%;
  padding: 0.7rem 0.75rem;
  border: 1px solid var(--line);
  background: var(--input-bg);
  color: var(--ink);
  font: inherit;
  font-size: 1.15rem;
}
input::placeholder {
  color: var(--muted);
  opacity: 0.75;
}
.otp input {
  font-size: 1.6rem;
  letter-spacing: 0.35em;
  text-align: center;
}
.actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.6rem;
  margin-top: 1.1rem;
}
button, .btn {
  appearance: none;
  border: 1px solid var(--accent);
  background: var(--accent);
  color: var(--accent-ink);
  font: inherit;
  font-size: 1rem;
  padding: 0.65rem 1.1rem;
  cursor: pointer;
  text-decoration: none;
  display: inline-block;
}
button.secondary, .btn.secondary {
  background: transparent;
  color: var(--accent);
}
.msg {
  margin: 0 0 1rem;
  padding: 0.7rem 0.8rem;
  border: 1px solid var(--line);
  background: var(--soft-bg);
}
.msg.err { border-color: var(--danger-line); color: var(--danger); }
.msg.ok { border-color: var(--ok-line); color: var(--ok); }
.hint { color: var(--muted); font-size: 0.92rem; margin: 0.75rem 0 0; }
.price-form, .kwh-form, .temp-form {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.35rem;
  margin: 0;
}
.price-form input[type="text"],
.kwh-form input[type="text"],
.temp-form input[type="text"] {
  width: 4.5rem;
  padding: 0.35rem 0.4rem;
  font-size: 0.95rem;
  letter-spacing: 0;
}
.temp-form input[type="text"] {
  width: 4rem;
}
.price-form button,
.kwh-form button,
.temp-form button {
  padding: 0.35rem 0.55rem;
  font-size: 0.85rem;
}
.price-unit { color: var(--muted); font-size: 0.85rem; }
.kwh-hint {
  display: block;
  margin-top: 0.2rem;
  color: var(--muted);
  font-size: 0.75rem;
  letter-spacing: 0;
  font-variant-numeric: normal;
}
.day-detail {
  background: var(--card);
  border: 1px solid var(--line);
  padding: 1.1rem 1.2rem 1.15rem;
  margin: 0 0 1.5rem;
}
.day-detail-head {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 0.75rem;
  flex-wrap: wrap;
  margin: 0 0 0.35rem;
}
.day-detail h2 { margin: 0 0 0.35rem; color: var(--accent); font-size: 1.35rem; }
.day-detail-head h2 { margin: 0; }
.day-detail h2 a { color: inherit; text-decoration: none; }
.day-detail h2 a:hover { text-decoration: underline; }
.day-detail-link { color: var(--accent); font-size: 0.9rem; white-space: nowrap; }
.day-detail h3 { margin: 1.1rem 0 0.5rem; font-size: 1rem; color: var(--muted); text-transform: uppercase; letter-spacing: 0.04em; }
.day-detail .sum { margin: 0 0 0.75rem; color: var(--muted); font-size: 0.95rem; }
.day-detail .note { margin: 0.6rem 0 0; color: var(--muted); font-size: 0.8rem; }
.day-detail table { margin: 0; }
.table-wrap {
  width: 100%;
  max-width: 100%;
  overflow-x: auto;
  -webkit-overflow-scrolling: touch;
}
.session-edit {
  margin: 0;
}
.session-edit summary {
  cursor: pointer;
  color: var(--accent);
  font-size: 0.85rem;
  white-space: nowrap;
  list-style: none;
  display: inline-block;
  padding: 0.25rem 0.5rem;
  border: 1px solid var(--line);
  background: var(--soft-bg);
}
.session-edit summary::-webkit-details-marker { display: none; }
.session-edit summary:hover { border-color: var(--accent); }
.session-edit[open] summary {
  border-color: var(--accent);
  margin-bottom: 0.5rem;
}
.session-edit-form {
  display: grid;
  gap: 0.45rem;
  min-width: 13.5rem;
  padding: 0.55rem 0.6rem;
  border: 1px solid var(--line);
  background: var(--soft-bg);
  text-align: left;
}
.session-edit-soc {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 0.45rem;
}
.session-edit-form label {
  margin: 0;
  font-size: 0.75rem;
  color: var(--muted);
  display: grid;
  gap: 0.18rem;
}
.session-edit-form input[type="number"],
.session-edit-form input[type="datetime-local"] {
  width: 100%;
  padding: 0.3rem 0.4rem;
  border: 1px solid var(--line);
  background: var(--input-bg);
  color: var(--ink);
  font: inherit;
  font-size: 0.88rem;
  font-variant-numeric: tabular-nums;
}
.session-edit-form button {
  padding: 0.35rem 0.65rem;
  font-size: 0.85rem;
  justify-self: start;
}
@media (max-width: 960px) {
  .day-detail .table-wrap th,
  .day-detail .table-wrap td {
    padding: 0.5rem 0.45rem;
    font-size: 0.88rem;
  }
  .day-detail .price-form input[type="text"],
  .day-detail .kwh-form input[type="text"],
  .day-detail .temp-form input[type="text"] {
    width: 3.9rem;
    font-size: 0.88rem;
  }
}
@media (max-width: 700px) {
  table.responsive, table.responsive thead, table.responsive tbody,
  table.responsive th, table.responsive td, table.responsive tr { display: block; }
  table.responsive thead { display: none; }
  table.responsive tr { padding: 0.75rem; border-bottom: 1px solid var(--line); }
  table.responsive td { border: 0; padding: 0.15rem 0; }
  table.responsive td::before {
    content: attr(data-label);
    display: block;
    color: var(--muted);
    font-size: 0.75rem;
    text-transform: uppercase;
    letter-spacing: 0.04em;
  }
  .session-edit-form { min-width: 0; }
}
CSS;
}

function meb_ui_nav(string $current): string
{
    $items = [
        'index.php' => meb_t('nav.overview'),
        'sessions.php' => meb_t('nav.sessions'),
        'login.php' => meb_t('nav.weconnect'),
        'stats.php' => meb_t('nav.stats'),
        'trips.php' => meb_t('nav.charts'),
        'calendar.php' => meb_t('nav.calendar'),
        'logs.php' => meb_t('nav.logs'),
        'import.php' => meb_t('nav.import'),
    ];
    $html = '<nav class="nav">';
    foreach ($items as $href => $label) {
        if ($href === $current) {
            $html .= '<span>' . meb_h($label) . '</span>';
        } else {
            $html .= '<a href="' . meb_h($href) . '">' . meb_h($label) . '</a>';
        }
    }
    if (meb_ui_password() !== '') {
        $html .= '<form method="post" class="nav-logout">'
            . '<input type="hidden" name="csrf" value="' . meb_h(meb_ui_csrf()) . '">'
            . '<input type="hidden" name="action" value="ui_logout">'
            . '<button type="submit">' . meb_h(meb_t('nav.logout')) . '</button>'
            . '</form>';
    }
    $html .= '</nav>';
    return $html;
}

/**
 * Handles inline charging session edits (unit price / manual kWh) submitted via POST using PRG.
 *
 * @return array{flash:string,err:string}
 */
function meb_ui_handle_session_post(): array
{
    $flash = '';
    $flashErr = '';
    if (!empty($_SESSION['ui_flash']) && is_string($_SESSION['ui_flash'])) {
        $flash = $_SESSION['ui_flash'];
        unset($_SESSION['ui_flash']);
    }
    if (!empty($_SESSION['ui_flash_err']) && is_string($_SESSION['ui_flash_err'])) {
        $flashErr = $_SESSION['ui_flash_err'];
        unset($_SESSION['ui_flash_err']);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !meb_ui_csrf_ok()) {
        return ['flash' => $flash, 'err' => $flashErr];
    }

    $action = (string) ($_POST['action'] ?? '');
    if ($action !== 'set_price' && $action !== 'set_manual_kwh' && $action !== 'edit_session') {
        return ['flash' => $flash, 'err' => $flashErr];
    }

    $okMsg = '';
    $errMsg = '';
    if ($action === 'set_price') {
        try {
            meb_ensure_schema();
            $id = (int) ($_POST['session_id'] ?? 0);
            $priceRaw = str_replace(',', '.', trim((string) ($_POST['price_per_kwh'] ?? '')));
            if ($priceRaw === '' || !is_numeric($priceRaw)) {
                throw new InvalidArgumentException(meb_t('index.err_invalid_price', ['unit' => meb_price_per_kwh_unit()]));
            }
            meb_set_session_price($id, (float) $priceRaw);
            $okMsg = meb_t('index.price_saved', ['id' => $id]);
        } catch (InvalidArgumentException $e) {
            $errMsg = $e->getMessage();
        } catch (Throwable $e) {
            if ($e instanceof RuntimeException && $e->getMessage() === meb_t('err.session_not_found')) {
                $errMsg = $e->getMessage();
            } else {
                meb_log('session price POST: ' . $e->getMessage(), false);
                $errMsg = meb_t('common.err_db_unavailable');
            }
        }
    } elseif ($action === 'set_manual_kwh') {
        try {
            meb_ensure_schema();
            $id = (int) ($_POST['session_id'] ?? 0);
            $kwhRaw = str_replace(',', '.', trim((string) ($_POST['energy_kwh_manual'] ?? '')));
            if ($kwhRaw === '') {
                meb_set_session_manual_energy($id, null);
                $okMsg = meb_t('index.manual_kwh_cleared', ['id' => $id]);
            } elseif (!is_numeric($kwhRaw)) {
                throw new InvalidArgumentException(meb_t('index.err_invalid_kwh'));
            } else {
                meb_set_session_manual_energy($id, (float) $kwhRaw);
                $okMsg = meb_t('index.manual_kwh_saved', ['id' => $id]);
            }
        } catch (InvalidArgumentException $e) {
            $errMsg = $e->getMessage();
        } catch (Throwable $e) {
            if ($e instanceof RuntimeException && $e->getMessage() === meb_t('err.session_not_found')) {
                $errMsg = $e->getMessage();
            } else {
                meb_log('session kwh POST: ' . $e->getMessage(), false);
                $errMsg = meb_t('common.err_db_unavailable');
            }
        }
    } else {
        try {
            meb_ensure_schema();
            $id = (int) ($_POST['session_id'] ?? 0);
            $parseSoc = static function (string $key): ?int {
                $raw = trim((string) ($_POST[$key] ?? ''));
                if ($raw === '') {
                    return null;
                }
                if (!preg_match('/^-?\d+$/', $raw)) {
                    throw new InvalidArgumentException(meb_t('index.err_invalid_soc'));
                }
                return (int) $raw;
            };
            $startSoc = $parseSoc('start_soc_pct');
            $endSoc = $parseSoc('end_soc_pct');
            $startedAt = trim((string) ($_POST['started_at'] ?? ''));
            $endedRaw = trim((string) ($_POST['ended_at'] ?? ''));
            $endedAt = $endedRaw === '' ? null : $endedRaw;
            meb_update_session_details($id, $startSoc, $endSoc, $startedAt, $endedAt);
            $okMsg = meb_t('index.session_updated', ['id' => $id]);
        } catch (InvalidArgumentException $e) {
            $errMsg = $e->getMessage();
        } catch (Throwable $e) {
            if ($e instanceof RuntimeException && $e->getMessage() === meb_t('err.session_not_found')) {
                $errMsg = $e->getMessage();
            } else {
                meb_log('session edit POST: ' . $e->getMessage(), false);
                $errMsg = meb_t('common.err_db_unavailable');
            }
        }
    }

    if ($okMsg !== '') {
        $_SESSION['ui_flash'] = $okMsg;
    }
    if ($errMsg !== '') {
        $_SESSION['ui_flash_err'] = $errMsg;
    }

    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'index.php'));
    $target = in_array($script, meb_ui_allowed_pages(), true) ? $script : 'index.php';
    $page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 0;
    if ($page > 1) {
        $target .= '?page=' . $page;
    }
    header('Location: ' . $target . '#sessions', true, 303);
    exit;
}

/**
 * Renders the responsive charging sessions table with inline manual kWh, price, and collapsible detail forms.
 *
 * @param list<array<string,mixed>> $sessions
 */
function meb_ui_render_sessions_table(
    array $sessions,
    string $csrf,
    float $defaultPrice,
    int $lossPct,
    string $currency,
    string $priceUnit,
    bool $showStatus = true
): string {
    $priceCol = meb_t('table.price_per_kwh', ['currency' => $currency]);
    $dtInput = static fn (?string $dt): string => ($dt !== null && strlen($dt) >= 16)
        ? (substr($dt, 0, 10) . 'T' . substr($dt, 11, 5))
        : '';

    $out = '<div class="table-wrap"><table class="responsive"><thead><tr>'
        . '<th>' . meb_h(meb_t('table.start')) . '</th>'
        . '<th>' . meb_h(meb_t('table.end')) . '</th>'
        . '<th>' . meb_h(meb_t('table.km_diff')) . '</th>'
        . '<th>' . meb_h(meb_t('table.soc')) . '</th>'
        . '<th>' . meb_h(meb_t('table.kwh')) . '</th>'
        . '<th>' . meb_h($priceCol) . '</th>'
        . '<th>' . meb_h(meb_t('table.cost')) . '</th>'
        . '<th>' . meb_h(meb_t('table.max_kw')) . '</th>'
        . ($showStatus ? '<th>' . meb_h(meb_t('table.status')) . '</th>' : '')
        . '<th></th>'
        . '</tr></thead><tbody>';

    foreach ($sessions as $s) {
        $sid = (int) $s['id'];
        $price = isset($s['price_per_kwh']) ? (float) $s['price_per_kwh'] : $defaultPrice;
        $billed = meb_session_billed_energy_kwh($s);
        $manual = meb_nullable_float($s['energy_kwh_manual'] ?? null);
        $est = meb_nullable_float($s['energy_kwh_est'] ?? null);
        $cost = meb_session_recalc_cost($s);
        $kmDelta = isset($s['km_since_prev']) && $s['km_since_prev'] !== null
            ? (int) $s['km_since_prev']
            : null;
        $manualValue = $manual !== null
            ? (rtrim(rtrim(number_format($manual, 3, '.', ''), '0'), '.') ?: '0')
            : '';
        $billedPlaceholder = $billed !== null
            ? (rtrim(rtrim(number_format($billed, 3, '.', ''), '0'), '.') ?: '0')
            : '';
        $priceValue = rtrim(rtrim(number_format($price, 3, '.', ''), '0'), '.') ?: '0';
        $rawStatus = (string) $s['status'];
        $statusLabel = in_array($rawStatus, ['open', 'closed'], true)
            ? meb_t('status.' . $rawStatus)
            : $rawStatus;
        $startSocVal = $s['start_soc_pct'] !== null && $s['start_soc_pct'] !== '' ? (string) (int) $s['start_soc_pct'] : '';
        $endSocVal = $s['end_soc_pct'] !== null && $s['end_soc_pct'] !== '' ? (string) (int) $s['end_soc_pct'] : '';
        $startedInputVal = $dtInput(isset($s['started_at']) ? (string) $s['started_at'] : null);
        $endedInputVal = $dtInput(isset($s['ended_at']) && $s['ended_at'] !== null ? (string) $s['ended_at'] : null);

        $kwhHint = '';
        if ($manual !== null) {
            $kwhHint = '<span class="kwh-hint">'
                . meb_h(meb_t('index.kwh_hint_manual', ['est' => $est !== null ? (string) $est : '—']))
                . '</span>';
        } elseif ($est !== null && $billed !== null) {
            $kwhHint = '<span class="kwh-hint">'
                . meb_h(meb_t('index.kwh_hint_est', ['est' => (string) $est, 'loss' => (string) $lossPct, 'billed' => (string) $billed]))
                . '</span>';
        }

        $editCell = '<details class="session-edit">'
            . '<summary>' . meb_h(meb_t('common.edit')) . '</summary>'
            . '<form method="post" class="session-edit-form">'
            . '<input type="hidden" name="csrf" value="' . meb_h($csrf) . '">'
            . '<input type="hidden" name="action" value="edit_session">'
            . '<input type="hidden" name="session_id" value="' . $sid . '">'
            . '<div class="session-edit-soc">'
            . '<label>' . meb_h(meb_t('index.edit_start_soc'))
                . '<input type="number" name="start_soc_pct" min="0" max="100" step="1" inputmode="numeric"'
                    . ' value="' . meb_h($startSocVal) . '">'
            . '</label>'
            . '<label>' . meb_h(meb_t('index.edit_end_soc'))
                . '<input type="number" name="end_soc_pct" min="0" max="100" step="1" inputmode="numeric"'
                    . ' value="' . meb_h($endSocVal) . '">'
            . '</label>'
            . '</div>'
            . '<label>' . meb_h(meb_t('index.edit_started_at'))
                . '<input type="datetime-local" name="started_at" required value="' . meb_h($startedInputVal) . '">'
            . '</label>'
            . '<label>' . meb_h(meb_t('index.edit_ended_at'))
                . '<input type="datetime-local" name="ended_at"'
                    . ($rawStatus !== 'open' ? ' required' : '')
                    . ' value="' . meb_h($endedInputVal) . '">'
            . '</label>'
            . '<button type="submit">' . meb_h(meb_t('common.save')) . '</button>'
            . '</form>'
            . '</details>';

        $out .= '<tr>'
            . '<td class="num" data-label="' . meb_h(meb_t('table.start')) . '">' . meb_h((string) $s['started_at']) . '</td>'
            . '<td class="num" data-label="' . meb_h(meb_t('table.end')) . '">' . meb_h((string) ($s['ended_at'] ?? '—')) . '</td>'
            . '<td class="num" data-label="' . meb_h(meb_t('table.km_diff')) . '">'
                . ($kmDelta !== null ? meb_h(meb_fmt_num($kmDelta, 0)) . ' km' : '—')
            . '</td>'
            . '<td class="num" data-label="' . meb_h(meb_t('table.soc')) . '">'
                . meb_h((string) ($s['start_soc_pct'] ?? '—')) . '% → ' . meb_h((string) ($s['end_soc_pct'] ?? '—')) . '%'
            . '</td>'
            . '<td data-label="' . meb_h(meb_t('table.kwh')) . '">'
                . '<form method="post" class="kwh-form">'
                . '<input type="hidden" name="csrf" value="' . meb_h($csrf) . '">'
                . '<input type="hidden" name="action" value="set_manual_kwh">'
                . '<input type="hidden" name="session_id" value="' . $sid . '">'
                . '<input type="text" name="energy_kwh_manual" inputmode="decimal"'
                    . ' value="' . meb_h($manualValue) . '"'
                    . ' placeholder="' . meb_h($billedPlaceholder) . '"'
                    . ' aria-label="' . meb_h(meb_t('index.aria_manual_kwh')) . '">'
                . '<span class="price-unit">kWh</span>'
                . '<button type="submit">' . meb_h(meb_t('common.save')) . '</button>'
                . '</form>'
                . $kwhHint
            . '</td>'
            . '<td data-label="' . meb_h($priceCol) . '">'
                . '<form method="post" class="price-form">'
                . '<input type="hidden" name="csrf" value="' . meb_h($csrf) . '">'
                . '<input type="hidden" name="action" value="set_price">'
                . '<input type="hidden" name="session_id" value="' . $sid . '">'
                . '<input type="text" name="price_per_kwh" inputmode="decimal"'
                    . ' value="' . meb_h($priceValue) . '"'
                    . ' aria-label="' . meb_h(meb_t('index.aria_price_per_kwh', ['unit' => $priceUnit])) . '">'
                . '<span class="price-unit">' . meb_h($currency) . '</span>'
                . '<button type="submit">' . meb_h(meb_t('common.save')) . '</button>'
                . '</form>'
            . '</td>'
            . '<td class="num" data-label="' . meb_h(meb_t('table.cost')) . '">'
                . ($cost !== null && $cost !== '' ? meb_h(meb_fmt_num((float) $cost, 2) . ' ' . $currency) : '—')
            . '</td>'
            . '<td class="num" data-label="' . meb_h(meb_t('table.max_kw')) . '">' . meb_h((string) ($s['max_power_kw'] ?? '—')) . '</td>'
            . ($showStatus ? '<td data-label="' . meb_h(meb_t('table.status')) . '">' . meb_h($statusLabel) . '</td>' : '')
            . '<td data-label="' . meb_h(meb_t('common.edit')) . '">' . $editCell . '</td>'
            . '</tr>';
    }

    $out .= '</tbody></table></div>';
    return $out;
}

/**
 * Handles manual per-trip temperature overrides submitted via POST on calendar.php using PRG.
 *
 * @return array{flash:string,err:string}
 */
function meb_ui_handle_trip_temp_post(string $monthYm, string $dayYmd): array
{
    $flash = '';
    $flashErr = '';
    if (!empty($_SESSION['ui_flash']) && is_string($_SESSION['ui_flash'])) {
        $flash = $_SESSION['ui_flash'];
        unset($_SESSION['ui_flash']);
    }
    if (!empty($_SESSION['ui_flash_err']) && is_string($_SESSION['ui_flash_err'])) {
        $flashErr = $_SESSION['ui_flash_err'];
        unset($_SESSION['ui_flash_err']);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !meb_ui_csrf_ok()) {
        return ['flash' => $flash, 'err' => $flashErr];
    }

    $action = (string) ($_POST['action'] ?? '');
    if ($action !== 'set_trip_temp') {
        return ['flash' => $flash, 'err' => $flashErr];
    }

    $okMsg = '';
    $errMsg = '';
    try {
        meb_ensure_schema();
        $tripEndAt = trim((string) ($_POST['trip_end_at'] ?? ''));
        $raw = str_replace([',', '−'], ['.', '-'], trim((string) ($_POST['temp_c_manual'] ?? '')));
        if ($raw === '') {
            meb_set_trip_temp_override($tripEndAt, null);
            $okMsg = meb_t('calendar.temp_cleared');
        } elseif (!is_numeric($raw)) {
            throw new InvalidArgumentException(meb_t('calendar.err_invalid_temp'));
        } else {
            meb_set_trip_temp_override($tripEndAt, (float) $raw);
            $okMsg = meb_t('calendar.temp_saved');
        }
    } catch (InvalidArgumentException $e) {
        $errMsg = $e->getMessage();
    } catch (Throwable $e) {
        meb_log('trip temp POST: ' . $e->getMessage(), false);
        $errMsg = meb_t('common.err_db_unavailable');
    }

    if ($okMsg !== '') {
        $_SESSION['ui_flash'] = $okMsg;
    }
    if ($errMsg !== '') {
        $_SESSION['ui_flash_err'] = $errMsg;
    }

    $params = [];
    if (preg_match('/^\d{4}-\d{2}$/', $monthYm)) {
        $params['month'] = $monthYm;
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dayYmd)) {
        $params['day'] = $dayYmd;
    }
    $target = 'calendar.php' . ($params !== [] ? ('?' . http_build_query($params)) : '') . '#day';
    header('Location: ' . $target, true, 303);
    exit;
}

/**
 * Renders the responsive daily trips table and explanatory note (shared by index.php and calendar.php).
 * When $csrf is non-empty, renders an inline manual temperature form per trip.
 *
 * @param list<array<string,mixed>> $trips
 */
function meb_ui_render_trips_table(array $trips, string $batteryCapLabel, string $csrf = ''): string
{
    $hm = static fn (?string $dt): string => ($dt !== null && $dt !== '' && strlen($dt) >= 16) ? substr($dt, 11, 5) : '—';
    $fmtInput = static fn (float $v): string => rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.') ?: '0';

    $out = '<div class="table-wrap"><table class="responsive"><thead><tr>'
        . '<th>' . meb_h(meb_t('table.time')) . '</th>'
        . '<th>' . meb_h(meb_t('table.km')) . '</th>'
        . '<th>' . meb_h(meb_t('table.soc')) . '</th>'
        . '<th>' . meb_h(meb_t('table.consumption')) . '</th>'
        . '<th>' . meb_h(meb_t('table.temp')) . '</th>'
        . '</tr></thead><tbody>';

    foreach ($trips as $t) {
        $tKm = (int) $t['km'];
        $cons = $tKm >= 5
            ? meb_calc_consumption_kwh_per_100km(null, $tKm, $t['start_soc'], $t['end_soc'], null, 0.0)
            : null;
        $tTemp = isset($t['temp_c']) && $t['temp_c'] !== null ? (float) $t['temp_c'] : null;
        $tAuto = isset($t['temp_auto_c']) && $t['temp_auto_c'] !== null ? (float) $t['temp_auto_c'] : null;
        $tManual = isset($t['temp_manual_c']) && $t['temp_manual_c'] !== null ? (float) $t['temp_manual_c'] : null;
        $endAt = (string) ($t['end_at'] ?? '');

        if ($csrf !== '' && $endAt !== '') {
            $manualVal = $tManual !== null ? $fmtInput($tManual) : '';
            $autoPlaceholder = $tAuto !== null ? $fmtInput($tAuto) : '';
            $tempHint = '';
            if ($tManual !== null) {
                $tempHint = '<span class="kwh-hint">' . meb_h(
                    $tAuto !== null
                        ? meb_t('calendar.temp_hint_manual', ['auto' => meb_fmt_num($tAuto, 1)])
                        : meb_t('calendar.temp_hint_manual_only')
                ) . '</span>';
            }
            $tempCell = '<form method="post" class="temp-form">'
                . '<input type="hidden" name="csrf" value="' . meb_h($csrf) . '">'
                . '<input type="hidden" name="action" value="set_trip_temp">'
                . '<input type="hidden" name="trip_end_at" value="' . meb_h($endAt) . '">'
                . '<input type="text" name="temp_c_manual" inputmode="decimal"'
                    . ' value="' . meb_h($manualVal) . '"'
                    . ' placeholder="' . meb_h($autoPlaceholder) . '"'
                    . ' aria-label="' . meb_h(meb_t('calendar.aria_manual_temp')) . '">'
                . '<span class="price-unit">°C</span>'
                . '<button type="submit">' . meb_h(meb_t('common.save')) . '</button>'
                . '</form>'
                . $tempHint;
        } else {
            $tempCell = $tTemp !== null ? meb_h(meb_fmt_num($tTemp, 1)) . ' °C' : '—';
        }

        $out .= '<tr>'
            . '<td class="num" data-label="' . meb_h(meb_t('table.time')) . '">'
                . (!empty($t['approx_start']) ? '~' : '') . meb_h($hm($t['start_at'] ?? null)) . '–' . meb_h($hm($t['end_at'] ?? null))
            . '</td>'
            . '<td class="num" data-label="' . meb_h(meb_t('table.km')) . '">' . meb_h(meb_fmt_num($tKm, 0)) . ' km</td>'
            . '<td class="num" data-label="' . meb_h(meb_t('table.soc')) . '">'
                . meb_h((string) ($t['start_soc'] ?? '—')) . '% → ' . meb_h((string) ($t['end_soc'] ?? '—')) . '%'
            . '</td>'
            . '<td class="num" data-label="' . meb_h(meb_t('table.consumption')) . '">'
                . ($cons !== null ? meb_h(meb_fmt_num($cons, 1)) : '—')
            . '</td>'
            . '<td class="num" data-label="' . meb_h(meb_t('table.temp')) . '">' . $tempCell . '</td>'
            . '</tr>';
    }

    $out .= '</tbody></table></div>'
        . '<p class="note">' . meb_h(meb_t('calendar.trips_note', ['cap' => $batteryCapLabel])) . '</p>';
    return $out;
}
