<?php
declare(strict_types=1);

namespace WinCalend;

use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Regras das escalas: formato do evento na agenda, bloco [ESCALA_DATA], histórico
 * append-only, conflito, trava por data + evento e auditoria.
 */
final class Escala
{
    private const BLOCK_START = '[ESCALA_DATA]';
    private const BLOCK_END = '[/ESCALA_DATA]';

    /** @param Closure():\DateTimeImmutable $now */
    public function __construct(
        private CalendarClient $calendar,
        private Audit $audit,
        private Store $store,
        private string $tz,
        private Closure $now,
    ) {
    }

    // ---------- formato ----------

    private static function historyLine(array $h): string
    {
        $when = Dates::shortStamp($h['at']);
        $who = $h['byName'] ?? $h['by'];
        $obs = !empty($h['observation']) ? " Observação: {$h['observation']}" : '';
        $before = implode(', ', $h['before'] ?? []);
        $after = implode(', ', $h['after'] ?? []);
        return match ($h['action']) {
            'CREATE' => "- $when — inserido por $who: $after.$obs",
            'ADD' => "- $when — adição por $who: de $before para $after.$obs",
            'REPLACE' => "- $when — troca por $who: de $before para $after. Motivo: {$h['reason']}.$obs",
            'REMOVE' => "- $when — remoção por $who: de $before para $after. Motivo: {$h['reason']}.",
            default => "- $when — {$h['action']} por $who.",
        };
    }

    public static function renderDescription(array $data): string
    {
        $lines = [
            'Escala gerenciada pelo Win.Calend.',
            "Evento: {$data['eventName']} ({$data['eventType']})",
            'Responsável(is):',
        ];
        foreach (self::assigneeLines($data) as $l) {
            $lines[] = "- $l";
        }
        if ($data['observations']) {
            $lines[] = 'Observações: ' . implode(' / ', $data['observations']);
        }
        $lines[] = '';
        $lines[] = 'Histórico de alterações:';
        foreach ($data['history'] as $h) {
            $lines[] = self::historyLine($h);
        }
        $lines[] = '';
        $lines[] = self::BLOCK_START;
        $lines[] = Text::json($data);
        $lines[] = self::BLOCK_END;
        return implode("\n", $lines);
    }

    /** Observação de uma pessoa/time (ou null). */
    public static function noteFor(array $data, string $name): ?string
    {
        foreach ($data['notes'] ?? [] as $n) {
            if (Text::normalize($n['assignee'] ?? '') === Text::normalize($name)) {
                return $n['text'];
            }
        }
        return null;
    }

    /** Uma linha por pessoa/time, já com a observação dela: "Maria — chegar cedo". @return list<string> */
    public static function assigneeLines(array $data): array
    {
        $out = [];
        foreach ($data['assignees'] as $a) {
            $note = self::noteFor($data, $a);
            $out[] = $note ? "$a — $note" : $a;
        }
        return $out;
    }

    /** Mantém só as observações de quem ainda está na escala e acrescenta a de $name. */
    private static function notesFor(array $data, array $assignees, ?string $name = null, ?string $text = null): array
    {
        $notes = [];
        foreach ($data['notes'] ?? [] as $n) {
            if (Text::includesName($assignees, $n['assignee']) && ($name === null || Text::normalize($n['assignee']) !== Text::normalize($name))) {
                $notes[] = $n;
            }
        }
        if ($name !== null && $text) {
            $notes[] = ['assignee' => $name, 'text' => $text];
        }
        return $notes;
    }

    /** Lê o bloco [ESCALA_DATA]; null se ausente ou ilegível. */
    public static function parseBlock(?string $description): ?array
    {
        if (!$description) {
            return null;
        }
        $try = static function (string $text): ?array {
            $start = strpos($text, self::BLOCK_START);
            if ($start === false) {
                return null;
            }
            $end = strpos($text, self::BLOCK_END, $start + 1);
            if ($end === false) {
                return null;
            }
            $json = trim(substr($text, $start + strlen(self::BLOCK_START), $end - $start - strlen(self::BLOCK_START)));
            $data = json_decode($json, true);
            $ok = is_array($data)
                && is_string($data['catalogEventId'] ?? null)
                && is_string($data['eventName'] ?? null)
                && is_array($data['assignees'] ?? null)
                && is_array($data['observations'] ?? null)
                && is_array($data['history'] ?? null);
            if (!$ok) {
                return null;
            }
            $data['notes'] = is_array($data['notes'] ?? null) ? array_values($data['notes']) : [];
            return $data;
        };
        // Se alguém abriu no Google Agenda, a descrição pode ter virado HTML.
        $decoded = html_entity_decode(strip_tags((string) preg_replace('#<br\s*/?>#i', "\n", $description)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return $try($description) ?? $try($decoded);
    }

    /** Converte o evento do Google no formato interno; null se não for do Win.Calend. */
    public static function parseEvent(array $ev): ?array
    {
        $priv = $ev['extendedProperties']['private'] ?? [];
        if (($priv['source'] ?? null) !== CalendarClient::SOURCE) {
            return null;
        }
        $data = self::parseBlock($ev['description'] ?? null);
        return [
            'googleEventId' => $ev['id'],
            'date' => $ev['start']['date'] ?? null,
            'summary' => $ev['summary'] ?? '',
            'catalogEventId' => $data['catalogEventId'] ?? ($priv['catalogEventId'] ?? null),
            'broken' => $data === null,
            'data' => $data,
        ];
    }

    public static function buildResource(string $date, array $data): array
    {
        return [
            'summary' => $data['eventName'] . ' — ' . implode(', ', $data['assignees']),
            'description' => self::renderDescription($data),
            'start' => ['date' => $date],
            'end' => ['date' => Dates::addDays($date, 1)],
            'transparency' => 'transparent',
            'extendedProperties' => ['private' => [
                'source' => CalendarClient::SOURCE,
                'catalogEventId' => $data['catalogEventId'],
                'eventType' => $data['eventType'],
            ]],
        ];
    }

    // ---------- leitura ----------

    private static function name(array $e): string
    {
        return $e['data']['eventName'] ?? $e['summary'];
    }

    /** @return list<array> ordenado por data e nome do evento */
    public function listRange(string $from, string $to): array
    {
        $list = array_values(array_filter(array_map([self::class, 'parseEvent'], $this->calendar->listEvents($from, $to))));
        usort($list, static fn ($a, $b) => $a['date'] === $b['date']
            ? strcmp(Text::normalize(self::name($a)), Text::normalize(self::name($b)))
            : strcmp($a['date'], $b['date']));
        return $list;
    }

    public function listDay(string $date): array
    {
        return $this->listRange($date, $date);
    }

    public function findExisting(string $date, string $catalogEventId): ?array
    {
        foreach ($this->listRange($date, $date) as $e) {
            if ($e['catalogEventId'] === $catalogEventId) {
                return $e;
            }
        }
        return null;
    }

    // ---------- escrita ----------

    private function stamp(): string
    {
        return Dates::stamp(($this->now)(), $this->tz);
    }

    private function writeAudit(array $entry): void
    {
        try {
            $this->audit->log($entry);
        } catch (Throwable $e) {
            throw new AuditException('Não foi possível registrar a auditoria.', 0, $e);
        }
    }

    private static function auditBase(array $user, string $date, array $data, string $googleEventId): array
    {
        return [
            'userId' => $user['id'],
            'username' => $user['username'],
            'date' => $date,
            'catalogEventId' => $data['catalogEventId'],
            'eventName' => $data['eventName'],
            'googleEventId' => $googleEventId,
        ];
    }

    private function lock(string $date, string $catalogEventId, callable $fn): mixed
    {
        return $this->store->withLock("$date|$catalogEventId", $fn);
    }

    private function entry(array $user, string $action, array $fields): array
    {
        return ['at' => $this->stamp(), 'action' => $action, 'by' => $user['username'], 'byName' => $user['displayName']] + $fields;
    }

    /** Nova escala sem conflito. */
    public function create(string $date, array $catalogEvent, string $name, ?string $observation, array $user): array
    {
        return $this->lock($date, $catalogEvent['id'], function () use ($date, $catalogEvent, $name, $observation, $user) {
            $existing = $this->findExisting($date, $catalogEvent['id']);
            if ($existing) {
                throw new ConflictException($existing);
            }
            $data = [
                'version' => 1,
                'catalogEventId' => $catalogEvent['id'],
                'eventName' => $catalogEvent['name'],
                'eventType' => $catalogEvent['type'],
                'assignees' => [$name],
                'observations' => [],
                'notes' => $observation ? [['assignee' => $name, 'text' => $observation]] : [],
                'history' => [$this->entry($user, 'CREATE', ['after' => [$name]] + ($observation ? ['observation' => $observation] : []))],
            ];
            $created = $this->calendar->insertEvent(self::buildResource($date, $data));
            $this->writeAudit(self::auditBase($user, $date, $data, $created['id']) + [
                'action' => 'CREATE_EVENT', 'before' => [], 'after' => [$name], 'observation' => $observation,
            ]);
            return ['googleEventId' => $created['id'], 'before' => [], 'after' => [$name], 'data' => $data];
        });
    }

    /** Relê o evento e garante que ninguém mexeu nele desde que o usuário viu. */
    private function loadExpected(string $date, string $catalogEventId, array $expected): array
    {
        $current = $this->findExisting($date, $catalogEventId);
        if (!$current) {
            throw new ConflictException(null);
        }
        if ($current['broken']) {
            throw new BrokenEventException('Esta escala não pode ser alterada pelo Win.Calend.');
        }
        if (!Text::sameNames($current['data']['assignees'], $expected)) {
            throw new ConflictException($current);
        }
        return $current;
    }

    private static function nextData(array $current, array $assignees, array $entry, ?string $name = null, ?string $observation = null): array
    {
        $data = $current['data'];
        $data['assignees'] = array_values($assignees);
        $data['notes'] = self::notesFor($current['data'], $assignees, $name, $observation);
        $data['history'][] = $entry; // o histórico só cresce
        return $data;
    }

    /** Adiciona pessoa/time a uma escala existente. */
    public function add(string $date, string $catalogEventId, array $expected, string $name, ?string $observation, array $user): array
    {
        return $this->lock($date, $catalogEventId, function () use ($date, $catalogEventId, $expected, $name, $observation, $user) {
            $current = $this->loadExpected($date, $catalogEventId, $expected);
            $before = $current['data']['assignees'];
            if (Text::includesName($before, $name)) {
                throw new ConflictException($current);
            }
            $after = [...$before, $name];
            $data = self::nextData($current, $after, $this->entry($user, 'ADD', ['before' => $before, 'after' => $after]
                + ($observation ? ['observation' => $observation] : [])), $name, $observation);
            $this->calendar->updateEvent($current['googleEventId'], self::buildResource($date, $data));
            $this->writeAudit(self::auditBase($user, $date, $data, $current['googleEventId']) + [
                'action' => 'ADD_ASSIGNEE', 'before' => $before, 'after' => $after, 'observation' => $observation,
            ]);
            return ['googleEventId' => $current['googleEventId'], 'before' => $before, 'after' => $after, 'data' => $data];
        });
    }

    /** Troca: tira $out e coloca $name. Motivo obrigatório. */
    public function replace(string $date, string $catalogEventId, array $expected, array $out, string $name, string $reason, ?string $observation, array $user): array
    {
        if ($reason === '') {
            throw new InvalidArgumentException('Motivo obrigatório na troca.');
        }
        return $this->lock($date, $catalogEventId, function () use ($date, $catalogEventId, $expected, $out, $name, $reason, $observation, $user) {
            $current = $this->loadExpected($date, $catalogEventId, $expected);
            $before = $current['data']['assignees'];
            $after = [];
            $inserted = false;
            foreach ($before as $person) {
                if (Text::includesName($out, $person)) {
                    if (!$inserted) {
                        $after[] = $name;
                        $inserted = true;
                    }
                } elseif (Text::normalize($person) !== Text::normalize($name)) {
                    $after[] = $person;
                }
            }
            if (!$inserted) {
                $after[] = $name;
            }
            $data = self::nextData($current, $after, $this->entry($user, 'REPLACE', ['before' => $before, 'after' => $after, 'reason' => $reason]
                + ($observation ? ['observation' => $observation] : [])), $name, $observation);
            $this->calendar->updateEvent($current['googleEventId'], self::buildResource($date, $data));
            $this->writeAudit(self::auditBase($user, $date, $data, $current['googleEventId']) + [
                'action' => 'REPLACE_ASSIGNEE', 'before' => $before, 'after' => $after, 'reason' => $reason, 'observation' => $observation,
            ]);
            return ['googleEventId' => $current['googleEventId'], 'before' => $before, 'after' => $after, 'data' => $data];
        });
    }

    /** Remove uma pessoa/time de uma escala com mais de um responsável. */
    public function removeAssignee(string $date, string $catalogEventId, array $expected, string $name, string $reason, array $user): array
    {
        if ($reason === '') {
            throw new InvalidArgumentException('Motivo obrigatório na exclusão.');
        }
        return $this->lock($date, $catalogEventId, function () use ($date, $catalogEventId, $expected, $name, $reason, $user) {
            $current = $this->loadExpected($date, $catalogEventId, $expected);
            $before = $current['data']['assignees'];
            $after = array_values(array_filter($before, static fn ($p) => Text::normalize($p) !== Text::normalize($name)));
            if (count($after) === count($before) || !$after) {
                throw new ConflictException($current);
            }
            $data = self::nextData($current, $after, $this->entry($user, 'REMOVE', ['before' => $before, 'after' => $after, 'reason' => $reason]));
            $this->calendar->updateEvent($current['googleEventId'], self::buildResource($date, $data));
            $this->writeAudit(self::auditBase($user, $date, $data, $current['googleEventId']) + [
                'action' => 'REMOVE_ASSIGNEE', 'before' => $before, 'after' => $after, 'reason' => $reason,
            ]);
            return ['googleEventId' => $current['googleEventId'], 'before' => $before, 'after' => $after, 'data' => $data];
        });
    }

    /** Exclui a escala inteira; a auditoria guarda a foto completa do que foi removido. */
    public function delete(string $date, string $catalogEventId, array $expected, string $reason, array $user): array
    {
        if ($reason === '') {
            throw new InvalidArgumentException('Motivo obrigatório na exclusão.');
        }
        return $this->lock($date, $catalogEventId, function () use ($date, $catalogEventId, $expected, $reason, $user) {
            $current = $this->loadExpected($date, $catalogEventId, $expected);
            $before = $current['data']['assignees'];
            $this->calendar->deleteEvent($current['googleEventId']);
            $this->writeAudit(self::auditBase($user, $date, $current['data'], $current['googleEventId']) + [
                'action' => 'DELETE_EVENT', 'before' => $before, 'after' => [], 'reason' => $reason,
                'extra' => ['snapshot' => ['summary' => $current['summary'], 'data' => $current['data']]],
            ]);
            return ['googleEventId' => $current['googleEventId'], 'before' => $before, 'after' => [], 'data' => $current['data']];
        });
    }
}
