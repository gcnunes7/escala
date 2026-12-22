<?php
declare(strict_types=1);

namespace WinCalend;

use Closure;

/**
 * Lembretes de cada pessoa: as escalas (eventos do Google) que ela quer acompanhar.
 * Guarda só o id do evento; os dados vêm sempre da agenda, então edições e trocas aparecem na hora.
 * Arquivo: data/lembretes.json  { "<userId>": [ {"id": "<googleEventId>", "addedAt": "..."} ] }
 */
final class Reminders
{
    private const FILE = 'lembretes.json';
    public const MAX_PER_USER = 500;

    /** @param Closure():\DateTimeImmutable $now */
    public function __construct(
        private Store $store,
        private Escala $escala,
        private string $tz,
        private int $maxQueryDays,
        private Closure $now,
    ) {
    }

    /** @return list<string> ids marcados pela pessoa */
    public function ids(string $userId): array
    {
        $all = $this->store->readJson(self::FILE, []);
        return array_values(array_map(static fn ($r) => (string) $r['id'], $all[$userId] ?? []));
    }

    /**
     * Liga ou desliga lembretes de vários eventos de uma vez.
     * @param list<string> $ids
     * @return int quantos lembretes a pessoa tem depois
     */
    public function set(string $userId, array $ids, bool $on): int
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids), static fn ($i) => $i !== '' && strlen($i) <= 200)));
        return $this->store->withLock('reminders', function () use ($userId, $ids, $on) {
            $all = $this->store->readJson(self::FILE, []);
            $mine = $all[$userId] ?? [];
            $have = array_column($mine, 'id');
            if ($on) {
                $stamp = Dates::stamp(($this->now)(), $this->tz);
                foreach ($ids as $id) {
                    if (!in_array($id, $have, true) && count($mine) < self::MAX_PER_USER) {
                        $mine[] = ['id' => $id, 'addedAt' => $stamp];
                        $have[] = $id;
                    }
                }
            } else {
                $mine = array_values(array_filter($mine, static fn ($r) => !in_array($r['id'], $ids, true)));
            }
            $all[$userId] = $mine;
            if (!$mine) {
                unset($all[$userId]);
            }
            $this->store->writeJson(self::FILE, $all ?: new \stdClass());
            return count($mine);
        });
    }

    /** Segunda e domingo da semana de hoje. @return array{0:string,1:string} */
    public function week(): array
    {
        $today = Dates::today(($this->now)(), $this->tz);
        $dow = (int) (new \DateTimeImmutable($today))->format('N'); // 1 = segunda
        $monday = Dates::addDays($today, 1 - $dow);
        return [$monday, Dates::addDays($monday, 6)];
    }

    /**
     * Lembretes com os dados atuais da agenda, da segunda desta semana em diante.
     * Escalas excluídas (ou que já passaram) saem da lista sozinhas.
     */
    public function list(string $userId): array
    {
        [$monday, $sunday] = $this->week();
        $ids = $this->ids($userId);
        $items = [];
        if ($ids) {
            $to = Dates::addDays($monday, $this->maxQueryDays);
            foreach ($this->escala->listRange($monday, $to) as $e) {
                if ($e['broken'] || !in_array($e['googleEventId'], $ids, true)) {
                    continue;
                }
                $data = $e['data'];
                $lines = [];
                foreach ($data['assignees'] as $name) {
                    $lines[] = ['name' => $name, 'role' => Escala::roleFor($data, $name), 'note' => Escala::noteFor($data, $name)];
                }
                $items[] = [
                    'id' => $e['googleEventId'],
                    'date' => $e['date'],
                    'dateBr' => Dates::formatBr($e['date']),
                    'weekday' => Dates::weekday($e['date']),
                    'eventName' => $data['eventName'],
                    'eventType' => $data['eventType'] ?? null,
                    'lines' => $lines,
                    'thisWeek' => $e['date'] >= $monday && $e['date'] <= $sunday,
                ];
            }
            // Some com o que não existe mais na agenda (ou já passou).
            $found = array_column($items, 'id');
            $gone = array_values(array_diff($ids, $found));
            if ($gone) {
                $this->set($userId, $gone, false);
            }
        }
        $week = array_values(array_filter($items, static fn ($i) => $i['thisWeek']));
        return [
            'weekStart' => $monday, 'weekEnd' => $sunday,
            'weekStartBr' => Dates::formatBr($monday), 'weekEndBr' => Dates::formatBr($sunday),
            'dot' => $week ? 'red' : ($items ? 'green' : null),
            'weekCount' => count($week),
            'total' => count($items),
            'week' => $week,
            'all' => $items,
        ];
    }
}
