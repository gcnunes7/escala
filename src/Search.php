<?php
declare(strict_types=1);

namespace WinCalend;

use Closure;
use InvalidArgumentException;

/**
 * Pesquisa de escalas com filtros combináveis (todos opcionais):
 * tipo de evento ou evento, função, período e descrição (contém, mínimo 3 letras, sem diferenciar acento).
 */
final class Search
{
    public const MIN_QUERY = 3;
    public const DEFAULT_DAYS = 365;
    public const MAX_RESULTS = 200;

    /** @param Closure():\DateTimeImmutable $now */
    public function __construct(
        private Escala $escala,
        private Catalog $catalog,
        private Roles $roles,
        private string $tz,
        private int $maxQueryDays,
        private Closure $now,
    ) {
    }

    /** Listas para os seletores da tela. */
    public function options(): array
    {
        $groups = [];
        foreach (Catalog::TYPES as $type) {
            $events = [];
            foreach ($this->catalog->grouped() as $g) {
                if ($g['type'] === $type) {
                    $events = array_map(static fn ($e) => ['id' => $e['id'], 'name' => $e['name']], $g['events']);
                }
            }
            $groups[] = ['type' => $type, 'events' => $events];
        }
        return [
            'eventGroups' => $groups,
            'roles' => array_map(static fn ($r) => $r['name'], $this->roles->all()),
            'defaultFrom' => Dates::today(($this->now)(), $this->tz),
            'defaultDays' => min(self::DEFAULT_DAYS, $this->maxQueryDays),
            'minQuery' => self::MIN_QUERY,
        ];
    }

    private static function str(array $f, string $key): string
    {
        return isset($f[$key]) && is_string($f[$key]) ? Text::clean(substr($f[$key], 0, 300)) : '';
    }

    private static function isoDate(string $v): ?string
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            return null;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $v));
        return checkdate($m, $d, $y) ? $v : null;
    }

    /**
     * @param array{event?:string,role?:string,from?:string,to?:string,q?:string} $f
     *   event: "" | "type:Regular" | "evt:<id>"
     * @throws InvalidArgumentException com mensagem para a pessoa
     */
    public function run(array $f): array
    {
        $event = self::str($f, 'event');
        $role = self::str($f, 'role');
        $q = self::str($f, 'q');
        $fromIn = self::str($f, 'from');
        $toIn = self::str($f, 'to');

        $type = null;
        $eventId = null;
        if ($event !== '') {
            if (str_starts_with($event, 'type:') && in_array(substr($event, 5), Catalog::TYPES, true)) {
                $type = substr($event, 5);
            } elseif (str_starts_with($event, 'evt:') && $this->catalog->get(substr($event, 4))) {
                $eventId = substr($event, 4);
            } else {
                throw new InvalidArgumentException('Escolha um tipo de evento da lista.');
            }
        }
        if ($q !== '' && Text::length($q) < self::MIN_QUERY) {
            throw new InvalidArgumentException('Digite pelo menos ' . self::MIN_QUERY . ' letras na descrição.');
        }
        $from = $fromIn === '' ? null : self::isoDate($fromIn);
        $to = $toIn === '' ? null : self::isoDate($toIn);
        if (($fromIn !== '' && $from === null) || ($toIn !== '' && $to === null)) {
            throw new InvalidArgumentException('Data inválida no período.');
        }
        $days = min(self::DEFAULT_DAYS, $this->maxQueryDays);
        if ($from === null && $to === null) {
            $from = Dates::today(($this->now)(), $this->tz);
            $to = Dates::addDays($from, $days);
        } elseif ($from === null) {
            $from = Dates::addDays($to, -$days);
        } elseif ($to === null) {
            $to = Dates::addDays($from, $days);
        }
        if ($to < $from) {
            throw new InvalidArgumentException('A data final precisa ser igual ou depois da inicial.');
        }
        if (Dates::daysBetween($from, $to) > $this->maxQueryDays) {
            throw new InvalidArgumentException("O período pode ter no máximo {$this->maxQueryDays} dias.");
        }

        $nq = Text::normalize($q);
        $nrole = Text::normalize($role);
        $results = [];
        $total = 0;
        foreach ($this->escala->listRange($from, $to) as $e) {
            if ($e['broken']) {
                continue;
            }
            $data = $e['data'];
            if ($eventId !== null && $e['catalogEventId'] !== $eventId) {
                continue;
            }
            if ($type !== null && ($data['eventType'] ?? null) !== $type) {
                continue;
            }
            $lines = [];
            foreach ($data['assignees'] as $name) {
                $r = Escala::roleFor($data, $name);
                if ($role !== '' && Text::normalize((string) $r) !== $nrole) {
                    continue;
                }
                if ($q !== '' && !str_contains(Text::normalize($name), $nq)) {
                    continue;
                }
                $lines[] = ['name' => $name, 'role' => $r, 'note' => Escala::noteFor($data, $name)];
            }
            if (!$lines) {
                continue;
            }
            $total++;
            if (count($results) < self::MAX_RESULTS) {
                $results[] = [
                    'id' => $e['googleEventId'],
                    'date' => $e['date'],
                    'dateBr' => Dates::formatBr($e['date']),
                    'weekday' => Dates::weekday($e['date']),
                    'eventName' => $data['eventName'],
                    'eventType' => $data['eventType'] ?? null,
                    'lines' => $lines,
                    'all' => count($lines) === count($data['assignees']),
                ];
            }
        }
        return [
            'from' => $from, 'to' => $to,
            'fromBr' => Dates::formatBr($from), 'toBr' => Dates::formatBr($to),
            'count' => $total, 'truncated' => $total > count($results),
            'results' => $results,
        ];
    }
}
