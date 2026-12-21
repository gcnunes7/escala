<?php
declare(strict_types=1);

namespace WinCalend;

use RuntimeException;

/** Leitura/escrita dos arquivos em data/. Escrita atômica: arquivo temporário + rename. */
final class Store
{
    public function __construct(public readonly string $dataDir)
    {
        if (!is_dir($dataDir) && !@mkdir($dataDir, 0700, true) && !is_dir($dataDir)) {
            throw new RuntimeException('Não foi possível criar a pasta de dados.');
        }
    }

    public function path(string $name): string
    {
        return $this->dataDir . '/' . $name;
    }

    public function readJson(string $name, mixed $fallback): mixed
    {
        $file = $this->path($name);
        if (!is_file($file)) {
            return $fallback;
        }
        $raw = file_get_contents($file);
        if ($raw === false) {
            throw new RuntimeException("Falha ao ler $name.");
        }
        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }

    public function writeJson(string $name, mixed $value): void
    {
        $target = $this->path($name);
        $tmp = $target . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $data = Text::json($value, true) . "\n";
        if (file_put_contents($tmp, $data, LOCK_EX) !== strlen($data)) {
            @unlink($tmp);
            throw new RuntimeException("Falha ao gravar $name.");
        }
        @chmod($tmp, 0600);
        if (!rename($tmp, $target)) {
            @unlink($tmp);
            throw new RuntimeException("Falha ao gravar $name.");
        }
    }

    /** Somente acréscimo (JSONL). */
    public function appendLine(string $name, mixed $value): void
    {
        $line = Text::json($value) . "\n";
        $file = $this->path($name);
        $isNew = !is_file($file);
        if (file_put_contents($file, $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
            throw new RuntimeException("Falha ao gravar $name.");
        }
        if ($isNew) {
            @chmod($file, 0600);
        }
    }

    /** @return list<array<string,mixed>> */
    public function readLines(string $name): array
    {
        $file = $this->path($name);
        if (!is_file($file)) {
            return [];
        }
        $out = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) {
            $out[] = json_decode($l, true, 512, JSON_THROW_ON_ERROR);
        }
        return $out;
    }

    /**
     * Executa $fn com uma trava exclusiva de arquivo (vale entre requisições PHP simultâneas).
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public function withLock(string $key, callable $fn): mixed
    {
        $dir = $this->path('locks');
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $h = fopen($dir . '/' . sha1($key) . '.lock', 'c');
        if ($h === false) {
            throw new RuntimeException('Não foi possível criar a trava.');
        }
        try {
            flock($h, LOCK_EX);
            return $fn();
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }
}
