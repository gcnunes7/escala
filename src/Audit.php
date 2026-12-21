<?php
declare(strict_types=1);

namespace WinCalend;

use Closure;

/** Auditoria append-only em data/auditoria.jsonl. */
final class Audit
{
    public const FILE = 'auditoria.jsonl';

    /** @param Closure():\DateTimeImmutable $now */
    public function __construct(private Store $store, private string $tz, private Closure $now)
    {
    }

    /** @param array<string,mixed> $e */
    public function log(array $e): array
    {
        $line = [
            'at' => Dates::stamp(($this->now)(), $this->tz),
            'userId' => $e['userId'] ?? null,
            'username' => $e['username'] ?? null,
            'action' => $e['action'],
            'date' => $e['date'] ?? null,
            'catalogEventId' => $e['catalogEventId'] ?? null,
            'eventName' => $e['eventName'] ?? null,
            'googleEventId' => $e['googleEventId'] ?? null,
            'before' => $e['before'] ?? null,
            'after' => $e['after'] ?? null,
            'reason' => $e['reason'] ?? null,
            'observation' => $e['observation'] ?? null,
        ];
        foreach ($e['extra'] ?? [] as $k => $v) {
            $line[$k] = $v;
        }
        $this->store->appendLine(self::FILE, $line);
        return $line;
    }

    /** @return list<array<string,mixed>> */
    public function all(): array
    {
        return $this->store->readLines(self::FILE);
    }
}
