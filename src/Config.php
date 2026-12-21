<?php
declare(strict_types=1);

namespace WinCalend;

/** Configuração lida do arquivo .env (formato CHAVE=valor) e das variáveis de ambiente. */
final class Config
{
    public string $sessionSecret = '';
    public int $sessionHours = 8;
    public string $calendarId = '';
    public string $keyFile = '';
    public string $timezone = 'America/Sao_Paulo';
    public string $dataDir = '';
    public int $loginMaxFailures = 5;
    public int $loginWindowMinutes = 15;
    public int $loginBlockMinutes = 15;
    public int $maxQueryDays = 366;
    public bool $deleteAdminOnly = false;
    public bool $cookieSecure = false;

    /** @param array<string,string> $env */
    public static function fromArray(array $env, string $root): self
    {
        $c = new self();
        $path = static function (string $p) use ($root): string {
            if ($p === '') {
                return '';
            }
            return ($p[0] === '/' || preg_match('/^[A-Za-z]:[\\\\\/]/', $p)) ? $p : $root . '/' . ltrim($p, './');
        };
        $int = static fn (string $k, int $d): int => isset($env[$k]) && (int) $env[$k] > 0 ? (int) $env[$k] : $d;
        $bool = static fn (string $k, bool $d): bool => isset($env[$k]) && $env[$k] !== ''
            ? in_array(strtolower($env[$k]), ['1', 'true', 'sim', 'yes', 'on'], true)
            : $d;

        $c->sessionSecret = $env['SESSION_SECRET'] ?? '';
        $c->sessionHours = $int('SESSION_HOURS', 8);
        $c->calendarId = $env['GOOGLE_CALENDAR_ID'] ?? '';
        $c->keyFile = $path($env['GOOGLE_SERVICE_ACCOUNT_KEY_FILE'] ?? '');
        $c->timezone = ($env['TIMEZONE'] ?? '') !== '' ? $env['TIMEZONE'] : 'America/Sao_Paulo';
        $c->dataDir = ($env['DATA_DIR'] ?? '') !== '' ? $path($env['DATA_DIR']) : $root . '/data';
        $c->loginMaxFailures = $int('LOGIN_MAX_FAILURES', 5);
        $c->loginWindowMinutes = $int('LOGIN_WINDOW_MINUTES', 15);
        $c->loginBlockMinutes = $int('LOGIN_BLOCK_MINUTES', 15);
        $c->maxQueryDays = $int('MAX_QUERY_DAYS', 366);
        $c->deleteAdminOnly = $bool('DELETE_ADMIN_ONLY', false);
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $c->cookieSecure = $bool('COOKIE_SECURE', $isHttps);
        return $c;
    }

    public static function load(string $root): self
    {
        $env = [];
        $file = $root . '/.env';
        if (is_file($file)) {
            foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                    continue;
                }
                [$k, $v] = explode('=', $line, 2);
                $v = trim($v);
                if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && $v[-1] === $v[0]) {
                    $v = substr($v, 1, -1);
                }
                $env[trim($k)] = $v;
            }
        }
        foreach (['SESSION_SECRET', 'SESSION_HOURS', 'GOOGLE_CALENDAR_ID', 'GOOGLE_SERVICE_ACCOUNT_KEY_FILE', 'TIMEZONE',
            'DATA_DIR', 'LOGIN_MAX_FAILURES', 'LOGIN_WINDOW_MINUTES', 'LOGIN_BLOCK_MINUTES', 'MAX_QUERY_DAYS',
            'DELETE_ADMIN_ONLY', 'COOKIE_SECURE'] as $k) {
            $v = getenv($k);
            if ($v !== false && $v !== '') {
                $env[$k] = $v;
            }
        }
        return self::fromArray($env, $root);
    }
}
