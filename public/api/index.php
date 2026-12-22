<?php
declare(strict_types=1);

// Ponto de entrada da API do Win.Calend: public/api/index.php?route=<rota>

use WinCalend\Api;
use WinCalend\Config;
use WinCalend\FakeCalendar;
use WinCalend\GoogleCalendar;

$root = dirname(__DIR__, 2);
require $root . '/src/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('X-Frame-Options: DENY');

function respond(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

ini_set('display_errors', '0');
ini_set('log_errors', '1');

try {
    $config = Config::load($root);
    $demo = getenv('WINCALEND_DEMO') === '1' || $config->demoCalendar;
    if ($demo) {
        // Agenda de teste gravada em data/demo-agenda.json; nada vai para o Google.
        $calendar = new FakeCalendar($config->dataDir . '/demo-agenda.json');
    } else {
        $missing = $config->missingGoogleSettings();
        if ($missing) {
            error_log('[win-calend] configuração incompleta: ' . implode('; ', $missing));
            respond(500, ['error' => 'O Win.Calend ainda não está ligado ao Google Calendar: ' . implode('; ', $missing)
                . '. Veja "Conectar a agenda do Google" no README. Para testar sem o Google, coloque AGENDA_DEMO=1 no .env.']);
        }
        $calendar = new GoogleCalendar($config->calendarId, $config->keyFile, $config->dataDir . '/google-token.json');
    }
    date_default_timezone_set($config->timezone);
    $api = new Api($config, $calendar);

    // Sessão PHP guardada em data/sessions, cookie httpOnly + SameSite=Lax (+ Secure sob HTTPS).
    $sessionDir = $config->dataDir . '/sessions';
    if (!is_dir($sessionDir)) {
        @mkdir($sessionDir, 0700, true);
    }
    $lifetime = $config->sessionHours * 3600;
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string) $lifetime);
    session_save_path($sessionDir);
    session_name('wc_sid');
    session_set_cookie_params([
        'lifetime' => $lifetime,
        'path' => '/',
        'secure' => $config->cookieSecure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $route = (string) ($_GET['route'] ?? '');
    $body = [];
    if ($method === 'POST') {
        $raw = (string) file_get_contents('php://input', false, null, 0, 16384);
        $body = $raw === '' ? [] : json_decode($raw, true);
        if (!is_array($body)) {
            respond(400, ['error' => 'Requisição inválida.']);
        }
    }
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '?');
    if (in_array($ip, ['127.0.0.1', '::1'], true) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ip = trim(explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
    }

    $session = $_SESSION;
    [$status, $out, $action] = $api->handle($method, $route, $body, $session, $ip);

    if ($action === 'logout') {
        $_SESSION = [];
        $p = session_get_cookie_params();
        setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Lax']);
        session_destroy();
    } else {
        if ($action === 'login') {
            session_regenerate_id(true);
        }
        $_SESSION = $session;
        session_write_close();
    }
    respond($status, $out);
} catch (Throwable $e) {
    // Detalhes técnicos só no log (e em data/erros.log); nunca senha, chave ou sessão.
    $file = str_replace('\\', '/', $e->getFile());
    $rootFwd = str_replace('\\', '/', $root) . '/';
    $detail = get_class($e) . ': ' . $e->getMessage() . ' em ' . (str_starts_with($file, $rootFwd) ? substr($file, strlen($rootFwd)) : basename($file)) . ':' . $e->getLine();
    error_log('[win-calend] ' . $detail);
    $dataDir = isset($config) ? $config->dataDir : $root . '/data';
    @file_put_contents($dataDir . '/erros.log', date('c') . ' ' . $detail . "\n", FILE_APPEND | LOCK_EX);
    // Acesso pelo próprio computador (php -S / localhost): mostra o motivo na tela para facilitar.
    $local = in_array((string) ($_SERVER['REMOTE_ADDR'] ?? ''), ['127.0.0.1', '::1'], true) && empty($_SERVER['HTTP_X_FORWARDED_FOR']);
    respond(500, ['error' => $local
        ? 'Algo deu errado: ' . $detail
        : 'Algo deu errado. Tente novamente. Se continuar, o administrador pode ver o motivo em data/erros.log.']);
}
