<?php
declare(strict_types=1);

namespace WinCalend;

/**
 * Interface da agenda, para poder trocar o Google por um cliente falso nos testes.
 * Eventos seguem o formato da Calendar API v3 (arrays associativos).
 */
interface CalendarClient
{
    public const SOURCE = 'win-calend';

    /** Eventos do Win.Calend com start.date entre $from e $to (AAAA-MM-DD, inclusivo). @return list<array> */
    public function listEvents(string $from, string $to): array;

    public function insertEvent(array $resource): array;

    public function updateEvent(string $id, array $resource): array;

    public function deleteEvent(string $id): void;
}
