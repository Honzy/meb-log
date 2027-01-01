<?php
declare(strict_types=1);

/**
 * Volkswagen portal authproxy HTTP client (without Play Integrity).
 * Login flow: email/password + optional email OTP verification.
 */

require_once __DIR__ . '/meb_lib.php';

const VW_PORTAL = 'https://www.volkswagen.de';
const VW_IDENTITY = 'https://identity.vwgroup.io';
const VW_PORTAL_UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/148.0.0.0 Safari/537.36';
const VW_PORTAL_REFERER = VW_PORTAL . '/de/besitzer-und-nutzer/myvolkswagen.html';

function vw_portal_login_url(): string
{
    return VW_PORTAL . '/app/authproxy/login?fag=vw-de,vwag-weconnect'
        . '&scope-vw-de=profile,address,phone,carConfigurations,dealers,cars,vin,profession'
        . '&scope-vwag-weconnect=openid,mbb&prompt-vwag-weconnect=none'
        . '&redirectUrl=' . rawurlencode(VW_PORTAL_REFERER)
        // Authproxy session cookie lifetime (seconds): 30 days, refreshed by cron activity every ~5 min.
        . '&sessionTimeout=2592000';
}

function vw_portal_cookie_file(): string
{
    $path = (string) (meb_config()['paths']['token_store'] ?? (__DIR__ . '/data/tokens/weconnect.json'));
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    return $dir . '/portal_cookies.json';
}

/**
 * @return list<array<string,string>>
 */
function vw_portal_load_cookies(): array
{
    $file = vw_portal_cookie_file();
    if (is_file($file)) {
        $json = json_decode((string) file_get_contents($file), true);
        if (is_array($json) && $json !== []) {
            return $json;
        }
    }
    return [];
}

/**
 * @param list<array<string,string>> $cookies
 */
function vw_portal_save_cookies(array $cookies): void
{
    $payload = (string) json_encode(array_values($cookies), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    meb_write_private_file(vw_portal_cookie_file(), $payload);
}

function vw_portal_otp_pending_file(): string
{
    return dirname(vw_portal_cookie_file()) . '/otp_pending.json';
}

/**
 * Is the user currently entering an OTP code (fresh otp_pending.json)?
 * Cron avoids starting a concurrent begin_login during this window so cookies/OTP are not overwritten.
 */
function vw_portal_has_fresh_otp_pending(int $maxAgeSeconds = 600): bool
{
    $file = vw_portal_otp_pending_file();
    if (!is_file($file)) {
        return false;
    }
    $mtime = @filemtime($file);
    if ($mtime === false) {
        return false;
    }
    return (time() - $mtime) < $maxAgeSeconds;
}

/**
 * Does a cookie apply to the given host? Legacy cookies without a domain attribute pass for backward compatibility.
 *
 * @param array<string,string> $cookie
 */
function vw_portal_cookie_matches_host(array $cookie, string $host): bool
{
    $domain = ltrim(strtolower(trim((string) ($cookie['domain'] ?? ''))), '.');
    $host = strtolower(trim($host));
    if ($domain === '' || $host === '') {
        return true;
    }
    if (!empty($cookie['host_only'])) {
        return $host === $domain;
    }
    return $host === $domain || str_ends_with($host, '.' . $domain);
}

/**
 * @param list<array<string,string>> $cookies
 */
function vw_portal_cookie_header(array $cookies, ?string $url = null): string
{
    $host = $url !== null ? strtolower((string) (parse_url($url, PHP_URL_HOST) ?? '')) : '';
    $byName = [];
    foreach ($cookies as $c) {
        if (!isset($c['name'], $c['value'])) {
            continue;
        }
        if ($host !== '' && !vw_portal_cookie_matches_host($c, $host)) {
            continue;
        }
        $name = (string) $c['name'];
        $hasDomain = trim((string) ($c['domain'] ?? '')) !== '';
        // Domain-scoped cookies take precedence over legacy domain-less cookies.
        if (!isset($byName[$name]) || $hasDomain) {
            $byName[$name] = (string) $c['value'];
        }
    }
    $parts = [];
    foreach ($byName as $n => $v) {
        $parts[] = $n . '=' . $v;
    }
    return implode('; ', $parts);
}

/**
 * Merges Set-Cookie headers into the cookie jar with domain isolation and expiry / Max-Age=0 pruning.
 *
 * @param list<array<string,string>> $cookies
 * @param array<string,mixed> $headers
 * @return list<array<string,string>>
 */
function vw_portal_merge_set_cookie(array $cookies, array $headers, ?string $requestUrl = null): array
{
    $reqHost = $requestUrl !== null ? strtolower((string) (parse_url($requestUrl, PHP_URL_HOST) ?? '')) : '';
    $byKey = [];
    foreach ($cookies as $c) {
        if (!isset($c['name'])) {
            continue;
        }
        $dom = ltrim(strtolower(trim((string) ($c['domain'] ?? ''))), '.');
        $byKey[$dom . '|' . (string) $c['name']] = $c;
    }
    foreach ($headers as $name => $value) {
        if (strtolower((string) $name) !== 'set-cookie') {
            continue;
        }
        $lines = is_array($value) ? $value : [$value];
        foreach ($lines as $line) {
            $line = (string) $line;
            if ($line === '' || !str_contains($line, '=')) {
                continue;
            }
            $segments = explode(';', $line);
            $pair = array_shift($segments);
            [$n, $v] = array_pad(explode('=', (string) $pair, 2), 2, '');
            $n = trim($n);
            if ($n === '') {
                continue;
            }

            $domain = $reqHost;
            $hostOnly = $reqHost !== '';
            $delete = false;
            $reject = false;

            foreach ($segments as $seg) {
                $seg = trim($seg);
                if ($seg === '' || !str_contains($seg, '=')) {
                    continue;
                }
                [$ak, $av] = explode('=', $seg, 2);
                $ak = strtolower(trim($ak));
                $av = trim($av);
                if ($ak === 'domain' && $av !== '') {
                    $cand = ltrim(strtolower($av), '.');
                    if (
                        $cand === ''
                        || !str_contains($cand, '.')
                        || ($reqHost !== '' && $reqHost !== $cand && !str_ends_with($reqHost, '.' . $cand))
                    ) {
                        $reject = true;
                        break;
                    }
                    $domain = $cand;
                    $hostOnly = false;
                } elseif ($ak === 'max-age' && is_numeric($av) && (int) $av <= 0) {
                    $delete = true;
                } elseif ($ak === 'expires') {
                    $ts = strtotime($av);
                    if ($ts !== false && $ts <= time()) {
                        $delete = true;
                    }
                }
            }

            if ($reject) {
                continue;
            }

            $key = $domain . '|' . $n;
            // Remove any legacy domain-less copy of the same cookie.
            if ($domain !== '') {
                unset($byKey['|' . $n]);
            }
            if ($delete) {
                unset($byKey[$key]);
                continue;
            }
            $entry = ['name' => $n, 'value' => $v];
            if ($domain !== '') {
                $entry['domain'] = $domain;
                if ($hostOnly) {
                    $entry['host_only'] = '1';
                }
            }
            $byKey[$key] = $entry;
        }
    }
    return array_values($byKey);
}

/**
 * Strips query strings from URLs for errors and logs (avoids leaking long JWT tokens).
 */
function vw_portal_safe_url(string $url): string
{
    $p = parse_url($url);
    if (!is_array($p) || empty($p['host'])) {
        return substr($url, 0, 160);
    }
    $base = ($p['scheme'] ?? 'https') . '://' . $p['host'] . ($p['path'] ?? '');
    if (!empty($p['query'])) {
        parse_str($p['query'], $q);
        if (!empty($q['error']) && is_string($q['error'])) {
            $base .= '?error=' . $q['error'];
        }
    }
    return $base;
}

/**
 * Builds a concise summary of an unexpected HTTP response (5xx outage, Auth0 error page, or _IDK page).
 *
 * @param array{status:int,body:string,url:string} $res
 */
function vw_portal_describe_unexpected(array $res): string
{
    $status = (int) ($res['status'] ?? 0);
    $url = (string) ($res['url'] ?? '');
    $body = (string) ($res['body'] ?? '');
    $safe = vw_portal_safe_url($url);

    if ($status >= 500) {
        $snippet = trim(preg_replace('/\s+/', ' ', strip_tags($body)) ?? '');
        $extra = ($snippet !== '' && strlen($snippet) <= 80) ? ' (' . $snippet . ')' : '';
        return meb_t('vw.server_outage', ['status' => $status, 'extra' => $extra, 'url' => $safe]);
    }

    if (str_contains($url, '/login/ui/error')) {
        $q = [];
        parse_str((string) (parse_url($url, PHP_URL_QUERY) ?? ''), $q);
        $err = isset($q['error']) && is_string($q['error']) ? $q['error'] : 'error';
        $desc = isset($q['error_description']) && is_string($q['error_description']) ? trim($q['error_description']) : '';
        if ($desc !== '') {
            return meb_t('vw.login_error_desc', ['err' => $err, 'desc' => substr($desc, 0, 220)]);
        }
        return meb_t('vw.login_error', ['err' => $err, 'url' => $safe]);
    }

    $page = '';
    if (preg_match('/window\._IDK\s*=\s*(\{.*?\})\s*;/s', $body, $m)) {
        $idk = json_decode($m[1], true);
        if (is_array($idk) && !empty($idk['Data']['page']) && is_string($idk['Data']['page'])) {
            $page = ' [page=' . $idk['Data']['page'] . ']';
        }
    }

    return meb_t('vw.http_unexpected', ['status' => $status, 'page' => $page, 'url' => $safe]);
}

/**
 * Allows only HTTPS requests to Volkswagen Group / Identity Kit / portal domains.
 */
function vw_portal_is_allowed_host(string $url): bool
{
    $parts = parse_url($url);
    if (!is_array($parts)) {
        return false;
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));
    if ($scheme !== 'https' || $host === '') {
        return false;
    }
    $allowed = [
        'volkswagen.de',
        'volkswagen.com',
        'volkswagen-group.com',
        'myvolkswagen.net',
        'vw.com',
        'vwgroup.io',
        'cariad.digital',
        'vwapps.io',
    ];
    foreach ($allowed as $suffix) {
        if ($host === $suffix || str_ends_with($host, '.' . $suffix)) {
            return true;
        }
    }
    return false;
}

/**
 * Performs an HTTP request using an in-memory cookie jar.
 *
 * @param list<array<string,string>> $cookies
 * @param array<string,string> $headers
 * @return array{status:int,body:string,headers:array<string,mixed>,url:string,cookies:list<array<string,string>>,location:?string}
 */
function vw_portal_request(
    string $url,
    array &$cookies,
    ?array $postFields = null,
    array $headers = [],
    bool $follow = false
): array {
    if (!vw_portal_is_allowed_host($url)) {
        throw new RuntimeException('Blocked disallowed upstream URL: ' . vw_portal_safe_url($url));
    }

    $ch = curl_init($url);
    $hdrMap = [
        'user-agent' => 'User-Agent: ' . VW_PORTAL_UA,
        'accept' => 'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'accept-language' => 'Accept-Language: de-DE,de;q=0.9,en;q=0.8',
    ];
    $cookieHeader = vw_portal_cookie_header($cookies, $url);
    if ($cookieHeader !== '') {
        $hdrMap['cookie'] = 'Cookie: ' . $cookieHeader;
    }
    foreach ($headers as $k => $v) {
        $hdrMap[strtolower((string) $k)] = $k . ': ' . $v;
    }
    if ($postFields !== null) {
        $hdrMap['content-type'] = 'Content-Type: application/x-www-form-urlencoded';
    }
    $hdr = array_values($hdrMap);

    $responseHeaders = [];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_MAXREDIRS => 20,
        CURLOPT_TIMEOUT => 35,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER => $hdr,
        CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$responseHeaders): int {
            $len = strlen($headerLine);
            if (str_contains($headerLine, ':')) {
                [$name, $value] = explode(':', $headerLine, 2);
                $name = strtolower(trim($name));
                $value = trim($value);
                if ($name === 'set-cookie') {
                    $responseHeaders['set-cookie'][] = $value;
                } else {
                    $responseHeaders[$name] = $value;
                }
            }
            return $len;
        },
    ]);

    if ($postFields !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postFields));
    }

    $raw = curl_exec($ch);
    if ($raw === false) {
        $err = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException('cURL: ' . $err);
    }
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $finalUrl = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    curl_close($ch);

    $body = substr($raw, $headerSize);
    $cookies = vw_portal_merge_set_cookie($cookies, $responseHeaders, $finalUrl !== '' ? $finalUrl : $url);
    $location = isset($responseHeaders['location']) ? (string) $responseHeaders['location'] : null;

    return [
        'status' => $status,
        'body' => (string) $body,
        'headers' => $responseHeaders,
        'url' => $finalUrl,
        'cookies' => $cookies,
        'location' => $location,
    ];
}

/**
 * Idempotent GET with one quick retry on transient 502/503/504 responses (if the first attempt was fast).
 *
 * @param list<array<string,string>> $cookies
 * @param array<string,string> $headers
 * @return array{status:int,body:string,headers:array<string,mixed>,url:string,cookies:list<array<string,string>>,location:?string}
 */
function vw_portal_request_get_retry(
    string $url,
    array &$cookies,
    array $headers = [],
    int $maxRetries = 1
): array {
    $attempt = 0;
    while (true) {
        $t0 = microtime(true);
        $res = vw_portal_request($url, $cookies, null, $headers, false);
        $elapsed = microtime(true) - $t0;
        if (
            $res['location'] !== null
            || !in_array($res['status'], [502, 503, 504], true)
            || $attempt >= $maxRetries
            || $elapsed >= 12.0
        ) {
            return $res;
        }
        $attempt++;
        usleep(1_500_000);
    }
}

/**
 * @param list<array<string,string>> $cookies
 */
function vw_portal_csrf(array $cookies): ?string
{
    foreach ($cookies as $c) {
        if (($c['name'] ?? '') === 'csrf_token' && trim((string) ($c['value'] ?? '')) !== '') {
            return (string) $c['value'];
        }
    }
    return null;
}

function vw_portal_is_otp_url(string $url): bool
{
    $low = strtolower($url);
    return str_contains($low, '/u/mfa')
        || str_contains($low, 'mfa-email')
        || str_contains($low, 'email-challenge')
        || str_contains($low, '/otp');
}

function vw_portal_is_portal_landing(string $url): bool
{
    return str_contains($url, 'volkswagen.de')
        && !str_contains($url, '/app/authproxy/login')
        && !str_contains($url, 'identity.vwgroup.io');
}

/**
 * @param list<array<string,string>> $cookies
 * @return array{status:string,cookies:list<array<string,string>>,otp_url:?string,message:string}
 */
function vw_portal_begin_login(
    array $cookies = [],
    ?string $overrideEmail = null,
    ?string $overridePassword = null
): array {
    $wc = meb_config()['weconnect'] ?? [];
    $email = trim($overrideEmail !== null ? $overrideEmail : (string) ($wc['email'] ?? ''));
    $password = $overridePassword !== null ? $overridePassword : (string) ($wc['password'] ?? '');

    $url = vw_portal_login_url();
    $otpUrl = null;
    for ($i = 0; $i < 30; $i++) {
        $res = vw_portal_request_get_retry($url, $cookies);
        $cookies = $res['cookies'];
        if ($res['location']) {
            $url = vw_portal_abs($res['url'], $res['location']);
            if (vw_portal_is_otp_url($url)) {
                $otpUrl = $url;
                break;
            }
            if (vw_portal_is_portal_landing($url)) {
                vw_portal_save_cookies($cookies);
                @unlink(vw_portal_otp_pending_file());
                return ['status' => 'ok', 'cookies' => $cookies, 'otp_url' => null, 'message' => meb_t('vw.logged_in_no_otp')];
            }
            continue;
        }
        $html = $res['body'];
        if (vw_portal_is_otp_url($res['url']) || preg_match('/mfa-email|verification code|code from email/i', $html)) {
            $otpUrl = $res['url'];
            break;
        }
        if (str_contains($res['url'], '/u/login') || (str_contains($html, 'name="username"') && str_contains($html, 'name="password"'))) {
            if ($email === '' || $password === '') {
                throw new RuntimeException(meb_t('vw.session_expired_manual_login'));
            }
            if (!preg_match('/name="state"\s+value="([^"]+)"/', $html, $m)) {
                throw new RuntimeException(meb_t('vw.login_form_no_state'));
            }
            $action = $res['url'];
            if (preg_match('/<form\b[^>]*action="([^"]*)"/i', $html, $am) && $am[1] !== '') {
                $action = vw_portal_abs($res['url'], $am[1]);
            }
            $post = vw_portal_request($action, $cookies, [
                'state' => $m[1],
                'username' => $email,
                'password' => $password,
                'action' => 'default',
            ], [
                'Referer' => $res['url'],
                'Origin' => VW_IDENTITY,
            ], false);
            $cookies = $post['cookies'];
            if (($post['status'] === 400 || $post['status'] === 401)
                && (str_contains($post['body'], 'wrong-email-credentials') || str_contains($post['body'], 'INVALID_CREDENTIALS'))) {
                throw new RuntimeException(meb_t('vw.wrong_credentials'));
            }
            if (!$post['location']) {
                throw new RuntimeException(meb_t('vw.login_no_redirect', ['detail' => vw_portal_describe_unexpected($post)]));
            }
            $url = vw_portal_abs($post['url'], $post['location']);
            continue;
        }
        // Identity Kit SPA (consent / marketing)
        $idkHandled = vw_portal_handle_idk_page($res['url'], $html, $cookies);
        if ($idkHandled !== null) {
            $cookies = $idkHandled['cookies'];
            if ($idkHandled['location'] !== null) {
                $url = vw_portal_abs($idkHandled['url'], $idkHandled['location']);
                continue;
            }
        }

        // Skip marketing consent (classic HTML form)
        if (str_contains($res['url'], 'marketing-consent') || str_contains($html, 'marketing-consent')) {
            if (preg_match('/<form\b[^>]*action="([^"]*)"/i', $html, $am)) {
                $fields = vw_portal_parse_hidden_fields($html);
                $fields['action'] = $fields['action'] ?? 'skip';
                $fields['decision'] = 'skip';
                $skip = vw_portal_request(
                    vw_portal_abs($res['url'], $am[1] !== '' ? $am[1] : $res['url']),
                    $cookies,
                    $fields,
                    ['Referer' => $res['url'], 'Origin' => VW_IDENTITY],
                    false
                );
                $cookies = $skip['cookies'];
                if ($skip['location']) {
                    $url = vw_portal_abs($skip['url'], $skip['location']);
                    continue;
                }
            }
        }
        // Skip VW advertising opt-in page (/hooks/data-clean-room -> "Not now" /skip link)
        $cleanRoomSkip = vw_portal_data_clean_room_skip_url($res['url'], $html);
        if ($cleanRoomSkip !== null) {
            $url = $cleanRoomSkip;
            continue;
        }
        throw new RuntimeException(meb_t('vw.unexpected_login_page', ['detail' => vw_portal_describe_unexpected($res)]));
    }

    if ($otpUrl !== null) {
        // Fetch OTP page to obtain cookies and form fields
        $otpPage = vw_portal_request_get_retry($otpUrl, $cookies);
        $cookies = $otpPage['cookies'];
        // Persist OTP transaction together with isolated cookies so cron cannot overwrite them.
        $pendingFile = vw_portal_otp_pending_file();
        meb_write_private_file($pendingFile, (string) json_encode([
            'url' => $otpPage['url'],
            'html' => $otpPage['body'],
            'cookies' => $cookies,
            'at' => meb_now_sql(),
        ]));
        return [
            'status' => 'otp_required',
            'cookies' => $cookies,
            'otp_url' => $otpPage['url'],
            'message' => meb_t('vw.otp_email_sent'),
        ];
    }

    vw_portal_save_cookies($cookies);
    @unlink(vw_portal_otp_pending_file());
    return ['status' => 'ok', 'cookies' => $cookies, 'otp_url' => null, 'message' => meb_t('vw.logged_in')];
}

/**
 * @return array<string,string>
 */
function vw_portal_parse_hidden_fields(string $html): array
{
    $fields = [];
    if (!preg_match_all('/<input\b[^>]*>/i', $html, $tags)) {
        return $fields;
    }
    foreach ($tags[0] as $tag) {
        if (!preg_match('/name="([^"]+)"/i', $tag, $nm)) {
            continue;
        }
        $name = $nm[1];
        $val = '';
        if (preg_match('/value="([^"]*)"/i', $tag, $vm)) {
            $val = $vm[1];
        }
        $type = 'text';
        if (preg_match('/type="([^"]+)"/i', $tag, $tm)) {
            $type = strtolower($tm[1]);
        }
        if ($type === 'submit') {
            continue;
        }
        $fields[$name] = $val;
    }
    return $fields;
}

function vw_portal_abs(string $base, string $rel): string
{
    if (str_starts_with($rel, 'http://') || str_starts_with($rel, 'https://')) {
        return $rel;
    }
    return (string) (new UriResolver())->resolve($base, $rel);
}

/** Minimal relative URL resolver without external dependencies. */
final class UriResolver
{
    public function resolve(string $base, string $rel): string
    {
        if ($rel === '') {
            return $base;
        }
        if ($rel[0] === '/') {
            $p = parse_url($base);
            return ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . $rel;
        }
        $p = parse_url($base);
        $path = $p['path'] ?? '/';
        $dir = preg_replace('#/[^/]*$#', '/', $path) ?: '/';
        return ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . $dir . $rel;
    }
}

/**
 * Submits the email OTP verification code and finishes login.
 *
 * @return array{status:string,message:string}
 */
function vw_portal_submit_otp(string $code): array
{
    $code = trim($code);
    if ($code === '') {
        throw new InvalidArgumentException(meb_t('vw.empty_otp'));
    }
    $pendingFile = vw_portal_otp_pending_file();
    if (!is_file($pendingFile)) {
        throw new RuntimeException(meb_t('vw.no_pending_otp'));
    }
    $pending = json_decode((string) file_get_contents($pendingFile), true);
    if (!is_array($pending) || empty($pending['html']) || empty($pending['url'])) {
        @unlink($pendingFile);
        throw new RuntimeException(meb_t('vw.corrupt_pending_otp'));
    }
    $cookies = !empty($pending['cookies']) && is_array($pending['cookies'])
        ? $pending['cookies']
        : vw_portal_load_cookies();

    $html = (string) $pending['html'];
    $url = (string) $pending['url'];
    $fields = vw_portal_parse_hidden_fields($html);
    // Standard Auth0 MFA form fields
    foreach (['code', 'otp', 'mfa-code', 'token'] as $key) {
        if (array_key_exists($key, $fields) || str_contains($html, 'name="' . $key . '"')) {
            $fields[$key] = $code;
        }
    }
    if (!isset($fields['code']) && !isset($fields['otp']) && !isset($fields['mfa-code'])) {
        $fields['code'] = $code;
    }
    $fields['action'] = $fields['action'] ?? 'default';
    // "Remember this browser" — reduces OTP prompts on subsequent logins.
    if (str_contains($html, 'rememberBrowser') || str_contains($html, 'remember')) {
        $fields['rememberBrowser'] = 'true';
    }

    $action = $url;
    if (preg_match('/<form\b[^>]*action="([^"]*)"/i', $html, $am) && $am[1] !== '') {
        $action = vw_portal_abs($url, $am[1]);
    }

    $res = vw_portal_request($action, $cookies, $fields, [
        'Referer' => $url,
        'Origin' => VW_IDENTITY,
    ], false);
    $cookies = $res['cookies'];

    // Wrong code: Auth0 stays on the OTP form (HTTP 400 or no redirect).
    if (!$res['location']) {
        if ($res['status'] >= 500) {
            throw new RuntimeException(meb_t('vw.otp_verify_error', ['detail' => vw_portal_describe_unexpected($res)]));
        }
        if (str_contains($res['url'], '/login/ui/error')) {
            @unlink($pendingFile);
            throw new RuntimeException(meb_t('vw.retry_login_suffix', ['detail' => vw_portal_describe_unexpected($res)]));
        }
        if (str_contains($res['body'], 'name="state"')) {
            // Refresh pending OTP form state so a typo can be retried.
            meb_write_private_file($pendingFile, (string) json_encode([
                'url' => $res['url'],
                'html' => $res['body'],
                'cookies' => $cookies,
                'at' => meb_now_sql(),
            ]));
        }
        throw new RuntimeException(meb_t('vw.otp_rejected_http', ['status' => $res['status']]));
    }

    $next = vw_portal_abs($res['url'], $res['location']);
    if (vw_portal_is_otp_url($next)) {
        throw new RuntimeException(meb_t('vw.otp_rejected'));
    }
    if (str_contains($next, '/login/ui/error')) {
        @unlink($pendingFile);
        $errRes = vw_portal_request($next, $cookies, null, [], false);
        throw new RuntimeException(meb_t('vw.retry_login_suffix', ['detail' => vw_portal_describe_unexpected($errRes)]));
    }

    // OTP accepted: transaction cannot be replayed; persist updated Auth0 cookies immediately.
    @unlink($pendingFile);
    vw_portal_save_cookies($cookies);

    for ($i = 0; $i < 40; $i++) {
        if (vw_portal_is_portal_landing($next)) {
            vw_portal_save_cookies($cookies);
            return ['status' => 'ok', 'message' => meb_t('vw.otp_ok')];
        }
        if (vw_portal_is_otp_url($next)) {
            throw new RuntimeException(meb_t('vw.otp_rejected'));
        }
        $hop = vw_portal_request_get_retry($next, $cookies);
        $cookies = $hop['cookies'];
        if ($hop['location']) {
            $next = vw_portal_abs($hop['url'], $hop['location']);
            continue;
        }

        // Identity Kit SPA: consent / marketing-consent (window._IDK)
        $idkHandled = vw_portal_handle_idk_page($hop['url'], $hop['body'], $cookies);
        if ($idkHandled !== null) {
            $cookies = $idkHandled['cookies'];
            if ($idkHandled['location'] !== null) {
                $next = vw_portal_abs($idkHandled['url'], $idkHandled['location']);
                continue;
            }
        }

        // Skip marketing consent (classic HTML form)
        if (str_contains($hop['url'], 'marketing-consent') || str_contains($hop['body'], 'marketing-consent')) {
            $fields2 = vw_portal_parse_hidden_fields($hop['body']);
            $fields2['action'] = 'skip';
            $fields2['decision'] = 'skip';
            $act = $hop['url'];
            if (preg_match('/<form\b[^>]*action="([^"]*)"/i', $hop['body'], $am2) && $am2[1] !== '') {
                $act = vw_portal_abs($hop['url'], $am2[1]);
            }
            $skip = vw_portal_request($act, $cookies, $fields2, [
                'Referer' => $hop['url'],
                'Origin' => VW_IDENTITY,
            ], false);
            $cookies = $skip['cookies'];
            if ($skip['location']) {
                $next = vw_portal_abs($skip['url'], $skip['location']);
                continue;
            }
        }
        // Skip VW advertising opt-in page (/hooks/data-clean-room -> "Not now" /skip link)
        $cleanRoomSkip = vw_portal_data_clean_room_skip_url($hop['url'], $hop['body']);
        if ($cleanRoomSkip !== null) {
            $next = $cleanRoomSkip;
            continue;
        }
        if (vw_portal_is_portal_landing($hop['url']) || str_contains($hop['url'], 'myvolkswagen')) {
            vw_portal_save_cookies($cookies);
            return ['status' => 'ok', 'message' => meb_t('vw.otp_ok')];
        }
        if ($hop['status'] >= 500) {
            throw new RuntimeException(meb_t('vw.otp_accepted_server_err', ['detail' => vw_portal_describe_unexpected($hop)]));
        }
        throw new RuntimeException(meb_t('vw.unexpected_after_otp', ['detail' => vw_portal_describe_unexpected($hop)]));
    }
    throw new RuntimeException(meb_t('vw.too_many_redirects'));
}

/**
 * Extracts the "Not now" (/skip) link from VW's advertising opt-in page (/hooks/data-clean-room).
 * Never returns the /accept link.
 */
function vw_portal_data_clean_room_skip_url(string $url, string $html): ?string
{
    $path = rtrim((string) (parse_url($url, PHP_URL_PATH) ?? ''), '/');
    if (!str_ends_with($path, '/hooks/data-clean-room')) {
        return null;
    }
    if (!preg_match_all('/<a\b[^>]*\bhref=(["\'])([^"\']+)\1/i', $html, $matches)) {
        return null;
    }
    foreach ($matches[2] as $rawHref) {
        $href = html_entity_decode($rawHref, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $hrefPath = rtrim((string) (parse_url($href, PHP_URL_PATH) ?? ''), '/');
        if (str_ends_with($hrefPath, '/hooks/data-clean-room/skip')) {
            return vw_portal_abs($url, $href);
        }
    }
    return null;
}

/**
 * Handles Identity Kit SPA consent/marketing pages via window._IDK.
 *
 * @param list<array<string,string>> $cookies
 * @return array{cookies:list<array<string,string>>,location:?string,url:string}|null
 */
function vw_portal_handle_idk_page(string $url, string $html, array &$cookies): ?array
{
    if (!preg_match('/window\._IDK\s*=\s*(\{.*?\})\s*;/s', $html, $m)) {
        return null;
    }
    $idk = json_decode($m[1], true);
    if (!is_array($idk) || !isset($idk['Data']) || !is_array($idk['Data'])) {
        return null;
    }
    $data = $idk['Data'];
    $page = (string) ($data['page'] ?? '');

    if ($page === 'consent') {
        $scopes = [];
        foreach ($data['scopes'] ?? [] as $scope) {
            if (is_array($scope) && isset($scope['id'])) {
                $scopes[] = (string) $scope['id'];
            }
        }
        $post = [
            'relayState' => (string) ($data['relayStateToken'] ?? ''),
            'consentedScopes' => implode(',', $scopes),
            'decision' => 'allow',
        ];
        if (!empty($data['state'])) {
            $post['state'] = (string) $data['state'];
        }
        $action = VW_IDENTITY . '/v2/login/ui/consent';
        $res = vw_portal_request($action, $cookies, $post, [
            'Referer' => $url,
            'Origin' => VW_IDENTITY,
        ], false);
        $cookies = $res['cookies'];
        return ['cookies' => $cookies, 'location' => $res['location'], 'url' => $res['url']];
    }

    if ($page === 'marketing-consent' || str_contains($url, 'marketing-consent')) {
        $post = [
            'relayState' => (string) ($data['relayStateToken'] ?? ''),
            'decision' => 'skip',
        ];
        if (!empty($data['state'])) {
            $post['state'] = (string) $data['state'];
        }
        foreach ([
            VW_IDENTITY . '/v2/login/ui/marketing-consent/skip',
            VW_IDENTITY . '/login/ui/marketing-consent/skip',
        ] as $action) {
            $res = vw_portal_request($action, $cookies, $post, [
                'Referer' => $url,
                'Origin' => VW_IDENTITY,
            ], false);
            $cookies = $res['cookies'];
            if ($res['location']) {
                return ['cookies' => $cookies, 'location' => $res['location'], 'url' => $res['url']];
            }
        }
    }

    return null;
}

/**
 * Refreshes the authproxy session once via the portal login flow and persists cookies.
 *
 * @param list<array<string,string>> $cookies
 */
function vw_portal_refresh_session(array &$cookies): void
{
    if (vw_portal_has_fresh_otp_pending()) {
        throw new RuntimeException(meb_t('vw.waiting_for_otp'));
    }
    $begin = vw_portal_begin_login($cookies);
    $cookies = $begin['cookies'];
    if ($begin['status'] !== 'ok') {
        throw new RuntimeException(meb_t('vw.relogin_requires_otp'));
    }
    vw_portal_save_cookies($cookies);
}

/**
 * @param list<array<string,string>> $cookies
 * @return array{status:int,body:string,cookies:list<array<string,string>>,relogged:bool}
 */
function vw_portal_api_get(
    string $path,
    array &$cookies,
    string $accept = 'application/json',
    bool $reloginOnVehicleStatus = true
): array {
    $relogged = false;
    $csrf = vw_portal_csrf($cookies);
    if ($csrf === null) {
        if (vw_portal_has_fresh_otp_pending()) {
            throw new RuntimeException(meb_t('vw.waiting_for_otp'));
        }
        // Attempt a silent session refresh via the login URL
        $begin = vw_portal_begin_login($cookies);
        $cookies = $begin['cookies'];
        if ($begin['status'] !== 'ok') {
            throw new RuntimeException(meb_t('vw.session_expired_otp', ['detail' => $begin['message']]));
        }
        $relogged = true;
        $csrf = vw_portal_csrf($cookies);
    }
    $res = vw_portal_request(VW_PORTAL . $path, $cookies, null, [
        'Accept' => $accept,
        'Accept-Language' => 'de-DE',
        'x-csrf-token' => (string) $csrf,
        'user-id' => '__userId__',
        'Referer' => VW_PORTAL_REFERER,
        'traceId' => bin2hex(random_bytes(16)),
    ], false);

    $loginRedirect = $res['location'] && str_contains((string) $res['location'], '/u/login');
    $retryStatuses = $reloginOnVehicleStatus ? [401, 403, 412, 428] : [401];
    if (in_array($res['status'], $retryStatuses, true) || $loginRedirect) {
        vw_portal_refresh_session($cookies);
        $relogged = true;
        $csrf = vw_portal_csrf($cookies);
        $res = vw_portal_request(VW_PORTAL . $path, $cookies, null, [
            'Accept' => $accept,
            'Accept-Language' => 'de-DE',
            'x-csrf-token' => (string) $csrf,
            'user-id' => '__userId__',
            'Referer' => VW_PORTAL_REFERER,
            'traceId' => bin2hex(random_bytes(16)),
        ], false);
    }

    $cookies = $res['cookies'];
    vw_portal_save_cookies($cookies);
    return [
        'status' => $res['status'],
        'body' => $res['body'],
        'cookies' => $cookies,
        'relogged' => $relogged,
    ];
}

/**
 * Normalizes a VW authproxy GDC cluster name (accepts both "mod5" and "myvw-mod5-prod").
 */
function vw_portal_normalize_gdc(?string $value): ?string
{
    $raw = strtolower(trim((string) $value));
    if ($raw === '') {
        return null;
    }
    if (str_starts_with($raw, 'myvw-')) {
        $raw = substr($raw, 5);
    }
    if (str_ends_with($raw, '-prod')) {
        $raw = substr($raw, 0, -5);
    }
    $raw = trim($raw, '-');
    if ($raw === '' || preg_match('/^[a-z0-9-]+$/', $raw) !== 1) {
        return null;
    }
    return $raw;
}

/**
 * Extracts a GDC cluster prefix from relation.vehicle.modBackend (e.g. "MBB_ODP" -> "mbb", "MOD5_..." -> "mod5").
 */
function vw_portal_gdc_from_mod_backend(?string $modBackend): ?string
{
    $mod = trim((string) $modBackend);
    if ($mod === '') {
        return null;
    }
    $prefix = explode('_', $mod, 2)[0];
    return vw_portal_normalize_gdc($prefix);
}

/**
 * Optional manual GDC override from config.php (weconnect.gdc).
 *
 * @param array<string,mixed>|null $cfg
 */
function vw_portal_configured_gdc(?array $cfg = null): ?string
{
    $wc = ($cfg ?? meb_config())['weconnect'] ?? [];
    if (!is_array($wc) || !isset($wc['gdc'])) {
        return null;
    }
    return vw_portal_normalize_gdc((string) $wc['gdc']);
}

/**
 * Builds the deduplicated ordered list of GDC cluster candidates to probe for a vehicle.
 *
 * @return list<string>
 */
function vw_portal_gdc_candidates(?string $configured = null, ?string $cached = null, ?string $resolved = null): array
{
    $ordered = [];
    foreach ([$configured, $cached, $resolved, 'wcar', 'mod5', 'mbb'] as $raw) {
        $norm = vw_portal_normalize_gdc($raw);
        if ($norm !== null && !in_array($norm, $ordered, true)) {
            $ordered[] = $norm;
        }
    }
    return $ordered;
}

function vw_portal_gdc_cache_file(): string
{
    return dirname(vw_portal_cookie_file()) . '/portal_gdc.json';
}

function vw_portal_gdc_cache_key(string $vin): string
{
    return hash('sha256', strtoupper(trim($vin)));
}

function vw_portal_load_cached_gdc(string $vin): ?string
{
    $file = vw_portal_gdc_cache_file();
    if (!is_file($file)) {
        return null;
    }
    $json = json_decode((string) file_get_contents($file), true);
    if (!is_array($json)) {
        return null;
    }
    $val = $json[vw_portal_gdc_cache_key($vin)] ?? null;
    return is_string($val) ? vw_portal_normalize_gdc($val) : null;
}

function vw_portal_save_cached_gdc(string $vin, string $gdc): void
{
    $norm = vw_portal_normalize_gdc($gdc);
    if ($norm === null) {
        return;
    }
    $file = vw_portal_gdc_cache_file();
    $map = [];
    if (is_file($file)) {
        $existing = json_decode((string) file_get_contents($file), true);
        if (is_array($existing)) {
            $map = $existing;
        }
    }
    $key = vw_portal_gdc_cache_key($vin);
    if (($map[$key] ?? null) === $norm) {
        return;
    }
    $map[$key] = $norm;
    meb_write_private_file($file, (string) json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

/**
 * Extracts integer odometer_km from the VCF measurements response shape.
 *
 * @param array<string,mixed> $json
 */
function vw_portal_parse_measurements_odometer(array $json): ?int
{
    $items = $json['data'] ?? null;
    if (!is_array($items)) {
        return null;
    }
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $props = $item['properties'] ?? null;
        if (!is_array($props)) {
            continue;
        }
        foreach ($props as $prop) {
            if (!is_array($prop)) {
                continue;
            }
            if (($prop['name'] ?? '') === 'odometer_km' && is_numeric($prop['value'] ?? null)) {
                $odo = (int) round((float) $prop['value']);
                if ($odo >= 0) {
                    return $odo;
                }
            }
        }
    }
    return null;
}

/**
 * @return list<string>
 */
function vw_portal_list_vins(array &$cookies): array
{
    $res = vw_portal_api_get(
        '/app/authproxy/vw-de/proxy/v2/users/me/relations?resourceHost=myvw-vum-prod',
        $cookies
    );
    if ($res['status'] !== 200) {
        throw new RuntimeException('relations HTTP ' . $res['status'] . ': ' . substr($res['body'], 0, 200));
    }
    preg_match_all('/"vin"\s*:\s*"([A-Z0-9]{17})"/', $res['body'], $m);
    return array_values(array_unique($m[1] ?? []));
}

/**
 * Fetches per-VIN relation metadata from myvw-vum-prod.
 *
 * @param list<array<string,string>> $cookies
 * @return array{status:int,relation:array<string,mixed>,mod_backend:string,gdc:?string,relogged:bool}
 */
function vw_portal_fetch_relation(string $vin, array &$cookies, bool $reloginOnVehicleStatus = true): array
{
    $res = vw_portal_api_get(
        '/app/authproxy/vw-de/proxy/v2/users/me/relations/' . rawurlencode($vin) . '?resourceHost=myvw-vum-prod',
        $cookies,
        'application/json',
        $reloginOnVehicleStatus
    );
    $relation = [];
    $mod = '';
    if ($res['status'] === 200) {
        $json = json_decode($res['body'], true);
        if (is_array($json)) {
            $rel = $json['relation'] ?? null;
            if (is_array($rel)) {
                $relation = $rel;
            }
            $mod = (string) ($relation['vehicle']['modBackend'] ?? $json['vehicle']['modBackend'] ?? '');
        }
    }
    return [
        'status' => (int) $res['status'],
        'relation' => $relation,
        'mod_backend' => $mod,
        'gdc' => vw_portal_gdc_from_mod_backend($mod),
        'relogged' => (bool) $res['relogged'],
    ];
}

function vw_portal_resolve_gdc(string $vin, array &$cookies): string
{
    $configured = vw_portal_configured_gdc();
    if ($configured !== null) {
        return $configured;
    }
    $cached = vw_portal_load_cached_gdc($vin);
    if ($cached !== null) {
        return $cached;
    }
    $rel = vw_portal_fetch_relation($vin, $cookies);
    return $rel['gdc'] ?? 'wcar';
}

/**
 * Fetches live charging/battery status with automatic GDC fallback (e.g. wcar -> mod5 -> mbb for VW SW 6.x).
 *
 * @param list<array<string,string>> $cookies
 * @return array<string,mixed>
 */
function vw_portal_charging(string $vin, array &$cookies, ?string &$activeGdc = null): array
{
    $configured = vw_portal_configured_gdc();
    $cached = vw_portal_load_cached_gdc($vin);
    $resolved = null;
    $relationChecked = false;
    $alreadyRelogged = false;

    if ($configured === null && $cached === null) {
        $rel = vw_portal_fetch_relation($vin, $cookies);
        $resolved = $rel['gdc'];
        $relationChecked = true;
        $alreadyRelogged = $rel['relogged'];
    }

    $candidates = vw_portal_gdc_candidates($configured, $cached, $resolved);
    $tried = [];
    $triedBeforeRelogin = [];

    $probeList = static function (array $gdcList) use (
        $vin,
        &$cookies,
        &$alreadyRelogged,
        &$tried,
        &$triedBeforeRelogin,
        &$activeGdc
    ): ?array {
        foreach ($gdcList as $gdc) {
            $wasRelogged = $alreadyRelogged;
            $path = '/app/authproxy/vwag-weconnect/proxy/vehicles/' . rawurlencode($vin)
                . '/charging/status?gdc=myvw-' . rawurlencode($gdc) . '-prod&resourceHost=myvw-vcf-prod';
            // Defer relogin on 403/412/428 while probing clusters: 412 is the standard wrong-GDC error.
            $res = vw_portal_api_get($path, $cookies, '*/*', false);
            if ($res['relogged']) {
                $alreadyRelogged = true;
            } elseif (!$wasRelogged) {
                $triedBeforeRelogin[] = $gdc;
            }
            $tried[$gdc] = $res;
            if ($res['status'] === 200) {
                $json = json_decode($res['body'], true);
                if (!is_array($json)) {
                    throw new RuntimeException(meb_t('vw.charging_invalid_json'));
                }
                vw_portal_save_cached_gdc($vin, $gdc);
                $activeGdc = $gdc;
                return $json['data'] ?? $json;
            }
        }
        return null;
    };

    $data = $probeList($candidates);
    if ($data !== null) {
        return $data;
    }

    // If we started from cache and all default clusters failed, check relations/{vin} for a newly assigned modBackend.
    $refreshedAfterProbe = false;
    if (!$relationChecked) {
        $rel = vw_portal_fetch_relation($vin, $cookies, false);
        if ($rel['relogged']) {
            $alreadyRelogged = true;
            $refreshedAfterProbe = true;
        }
        if ($rel['gdc'] !== null && !in_array($rel['gdc'], $candidates, true)) {
            $candidates[] = $rel['gdc'];
            if (!$refreshedAfterProbe) {
                $data = $probeList([$rel['gdc']]);
                if ($data !== null) {
                    return $data;
                }
            }
        }
    }

    if ($refreshedAfterProbe) {
        $data = $probeList($candidates);
        if ($data !== null) {
            return $data;
        }
    } elseif ($alreadyRelogged && $triedBeforeRelogin !== []) {
        // A later candidate triggered a 401 session refresh: retry clusters that were probed before the refresh.
        $retrySet = array_values(array_unique($triedBeforeRelogin));
        $triedBeforeRelogin = [];
        $data = $probeList($retrySet);
        if ($data !== null) {
            return $data;
        }
    }

    // Stale vwag-weconnect session also answers with 412/403/428: refresh session ONCE and retry.
    $hadAuthLikeStatus = false;
    foreach ($tried as $r) {
        if (in_array($r['status'], [401, 403, 412, 428], true)) {
            $hadAuthLikeStatus = true;
            break;
        }
    }
    if ($hadAuthLikeStatus && !$alreadyRelogged) {
        vw_portal_refresh_session($cookies);
        $alreadyRelogged = true;
        $data = $probeList($candidates);
        if ($data !== null) {
            return $data;
        }
    }

    $primaryGdc = $candidates[0] ?? 'wcar';
    $primaryRes = $tried[$primaryGdc] ?? end($tried);
    $status = is_array($primaryRes) ? (int) ($primaryRes['status'] ?? 0) : 0;
    $body = is_array($primaryRes) ? (string) ($primaryRes['body'] ?? '') : '';
    $summary = [];
    foreach ($tried as $g => $r) {
        $summary[] = $g . '=' . (int) $r['status'];
    }
    throw new RuntimeException(
        'charging HTTP ' . $status . ' (' . implode(', ', $summary) . '): ' . substr($body, 0, 300)
    );
}

/**
 * Fetches maintenance/odometer status using the active GDC with realm & cluster fallbacks.
 *
 * @param list<array<string,string>> $cookies
 * @return array<string,mixed>
 */
function vw_portal_maintenance(string $vin, array &$cookies, ?string $preferredGdc = null): array
{
    $candidates = vw_portal_gdc_candidates($preferredGdc, vw_portal_configured_gdc(), vw_portal_load_cached_gdc($vin));
    $primaryGdc = $candidates[0] ?? 'wcar';

    $attempts = [
        ['vwag-weconnect', $primaryGdc],
        ['vw-de', $primaryGdc],
    ];
    foreach (array_slice($candidates, 1) as $fallbackGdc) {
        $attempts[] = ['vw-de', $fallbackGdc];
        $attempts[] = ['vwag-weconnect', $fallbackGdc];
    }

    $data = [];
    $workingGdc = $primaryGdc;
    foreach ($attempts as [$realm, $gdc]) {
        $path = '/app/authproxy/' . $realm . '/proxy/vehicles/' . rawurlencode($vin)
            . '/maintenance/status?gdc=myvw-' . rawurlencode($gdc) . '-prod&resourceHost=myvw-vcf-prod';
        $res = vw_portal_api_get($path, $cookies, '*/*', false);
        if ($res['status'] === 200) {
            $json = json_decode($res['body'], true);
            if (is_array($json) && is_array($json['data'] ?? null)) {
                $data = $json['data'];
                $workingGdc = $gdc;
                break;
            }
        }
    }

    // Fallback to VCF measurements endpoint only when maintenance/status omitted mileage_km.
    if (!isset($data['mileage_km'])) {
        $measPath = '/app/authproxy/vwag-weconnect/proxy/vehicles/' . rawurlencode($vin)
            . '/measurements?gdc=myvw-' . rawurlencode($workingGdc) . '-prod&resourceHost=myvw-vcf-prod&id=odometer';
        $measRes = vw_portal_api_get($measPath, $cookies, '*/*', false);
        if ($measRes['status'] === 200) {
            $measJson = json_decode($measRes['body'], true);
            if (is_array($measJson)) {
                $odo = vw_portal_parse_measurements_odometer($measJson);
                if ($odo !== null) {
                    $data['mileage_km'] = $odo;
                }
            }
        }
    }

    return $data;
}

/**
 * Diagnostics: probes which authproxy endpoints and GDC clusters the vehicle actually returns (HTTP status + JSON keys).
 *
 * @return list<array{path:string,http:int,keys:list<string>,sample:?array<string,mixed>,error:?string}>
 */
function vw_portal_probe_endpoints(): array
{
    $cookies = vw_portal_load_cookies();
    if ($cookies === [] || vw_portal_csrf($cookies) === null) {
        $begin = vw_portal_begin_login($cookies);
        if ($begin['status'] === 'otp_required') {
            throw new RuntimeException(meb_t('vw.otp_required'));
        }
        $cookies = $begin['cookies'];
    }

    $vin = trim((string) (meb_config()['weconnect']['vin'] ?? ''));
    if ($vin === '') {
        $vins = vw_portal_list_vins($cookies);
        $vin = $vins[0] ?? '';
    }
    if ($vin === '') {
        throw new RuntimeException(meb_t('vw.missing_vin'));
    }

    $out = [];
    $configuredGdc = vw_portal_configured_gdc();
    $cachedGdc = vw_portal_load_cached_gdc($vin);
    $relInfo = vw_portal_fetch_relation($vin, $cookies);
    $relObj = $relInfo['relation'];
    $vehObj = is_array($relObj['vehicle'] ?? null) ? $relObj['vehicle'] : [];
    $out[] = [
        'path' => '_relation',
        'http' => $relInfo['status'],
        'keys' => array_map('strval', array_keys($relObj)),
        'sample' => [
            'modBackend' => $relInfo['mod_backend'] !== '' ? $relInfo['mod_backend'] : null,
            'resolved_gdc' => $relInfo['gdc'],
            'configured_gdc' => $configuredGdc,
            'cached_gdc' => $cachedGdc,
            'role' => $relObj['role'] ?? null,
            'enrollmentStatus' => $relObj['enrollmentStatus'] ?? null,
            'vehicle_keys' => array_map('strval', array_keys($vehObj)),
        ],
        'error' => $relInfo['status'] === 200 ? null : ('HTTP ' . $relInfo['status']),
    ];

    $gdcCandidates = vw_portal_gdc_candidates($configuredGdc, $cachedGdc, $relInfo['gdc']);
    $gdcMatrix = [];
    $gdc = $gdcCandidates[0] ?? 'wcar';
    $foundWorkingGdc = false;
    foreach ($gdcCandidates as $cand) {
        $cPath = '/app/authproxy/vwag-weconnect/proxy/vehicles/' . rawurlencode($vin)
            . '/charging/status?gdc=myvw-' . rawurlencode($cand) . '-prod&resourceHost=myvw-vcf-prod';
        $mPath = '/app/authproxy/vwag-weconnect/proxy/vehicles/' . rawurlencode($vin)
            . '/maintenance/status?gdc=myvw-' . rawurlencode($cand) . '-prod&resourceHost=myvw-vcf-prod';
        $mDePath = '/app/authproxy/vw-de/proxy/vehicles/' . rawurlencode($vin)
            . '/maintenance/status?gdc=myvw-' . rawurlencode($cand) . '-prod&resourceHost=myvw-vcf-prod';
        $cRes = vw_portal_api_get($cPath, $cookies, '*/*', false);
        $mRes = vw_portal_api_get($mPath, $cookies, '*/*', false);
        $mDeRes = vw_portal_api_get($mDePath, $cookies, '*/*', false);
        $gdcMatrix[$cand] = [
            'charging_http' => (int) $cRes['status'],
            'maintenance_weconnect_http' => (int) $mRes['status'],
            'maintenance_vwde_http' => (int) $mDeRes['status'],
        ];
        if (!$foundWorkingGdc && $cRes['status'] === 200) {
            $gdc = $cand;
            $foundWorkingGdc = true;
        }
    }
    $out[] = [
        'path' => '_gdc_matrix',
        'http' => $foundWorkingGdc ? 200 : 412,
        'keys' => array_keys($gdcMatrix),
        'sample' => [
            'selected_gdc' => $gdc,
            'clusters' => $gdcMatrix,
        ],
        'error' => null,
    ];

    $base = '/app/authproxy/vwag-weconnect/proxy/vehicles/' . rawurlencode($vin);
    $qs = '?gdc=myvw-' . rawurlencode($gdc) . '-prod&resourceHost=myvw-vcf-prod';

    $relPaths = [
        'charging/status',
        'maintenance/status',
        'measurements?gdc=myvw-' . rawurlencode($gdc) . '-prod&resourceHost=myvw-vcf-prod&id=range,fuelLevel,odometer',
        'warninglights/last',
        'parkingposition',
        'climatisation/status',
        'access/status',
        'measurements',
        'range/status',
        'fuel/status',
        'trips',
        'trips/shortterm',
        'trips/longterm',
        'charging/profiles',
        'selectivestatus?jobs=charging,climatisation,measurements,access&gdc=myvw-'
            . rawurlencode($gdc) . '-prod&resourceHost=myvw-vcf-prod',
    ];

    foreach ($relPaths as $rel) {
        $path = str_contains($rel, '?') ? ($base . '/' . $rel) : ($base . '/' . $rel . $qs);
        $label = str_contains($rel, '&id=') ? 'measurements(range,fuelLevel,odometer)' : explode('?', $rel, 2)[0];
        try {
            $res = vw_portal_api_get($path, $cookies, '*/*', false);
            $json = json_decode($res['body'], true);
            $data = is_array($json) ? ($json['data'] ?? $json) : null;
            $keys = is_array($data) ? array_keys($data) : [];
            $sample = null;
            if (is_array($data)) {
                // Compact preview: top-level keys without huge arrays.
                $sample = [];
                foreach ($data as $k => $v) {
                    if (is_array($v)) {
                        $sample[$k] = array_keys($v);
                    } elseif (is_scalar($v) || $v === null) {
                        $sample[$k] = $v;
                    } else {
                        $sample[$k] = gettype($v);
                    }
                }
            }
            $out[] = [
                'path' => $label,
                'http' => (int) $res['status'],
                'keys' => array_map('strval', $keys),
                'sample' => $sample,
                'error' => $res['status'] === 200 ? null : substr(trim(preg_replace('/\s+/', ' ', $res['body']) ?? ''), 0, 200),
            ];
        } catch (Throwable $e) {
            $out[] = [
                'path' => $label,
                'http' => 0,
                'keys' => [],
                'sample' => null,
                'error' => $e->getMessage(),
            ];
        }
    }

    // Fields currently consumed vs. additional fields returned by charging status.
    try {
        $activeGdc = null;
        $charging = vw_portal_charging($vin, $cookies, $activeGdc);
        $used = [
            'batteryStatus.currentSOC_pct',
            'batteryStatus.cruisingRangeElectric_km',
            'chargingStatus.chargingState',
            'chargingStatus.chargePower_kW',
            'chargingStatus.chargeRate_kmph',
            'chargingStatus.remainingChargingTimeToComplete_min',
            'plugStatus.plugConnectionState',
            'plugStatus.plugLockState',
            'plugStatus.externalPower',
            'chargingSettings.targetSOC_pct',
        ];
        $flat = [];
        $walk = static function ($node, string $prefix) use (&$walk, &$flat): void {
            if (!is_array($node)) {
                $flat[$prefix] = $node;
                return;
            }
            foreach ($node as $k => $v) {
                $p = $prefix === '' ? (string) $k : $prefix . '.' . $k;
                if (is_array($v) && array_is_list($v)) {
                    $flat[$p] = '[list:' . count($v) . ']';
                } elseif (is_array($v)) {
                    $walk($v, $p);
                } else {
                    $flat[$p] = $v;
                }
            }
        };
        $walk($charging, '');
        $out[] = [
            'path' => '_charging_fields',
            'http' => 200,
            'keys' => array_keys($flat),
            'sample' => [
                'gdc' => $activeGdc,
                'used' => $used,
                'all' => $flat,
            ],
            'error' => null,
        ];
    } catch (Throwable $e) {
        $out[] = [
            'path' => '_charging_fields',
            'http' => 0,
            'keys' => [],
            'sample' => null,
            'error' => $e->getMessage(),
        ];
    }

    vw_portal_save_cookies($cookies);
    return $out;
}

/**
 * Single poll cycle: VIN -> charging + maintenance -> snapshot + charging session.
 *
 * @return array{vin:string,snapshot_id:int,soc:?int,charging_state:?string,message:string}
 */
function vw_portal_poll_once(): array
{
    $cookies = vw_portal_load_cookies();
    if ($cookies === [] || vw_portal_csrf($cookies) === null) {
        if (vw_portal_has_fresh_otp_pending()) {
            throw new RuntimeException(meb_t('vw.waiting_for_otp'));
        }
        $begin = vw_portal_begin_login($cookies);
        if ($begin['status'] === 'otp_required') {
            throw new RuntimeException(meb_t('vw.otp_required_cli'));
        }
        $cookies = $begin['cookies'];
    } else {
        // Keep-alive: fetch MyVolkswagen so authproxy extends sessionTimeout.
        $touch = vw_portal_request(VW_PORTAL_REFERER, $cookies, null, [
            'Accept' => 'text/html',
            'Referer' => VW_PORTAL . '/',
        ], false);
        $cookies = $touch['cookies'];
        if ($touch['location'] && str_contains((string) $touch['location'], '/u/login')) {
            if (vw_portal_has_fresh_otp_pending()) {
                throw new RuntimeException(meb_t('vw.waiting_for_otp'));
            }
            $begin = vw_portal_begin_login($cookies);
            if ($begin['status'] === 'otp_required') {
                throw new RuntimeException(meb_t('vw.session_expired_otp_cli'));
            }
            $cookies = $begin['cookies'];
        }
        vw_portal_save_cookies($cookies);
    }

    $cfgVin = trim((string) (meb_config()['weconnect']['vin'] ?? ''));
    if ($cfgVin !== '') {
        $vin = $cfgVin;
    } else {
        $vins = vw_portal_list_vins($cookies);
        if ($vins === []) {
            throw new RuntimeException(meb_t('vw.no_vin_in_relations'));
        }
        $vin = $vins[0];
    }

    $activeGdc = null;
    $charging = vw_portal_charging($vin, $cookies, $activeGdc);
    $maintenance = vw_portal_maintenance($vin, $cookies, $activeGdc);
    $row = vw_portal_snapshot_row($vin, $charging, $maintenance);

    $prev = meb_latest_snapshot_for_vin($vin);
    $changed = $prev === null || meb_snapshot_has_change($prev, $row);

    if ($changed) {
        $id = meb_insert_snapshot($row);
        meb_update_charge_session($row);
        $message = sprintf(
            'OK vin=%s soc=%s state=%s odo=%s snapshot=%d',
            $vin,
            (string) ($row['soc_pct'] ?? '—'),
            (string) ($row['charging_state'] ?? '—'),
            (string) ($row['odometer_km'] ?? '—'),
            $id
        );
    } else {
        $id = (int) ($prev['id'] ?? 0);
        // While charging, still refresh the open session (updated_at / peak power) even if SoC did not change.
        if ((int) ($row['is_charging'] ?? 0) === 1) {
            meb_update_charge_session($row);
        }
        // Identical message to a state change -> meb_log deduplicates anyway;
        // cron also skips DB log insertion when !saved.
        $message = sprintf(
            'OK vin=%s soc=%s state=%s odo=%s snapshot=%d',
            $vin,
            (string) ($row['soc_pct'] ?? '—'),
            (string) ($row['charging_state'] ?? '—'),
            (string) ($row['odometer_km'] ?? '—'),
            $id
        );
    }

    return [
        'vin' => $vin,
        'snapshot_id' => $id,
        'saved' => $changed,
        'soc' => meb_nullable_int($row['soc_pct'] ?? null),
        'charging_state' => isset($row['charging_state']) ? (string) $row['charging_state'] : null,
        'message' => $message,
    ];
}

/**
 * @param array<string,mixed> $charging
 * @param array<string,mixed> $maintenance
 * @return array<string,mixed>
 */
function vw_portal_snapshot_row(string $vin, array $charging, array $maintenance): array
{
    $bs = $charging['batteryStatus'] ?? [];
    $cs = $charging['chargingStatus'] ?? [];
    $ps = $charging['plugStatus'] ?? [];
    $settings = $charging['chargingSettings'] ?? ($charging['chargeSettings'] ?? []);

    $soc = isset($bs['currentSOC_pct']) ? (int) $bs['currentSOC_pct'] : null;
    $range = isset($bs['cruisingRangeElectric_km']) ? (int) $bs['cruisingRangeElectric_km'] : null;
    $state = isset($cs['chargingState']) ? (string) $cs['chargingState'] : null;
    $power = isset($cs['chargePower_kW']) ? (float) $cs['chargePower_kW'] : null;
    $rate = isset($cs['chargeRate_kmph']) ? (float) $cs['chargeRate_kmph'] : null;
    $remaining = isset($cs['remainingChargingTimeToComplete_min'])
        ? (int) $cs['remainingChargingTimeToComplete_min'] : null;
    $plug = isset($ps['plugConnectionState']) ? (string) $ps['plugConnectionState'] : null;
    $lock = isset($ps['plugLockState']) ? (string) $ps['plugLockState'] : null;
    $ext = isset($ps['externalPower']) ? (string) $ps['externalPower'] : null;
    $target = isset($settings['targetSOC_pct']) ? (int) $settings['targetSOC_pct']
        : (isset($bs['navigationTargetSOC_pct']) ? (int) $bs['navigationTargetSOC_pct'] : null);
    $odo = isset($maintenance['mileage_km']) ? (int) $maintenance['mileage_km'] : null;

    $carTs = $cs['carCapturedTimestamp'] ?? $bs['carCapturedTimestamp'] ?? null;
    $carTimestamp = null;
    if (is_string($carTs) && $carTs !== '') {
        try {
            $dt = new DateTimeImmutable($carTs);
            $carTimestamp = $dt->setTimezone(meb_tz())->format('Y-m-d H:i:s');
        } catch (Throwable) {
            $carTimestamp = null;
        }
    }

    return [
        'vin' => $vin,
        'captured_at' => meb_now_sql(),
        'car_timestamp' => $carTimestamp,
        'soc_pct' => $soc,
        'range_km' => $range,
        'charging_state' => $state,
        'charge_power_kw' => $power,
        'charge_rate_kmph' => $rate,
        'remaining_minutes' => $remaining,
        'plug_connection' => $plug,
        'plug_lock' => $lock,
        'external_power' => $ext,
        'target_soc_pct' => $target,
        'odometer_km' => $odo,
        'latitude' => null,
        'longitude' => null,
        'is_charging' => meb_detect_charging($state, $power) ? 1 : 0,
        'is_plugged' => meb_is_plugged($plug) ? 1 : 0,
        'raw_json' => json_encode($charging, JSON_UNESCAPED_SLASHES),
    ];
}
