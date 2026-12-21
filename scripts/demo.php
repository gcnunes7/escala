<?php
declare(strict_types=1);

// Modo demonstração: sobe o Win.Calend no servidor embutido do PHP com uma agenda falsa
// e o usuário "demo" (senha "demo1234"), sem precisar do Google.
//   php scripts/demo.php            (porta 8000)
//   php scripts/demo.php 8080

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__);
$port = (int) ($argv[1] ?? 8000);
$dataDir = sys_get_temp_dir() . '/win-calend-demo-' . bin2hex(random_bytes(4));
mkdir($dataDir, 0700, true);
file_put_contents($dataDir . '/users.json', json_encode(['users' => [[
    'id' => 'usr_demo',
    'username' => 'demo',
    'displayName' => 'Demo',
    'passwordHash' => password_hash('demo1234', PASSWORD_BCRYPT),
    'role' => 'admin',
    'active' => true,
    'createdAt' => date('c'),
]]]));

echo "Win.Calend (demonstração) em http://localhost:$port" . PHP_EOL;
echo 'Usuário: demo  Senha: demo1234  (agenda falsa; nada vai para o Google)' . PHP_EOL;

// Variáveis passadas por putenv para funcionar também no Windows (PowerShell/CMD).
putenv('WINCALEND_DEMO=1');
putenv('DATA_DIR=' . $dataDir);
$cmd = sprintf(
    '%s -S 127.0.0.1:%d -t %s',
    escapeshellarg(PHP_BINARY),
    $port,
    escapeshellarg($root . '/public')
);
passthru($cmd);
