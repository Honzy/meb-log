<?php
declare(strict_types=1);

/**
 * Minimal SMTPS (port 465, AUTH LOGIN) plain-text email client.
 */

final class MebSmtpClient
{
    public function __construct(
        private string $host,
        private int $port,
        private string $username,
        private string $password,
        private int $timeout = 30,
    ) {
    }

    public static function validateAddress(string $address): string
    {
        $clean = trim($address);
        if (
            $clean === ''
            || preg_match('/[\r\n\0<>]/', $clean)
            || filter_var($clean, FILTER_VALIDATE_EMAIL) === false
        ) {
            throw new InvalidArgumentException('Invalid email address');
        }
        return $clean;
    }

    public function send(
        string $from,
        string $to,
        string $subject,
        string $body,
        string $fromName = 'MEB Log',
        string $ehloHost = ''
    ): void {
        $from = self::validateAddress($from);
        $to = self::validateAddress($to);
        $subject = str_replace(["\r", "\n"], ' ', $subject);
        $fromName = str_replace(["\r", "\n"], ' ', $fromName);

        $remote = 'ssl://' . $this->host . ':' . $this->port;
        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client(
            $remote,
            $errno,
            $errstr,
            $this->timeout,
            STREAM_CLIENT_CONNECT,
            stream_context_create([
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                    'allow_self_signed' => false,
                ],
            ])
        );

        if ($fp === false) {
            throw new RuntimeException("SMTP connect failed ({$errno}): {$errstr} @ {$remote}");
        }

        stream_set_timeout($fp, $this->timeout);

        $fromDomain = str_contains($from, '@') ? trim(substr($from, strrpos($from, '@') + 1)) : 'localhost';
        if ($fromDomain === '' || !preg_match('/^[a-z0-9.-]+$/i', $fromDomain)) {
            $fromDomain = 'localhost';
        }
        $ehlo = ($ehloHost !== '' && preg_match('/^[a-z0-9.-]+$/i', $ehloHost)) ? $ehloHost : $fromDomain;

        try {
            $this->expect($fp, [220]);
            $this->command($fp, 'EHLO ' . $ehlo, [250]);
            $this->command($fp, 'AUTH LOGIN', [334]);
            $this->command($fp, base64_encode($this->username), [334]);
            $this->command($fp, base64_encode($this->password), [235]);
            $this->command($fp, 'MAIL FROM:<' . $from . '>', [250]);
            $this->command($fp, 'RCPT TO:<' . $to . '>', [250, 251]);
            $this->command($fp, 'DATA', [354]);

            $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
            $encodedFromName = '=?UTF-8?B?' . base64_encode($fromName) . '?=';

            $headers = [
                'Date: ' . date('r'),
                'From: ' . $encodedFromName . ' <' . $from . '>',
                'To: <' . $to . '>',
                'Subject: ' . $encodedSubject,
                'MIME-Version: 1.0',
                'Content-Type: text/plain; charset=UTF-8',
                'Content-Transfer-Encoding: 8bit',
                'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $fromDomain . '>',
            ];

            $data = implode("\r\n", $headers) . "\r\n\r\n" . $this->dotStuff($body) . "\r\n.";
            $this->write($fp, $data);
            $this->expect($fp, [250]);
            $this->command($fp, 'QUIT', [221]);
        } finally {
            fclose($fp);
        }
    }

    private function dotStuff(string $body): string
    {
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        $lines = explode("\n", $body);
        foreach ($lines as &$line) {
            if (str_starts_with($line, '.')) {
                $line = '.' . $line;
            }
        }
        unset($line);
        return implode("\r\n", $lines);
    }

    /** @param resource $fp */
    /** @param list<int> $okCodes */
    private function command($fp, string $cmd, array $okCodes): string
    {
        $this->write($fp, $cmd);
        return $this->expect($fp, $okCodes);
    }

    /** @param resource $fp */
    private function write($fp, string $data): void
    {
        $data = rtrim($data, "\r\n") . "\r\n";
        $written = fwrite($fp, $data);
        if ($written === false) {
            throw new RuntimeException('SMTP write failed');
        }
    }

    /** @param resource $fp */
    /** @param list<int> $okCodes */
    private function expect($fp, array $okCodes): string
    {
        $response = '';
        while (($line = fgets($fp, 515)) !== false) {
            $response .= $line;
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }

        if ($response === '') {
            throw new RuntimeException('SMTP empty response');
        }

        $code = (int) substr($response, 0, 3);
        if (!in_array($code, $okCodes, true)) {
            throw new RuntimeException('SMTP unexpected response: ' . trim($response));
        }

        return $response;
    }
}

/**
 * Sends a plain-text email using the SMTP settings from config.php.
 */
function meb_mail_send(string $subject, string $body): bool
{
    $cfg = meb_config()['mail'] ?? [];
    if (!is_array($cfg)) {
        meb_log('mail: missing mail section in config.php', false);
        return false;
    }

    $to = trim((string) ($cfg['to'] ?? ''));
    if ($to === '' || !str_contains($to, '@')) {
        meb_log('mail: invalid mail.to', false);
        return false;
    }

    if (!empty($cfg['dry_run'])) {
        $dir = __DIR__ . '/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $file = $dir . '/mail-dry-run.txt';
        file_put_contents($file, "Subject: {$subject}\n\n{$body}\n");
        meb_log('mail dry_run → ' . $file, true);
        return true;
    }

    $smtp = $cfg['smtp'] ?? null;
    if (!is_array($smtp) || empty($smtp['host']) || empty($smtp['username']) || empty($smtp['password'])) {
        meb_log('mail: missing mail.smtp (host/username/password)', false);
        return false;
    }

    $from = (string) ($cfg['from'] ?? (string) $smtp['username']);
    $fromName = (string) ($cfg['from_name'] ?? meb_app_name());
    $loginUrl = trim((string) ($cfg['login_url'] ?? ''));
    $ehloHost = $loginUrl !== '' ? (string) (parse_url($loginUrl, PHP_URL_HOST) ?? '') : '';

    try {
        $client = new MebSmtpClient(
            (string) $smtp['host'],
            (int) ($smtp['port'] ?? 465),
            (string) $smtp['username'],
            (string) $smtp['password'],
            (int) ($smtp['timeout'] ?? 30),
        );
        $client->send($from, $to, $subject, $body, $fromName, $ehloHost);
    } catch (Throwable $e) {
        meb_log('mail SMTP: ' . $e->getMessage(), false);
        return false;
    }

    meb_log('mail OK → ' . $to, true);
    return true;
}
