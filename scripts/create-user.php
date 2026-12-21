<?php
declare(strict_types=1);

// Cria um usuário em data/users.json. Uso (no servidor):
//   php scripts/create-user.php --username maria --name "Maria Silva" --role lider
// A senha é pedida no terminal, sem eco. Só o hash bcrypt é gravado.

use WinCalend\Auth;
use WinCalend\Config;
use WinCalend\Dates;
use WinCalend\Store;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__);
require $root . '/src/bootstrap.php';

$args = getopt('', ['username:', 'name:', 'role:']);
$username = strtolower(trim((string) ($args['username'] ?? '')));
$displayName = trim((string) ($args['name'] ?? ''));
$role = trim((string) ($args['role'] ?? 'lider'));

function fail(string $msg): never
{
    fwrite(STDERR, $msg . PHP_EOL);
    exit(1);
}

function askHidden(string $prompt): string
{
    if (PHP_OS_FAMILY === 'Windows') {
        // No Windows (PowerShell/CMD) não há stty: pede a senha oculta pelo PowerShell.
        $ps = 'powershell -NoProfile -Command "$s = Read-Host -AsSecureString -Prompt \'' . str_replace('í', 'i', rtrim($prompt, ': ')) . '\'; '
            . '[Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($s))"';
        $value = shell_exec($ps);
        if (is_string($value) && $value !== '') {
            return rtrim($value, "\r\n");
        }
        fwrite(STDOUT, '(a senha vai aparecer na tela) ');
    }
    fwrite(STDOUT, $prompt);
    $isTty = PHP_OS_FAMILY !== 'Windows' && (function_exists('posix_isatty') ? posix_isatty(STDIN) : true);
    if ($isTty) {
        shell_exec('stty -echo 2>/dev/null');
    }
    $value = rtrim((string) fgets(STDIN), "\r\n");
    if ($isTty) {
        shell_exec('stty echo 2>/dev/null');
    }
    fwrite(STDOUT, PHP_EOL);
    return $value;
}

if (!preg_match('/^[a-z0-9._-]{2,40}$/', $username)) {
    fail('Informe --username com 2 a 40 caracteres (letras minúsculas, números, ponto, hífen ou sublinhado).');
}
if ($displayName === '' || strlen($displayName) > 160) {
    fail('Informe --name com 1 a 80 caracteres.');
}
if (!in_array($role, ['admin', 'lider'], true)) {
    fail('--role deve ser "admin" ou "lider".');
}

$config = Config::load($root);
$store = new Store($config->dataDir);
$data = $store->readJson(Auth::USERS_FILE, ['users' => []]);
$data['users'] ??= [];
foreach ($data['users'] as $u) {
    if (strtolower($u['username']) === $username) {
        fail("Já existe um usuário \"$username\".");
    }
}

$password = askHidden('Senha (mínimo 8 caracteres): ');
if (strlen($password) < 8) {
    fail('A senha precisa ter pelo menos 8 caracteres.');
}
if (askHidden('Repita a senha: ') !== $password) {
    fail('As senhas não conferem.');
}

$data['users'][] = [
    'id' => 'usr_' . bin2hex(random_bytes(6)),
    'username' => $username,
    'displayName' => $displayName,
    'passwordHash' => password_hash($password, PASSWORD_BCRYPT),
    'role' => $role,
    'active' => true,
    'createdAt' => Dates::stamp(new DateTimeImmutable('now'), $config->timezone),
];
$store->writeJson(Auth::USERS_FILE, $data);
echo "Usuário \"$username\" ($role) criado." . PHP_EOL;
