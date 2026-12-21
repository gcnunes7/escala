<?php
declare(strict_types=1);

namespace WinCalend;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Datas de escala são datas de calendário (AAAA-MM-DD), sem hora.
 * O fuso só importa para saber "hoje" e para carimbar histórico/auditoria.
 */
final class Dates
{
    public const WEEKDAYS = ['domingo', 'segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado'];

    private static function isReal(int $y, int $m, int $d): bool
    {
        return $y >= 1900 && $y <= 2200 && checkdate($m, $d, $y);
    }

    private static function iso(int $y, int $m, int $d): string
    {
        return sprintf('%04d-%02d-%02d', $y, $m, $d);
    }

    /**
     * Aceita DD/MM/AAAA, DD/MM (ano atual) ou só dígitos (DDMMAAAA / DDMM).
     * @return array{ok:bool,date?:string,assumedYear?:bool}
     */
    public static function parseDate(?string $text, DateTimeImmutable $now, string $tz): array
    {
        $raw = trim((string) $text);
        if (!preg_match('#^(\d{1,2})[/.-](\d{1,2})(?:[/.-](\d{4}))?$#', $raw, $m)
            && !preg_match('#^(\d{2})(\d{2})(\d{4})?$#', $raw, $m)) {
            return ['ok' => false];
        }
        $assumed = !isset($m[3]) || $m[3] === '';
        $y = $assumed ? (int) $now->setTimezone(new DateTimeZone($tz))->format('Y') : (int) $m[3];
        $d = (int) $m[1];
        $mo = (int) $m[2];
        if (!self::isReal($y, $mo, $d)) {
            return ['ok' => false];
        }
        return ['ok' => true, 'date' => self::iso($y, $mo, $d), 'assumedYear' => $assumed];
    }

    /** Aceita MM/AAAA. @return array{ok:bool,start?:string,end?:string} */
    public static function parseMonth(?string $text): array
    {
        $raw = trim((string) $text);
        if (!preg_match('#^(\d{1,2})[/.-](\d{4})$#', $raw, $m) && !preg_match('#^(\d{2})(\d{4})$#', $raw, $m)) {
            return ['ok' => false];
        }
        $mo = (int) $m[1];
        $y = (int) $m[2];
        if (!self::isReal($y, $mo, 1)) {
            return ['ok' => false];
        }
        $last = (int) self::utc(self::iso($y, $mo, 1))->format('t');
        return ['ok' => true, 'start' => self::iso($y, $mo, 1), 'end' => self::iso($y, $mo, $last)];
    }

    private static function utc(string $iso): DateTimeImmutable
    {
        return new DateTimeImmutable($iso . 'T00:00:00', new DateTimeZone('UTC'));
    }

    public static function formatBr(string $iso): string
    {
        [$y, $m, $d] = explode('-', $iso);
        return "$d/$m/$y";
    }

    public static function weekday(string $iso): string
    {
        return self::WEEKDAYS[(int) self::utc($iso)->format('w')];
    }

    public static function label(string $iso): string
    {
        return self::formatBr($iso) . ' (' . self::weekday($iso) . ')';
    }

    public static function addDays(string $iso, int $days): string
    {
        return self::utc($iso)->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
    }

    public static function daysBetween(string $a, string $b): int
    {
        return (int) round((self::utc($b)->getTimestamp() - self::utc($a)->getTimestamp()) / 86400);
    }

    public static function today(DateTimeImmutable $now, string $tz): string
    {
        return $now->setTimezone(new DateTimeZone($tz))->format('Y-m-d');
    }

    /** Carimbo ISO com deslocamento do fuso, ex.: 2026-12-21T14:30:00-03:00 */
    public static function stamp(DateTimeImmutable $now, string $tz): string
    {
        return $now->setTimezone(new DateTimeZone($tz))->format('Y-m-d\TH:i:sP');
    }

    /** "2026-12-21T14:30:00-03:00" -> "2026-12-21 14:30" */
    public static function shortStamp(string $stamp): string
    {
        return str_replace('T', ' ', substr($stamp, 0, 16));
    }
}

