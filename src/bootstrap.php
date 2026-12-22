<?php
declare(strict_types=1);

// Carrega as classes do Win.Calend (sem Composer).

spl_autoload_register(static function (string $class): void {
    $prefix = 'WinCalend\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (!is_file($file)) {
        throw new \RuntimeException('Arquivo ' . 'src/' . basename($file) . ' não encontrado. Rode "git status" e "git pull" na pasta do Win.Calend.');
    }
    require $file;
    if (!class_exists($class, false) && !interface_exists($class, false)) {
        throw new \RuntimeException('O arquivo src/' . basename($file) . ' está incompleto ou vazio (' . filesize($file)
            . ' bytes). Restaure com "git checkout -- src" e confira se a pasta não está sendo sincronizada pelo OneDrive.');
    }
});
