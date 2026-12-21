<?php
declare(strict_types=1);

namespace WinCalend;

/**
 * Agenda falsa, para testes e para o modo demonstração. Pode guardar os eventos
 * num arquivo (persistência entre requisições) ou só em memória.
 */
final class FakeCalendar implements CalendarClient
{
    /** @var array<string,array> */
    public array $events = [];
    public array $calls = ['list' => 0, 'insert' => 0, 'update' => 0, 'delete' => 0];
    private int $failures = 0;

    public function __construct(private ?string $file = null)
    {
        if ($file && is_file($file)) {
            $this->events = json_decode((string) file_get_contents($file), true) ?: [];
        }
    }

    public function failNext(int $n = 1): void
    {
        $this->failures = $n;
    }

    /** Evento "cru", como se fosse criado à mão no Google. */
    public function seed(array $ev): string
    {
        $id = 'seed' . (count($this->events) + 1);
        $this->events[$id] = ['id' => $id] + $ev;
        $this->save();
        return $id;
    }

    private function maybeFail(): void
    {
        if ($this->failures > 0) {
            $this->failures--;
            throw new CalendarException('Falha simulada do Google.');
        }
    }

    private function save(): void
    {
        if ($this->file) {
            file_put_contents($this->file, Text::json($this->events), LOCK_EX);
        }
    }

    public function listEvents(string $from, string $to): array
    {
        $this->calls['list']++;
        $this->maybeFail();
        if ($this->file && is_file($this->file)) {
            $this->events = json_decode((string) file_get_contents($this->file), true) ?: [];
        }
        return array_values(array_filter($this->events, static fn ($e) =>
            ($e['extendedProperties']['private']['source'] ?? null) === self::SOURCE
            && $e['start']['date'] >= $from && $e['start']['date'] <= $to));
    }

    public function insertEvent(array $resource): array
    {
        $this->calls['insert']++;
        $this->maybeFail();
        $id = 'g' . bin2hex(random_bytes(5));
        $this->events[$id] = ['id' => $id] + $resource;
        $this->save();
        return $this->events[$id];
    }

    public function updateEvent(string $id, array $resource): array
    {
        $this->calls['update']++;
        $this->maybeFail();
        if (!isset($this->events[$id])) {
            throw new CalendarException('Evento não encontrado.');
        }
        $this->events[$id] = ['id' => $id] + $resource;
        $this->save();
        return $this->events[$id];
    }

    public function deleteEvent(string $id): void
    {
        $this->calls['delete']++;
        $this->maybeFail();
        unset($this->events[$id]);
        $this->save();
    }
}
