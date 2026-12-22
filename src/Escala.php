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

    /** Função de uma pessoa/time (ou null). */
    public static function roleFor(array $data, string $name): ?string
    {
        foreach ($data['roles'] ?? [] as $r) {
            if (Text::normalize($r['assignee'] ?? '') === Text::normalize($name)) {
                return $r['role'];
            }
        }
        return null;
    }

    /** "Vocal: Maria — chegar cedo" */
    public static function formatLine(string $name, ?string $role, ?string $note): string
    {
        $line = $role ? "$role: $name" : $name;
        return $note ? "$line — $note" : $line;
    }

    /** Uma linha por pessoa/time, com a função e a observação dela. @return list<string> */
    public static function assigneeLines(array $data): array
    {
        $out = [];
        foreach ($data['assignees'] as $a) {
            $out[] = self::formatLine($a, self::roleFor($data, $a), self::noteFor($data, $a));
        }
        return $out;
    }

    /** Mantém os pares {assignee, $field} de quem continua e acrescenta os novos (nome => valor). */
    private static function pairsFor(array $existing, array $assignees, array $new, string $field): array
    {
        $out = [];
        foreach ($existing as $n) {
            if (Text::includesName($assignees, $n['assignee']) && !Text::includesName(array_map('strval', array_keys($new)), $n['assignee'])) {
                $out[] = $n;
            }
        }
        foreach ($new as $name => $value) {
            if ($value !== null && $value !== '') {
                $out[] = ['assignee' => (string) $name, $field => $value];
            }
        }
        return $out;
    }

    /**
     * Mantém só as observações de quem continua na escala e acrescenta as novas.
     * @param array<string,string> $new nome => observação
     */
    private static function notesFor(array $data, array $assignees, array $new = []): array
    {
        $notes = [];
        foreach ($data['notes'] ?? [] as $n) {
            if (Text::includesName($assignees, $n['assignee']) && !Text::includesName(array_keys($new), $n['assignee'])) {
                $notes[] = $n;
            }
        }
        foreach ($new as $name => $text) {
            if ($text !== null && $text !== '') {
                $notes[] = ['assignee' => (string) $name, 'text' => $text];
            }
        }
        return $notes;
    }

    /** Observações novas em texto único, para histórico e auditoria. @param array<string,string> $notes */
    private static function obsSummary(array $names, array $notes): ?string
    {
        $notes = array_filter($notes, static fn ($t) => $t !== null && $t !== '');
        if (!$notes) {
            return null;
        }
        if (count($names) === 1 && count($notes) === 1) {
            return (string) reset($notes);
        }
        $parts = [];
        foreach ($notes as $n => $t) {
            $parts[] = "$n: $t";
        }
        return implode('; ', $parts);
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
            $data['roles'] = is_array($data['roles'] ?? null) ? array_values($data['roles']) : [];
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

    /**
     * Nova escala sem conflito.
     * @param list<string> $names @param array<string,string> $notes nome => observação
     */
    public function create(string $date, array $catalogEvent, array $names, array $notes, array $user, array $roles = []): array
    {
        return $this->lock($date, $catalogEvent['id'], function () use ($date, $catalogEvent, $names, $notes, $user, $roles) {
            $existing = $this->findExisting($date, $catalogEvent['id']);
            if ($existing) {
                throw new ConflictException($existing);
            }
            $obs = self::obsSummary($names, $notes);
            $data = [
                'version' => 1,
                'catalogEventId' => $catalogEvent['id'],
                'eventName' => $catalogEvent['name'],
                'eventType' => $catalogEvent['type'],
                'assignees' => array_values($names),
                'observations' => [],
                'notes' => self::notesFor([], $names, $notes),
                'roles' => self::pairsFor([], $names, $roles, 'role'),
                'history' => [$this->entry($user, 'CREATE', ['after' => array_values($names)] + ($obs ? ['observation' => $obs] : []))],
            ];
            $created = $this->calendar->insertEvent(self::buildResource($date, $data));
            $this->writeAudit(self::auditBase($user, $date, $data, $created['id']) + [
                'action' => 'CREATE_EVENT', 'before' => [], 'after' => $data['assignees'], 'observation' => $obs,
                'extra' => $roles ? ['roles' => $roles] : [],
            ]);
            return ['googleEventId' => $created['id'], 'before' => [], 'after' => $data['assignees'], 'data' => $data];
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

    private static function nextData(array $current, array $assignees, array $entry, array $newNotes = [], array $newRoles = []): array
    {
        $data = $current['data'];
        $data['assignees'] = array_values($assignees);
        $data['notes'] = self::notesFor($current['data'], $assignees, $newNotes);
        $data['roles'] = self::pairsFor($current['data']['roles'] ?? [], $assignees, $newRoles, 'role');
        $data['history'][] = $entry; // o histórico só cresce
        return $data;
    }

    /** Adiciona uma ou mais pessoas/times a uma escala existente. */
    public function add(string $date, string $catalogEventId, array $expected, array $names, array $notes, array $user, array $roles = []): array
    {
        return $this->lock($date, $catalogEventId, function () use ($date, $catalogEventId, $expected, $names, $notes, $user, $roles) {
            $current = $this->loadExpected($date, $catalogEventId, $expected);
            $before = $current['data']['assignees'];
            foreach ($names as $n) {
                if (Text::includesName($before, $n)) {
                    throw new ConflictException($current);
                }
            }
            $after = [...$before, ...$names];
            $obs = self::obsSummary($names, $notes);
            $data = self::nextData($current, $after, $this->entry($user, 'ADD', ['before' => $before, 'after' => $after]
                + ($obs ? ['observation' => $obs] : [])), $notes, $roles);
            $this->calendar->updateEvent($current['googleEventId'], self::buildResource($date, $data));
            $this->writeAudit(self::auditBase($user, $date, $data, $current['googleEventId']) + [
                'action' => 'ADD_ASSIGNEE', 'before' => $before, 'after' => $after, 'observation' => $obs,
                'extra' => $roles ? ['roles' => $roles] : [],
            ]);
            return ['googleEventId' => $current['googleEventId'], 'before' => $before, 'after' => $after, 'data' => $data];
        });
    }

    /** Lista depois da troca: quem sai dá lugar aos novos, na mesma posição; quem fica continua. */
    public static function replacedList(array $before, array $out, array $names): array
    {
        $after = [];
        $inserted = false;
        foreach ($before as $person) {
            if (Text::includesName($out, $person)) {
                if (!$inserted) {
                    array_push($after, ...$names);
                    $inserted = true;
                }
            } elseif (!Text::includesName($names, $person)) {
                $after[] = $person;
            }
        }
        if (!$inserted) {
            array_push($after, ...$names);
        }
        return $after;
    }

    /** Troca: tira $out e coloca $names. Motivo obrigatório. */
    public function replace(string $date, string $catalogEventId, array $expected, array $out, array $names, string $reason, array $notes, array $user, array $roles = []): array
    {
        if ($reason === '') {
            throw new InvalidArgumentException('Motivo obrigatório na troca.');
        }
        return $this->lock($date, $catalogEventId, function () use ($date, $catalogEventId, $expected, $out, $names, $reason, $notes, $user, $roles) {
            $current = $this->loadExpected($date, $catalogEventId, $expected);
            $before = $current['data']['assignees'];
            $after = self::replacedList($before, $out, $names);
            $obs = self::obsSummary($names, $notes);
            $data = self::nextData($current, $after, $this->entry($user, 'REPLACE', ['before' => $before, 'after' => $after, 'reason' => $reason]
                + ($obs ? ['observation' => $obs] : [])), $notes, $roles);
            $this->calendar->updateEvent($current['googleEventId'], self::buildResource($date, $data));
            $this->writeAudit(self::auditBase($user, $date, $data, $current['googleEventId']) + [
                'action' => 'REPLACE_ASSIGNEE', 'before' => $before, 'after' => $after, 'reason' => $reason, 'observation' => $obs,
                'extra' => $roles ? ['roles' => $roles] : [],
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

    // ---------- edição ----------

    private static function requireReason(string $reason): void
    {
        if ($reason === '') {
            throw new InvalidArgumentException('Motivo obrigatório na edição.');
        }
    }

    /** Corrige o nome de uma pessoa/time; a função e a observação continuam com ela. */
    public function rename(string $date, string $catalogEventId, array $expected, string $oldName, string $newName, string $reason, array $user): array
    {
        self::requireReason($reason);
        return $this->lock($date, $catalogEventId, function () use ($date, $catalogEventId, $expected, $oldName, $newName, $reason, $user) {
            $current = $this->loadExpected($date, $catalogEventId, $expected);
            $before = $current['data']['assignees'];
            if (!Text::includesName($before, $oldName)
                || (Text::normalize($oldName) !== Text::normalize($newName) && Text::includesName($before, $newName))) {
                throw new ConflictException($current);
            }
            $after = array_map(static fn ($p) => Text::normalize($p) === Text::normalize($oldName) ? $newName : $p, $before);
            $note = self::noteFor($current['data'], $oldName);
            $role = self::roleFor($current['data'], $oldName);
            $data = self::nextData($current, $after, $this->entry($user, 'RENAME', ['before' => $before, 'after' => $after, 'reason' => $reason]),
                $note !== null ? [$newName => $note] : [], $role !== null ? [$newName => $role] : []);
            $this->calendar->updateEvent($current['googleEventId'], self::buildResource($date, $data));
            $this->writeAudit(self::auditBase($user, $date, $data, $current['googleEventId']) + [
                'action' => 'EDIT_NAME', 'before' => $before, 'after' => $after, 'reason' => $reason,
                'extra' => ['from' => $oldName, 'to' => $newName],
            ]);
            return ['googleEventId' => $current['googleEventId'], 'before' => $before, 'after' => $after, 'data' => $data];
        });
    }

    /** Troca a função de uma pessoa/time da escala. */
    public function changeRole(string $date, string $catalogEventId, array $expected, string $name, string $role, string $reason, array $user): array
    {
        self::requireReason($reason);
        return $this->lock($date, $catalogEventId, function () use ($date, $catalogEventId, $expected, $name, $role, $reason, $user) {
            $current = $this->loadExpected($date, $catalogEventId, $expected);
            $before = $current['data']['assignees'];
            if (!Text::includesName($before, $name)) {
                throw new ConflictException($current);
            }
            $canonical = $name;
            foreach ($before as $p) {
                if (Text::normalize($p) === Text::normalize($name)) {
                    $canonical = $p;
                }
            }
            $oldRole = self::roleFor($current['data'], $canonical);
            $data = self::nextData($current, $before, $this->entry($user, 'ROLE', [
                'before' => $before, 'after' => $before, 'reason' => $reason, 'assignee' => $canonical, 'fromRole' => $oldRole, 'toRole' => $role,
            ]), [], [$canonical => $role]);
            $this->calendar->updateEvent($current['googleEventId'], self::buildResource($date, $data));
            $this->writeAudit(self::auditBase($user, $date, $data, $current['googleEventId']) + [
                'action' => 'EDIT_ROLE', 'before' => $before, 'after' => $before, 'reason' => $reason,
                'extra' => ['assignee' => $canonical, 'fromRole' => $oldRole, 'toRole' => $role],
            ]);
            return ['googleEventId' => $current['googleEventId'], 'before' => $before, 'after' => $before, 'data' => $data];
        });
    }

    /**
     * Muda a data e/ou o evento da escala, mantendo pessoas, funções, observações e histórico.
     * Recusa se o destino já tiver escala (aí o caminho é adicionar pessoas lá).
     */
    public function move(string $date, string $catalogEventId, array $expected, string $newDate, ?array $newEvent, string $reason, array $user): array
    {
        self::requireReason($reason);
        $newId = $newEvent['id'] ?? $catalogEventId;
        $keys = ["$date|$catalogEventId", "$newDate|$newId"];
        sort($keys);
        $run = function () use ($date, $catalogEventId, $expected, $newDate, $newEvent, $reason, $user) {
            $current = $this->loadExpected($date, $catalogEventId, $expected);
            $newEvent ??= ['id' => $catalogEventId, 'name' => $current['data']['eventName'], 'type' => $current['data']['eventType']];
            if ($newDate === $date && $newEvent['id'] === $catalogEventId) {
                throw new InvalidArgumentException('Nada mudou.');
            }
            $taken = $this->findExisting($newDate, $newEvent['id']);
            if ($taken) {
                throw new TargetTakenException($taken);
            }
            $before = $current['data']['assignees'];
            $from = ['date' => $date, 'catalogEventId' => $catalogEventId, 'eventName' => $current['data']['eventName']];
            $to = ['date' => $newDate, 'catalogEventId' => $newEvent['id'], 'eventName' => $newEvent['name']];
            $data = self::nextData($current, $before, $this->entry($user, 'MOVE', ['before' => $before, 'after' => $before, 'reason' => $reason, 'from' => $from, 'to' => $to]));
            $data['catalogEventId'] = $newEvent['id'];
            $data['eventName'] = $newEvent['name'];
            $data['eventType'] = $newEvent['type'];
            $this->calendar->updateEvent($current['googleEventId'], self::buildResource($newDate, $data));
            $this->writeAudit(self::auditBase($user, $newDate, $data, $current['googleEventId']) + [
                'action' => 'MOVE_EVENT', 'before' => $before, 'after' => $before, 'reason' => $reason,
                'extra' => ['from' => $from, 'to' => $to],
            ]);
            return ['googleEventId' => $current['googleEventId'], 'before' => $before, 'after' => $before, 'data' => $data];
        };
        return $this->store->withLock($keys[0], fn () => $keys[0] === $keys[1] ? $run() : $this->store->withLock($keys[1], $run));
    }
}
