<?php
declare(strict_types=1);

namespace WinCalend;

/** Utilitários de texto que não dependem de mbstring/intl (comuns em hospedagem compartilhada). */
final class Text
{
    private const ACCENTS = [
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'Á' => 'a', 'À' => 'a', 'Â' => 'a', 'Ã' => 'a', 'Ä' => 'a',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'É' => 'e', 'È' => 'e', 'Ê' => 'e', 'Ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'Í' => 'i', 'Ì' => 'i', 'Î' => 'i', 'Ï' => 'i',
        'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'Ó' => 'o', 'Ò' => 'o', 'Ô' => 'o', 'Õ' => 'o', 'Ö' => 'o',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'Ú' => 'u', 'Ù' => 'u', 'Û' => 'u', 'Ü' => 'u',
        'ç' => 'c', 'Ç' => 'c', 'ñ' => 'n', 'Ñ' => 'n',
    ];

    /** Sem acentos, minúsculas, espaços aparados e simplificados. */
    public static function normalize(?string $text): string
    {
        $t = strtr((string) $text, self::ACCENTS);
        $t = (string) preg_replace('/[\x{0300}-\x{036f}]/u', '', $t);
        return strtolower(self::clean($t));
    }

    public static function clean(?string $text): string
    {
        $t = (string) preg_replace('/\s+/u', ' ', (string) $text);
        return trim($t);
    }

    public static function length(string $text): int
    {
        return (int) preg_match_all('/./us', $text);
    }

    public static function cut(string $text, int $max): string
    {
        preg_match_all('/./us', $text, $m);
        return implode('', array_slice($m[0], 0, $max));
    }

    /** @param list<string> $list ["A","B","C"] -> "A, B e C" */
    public static function joinNames(array $list): string
    {
        if (count($list) <= 1) {
            return implode('', $list);
        }
        $last = array_pop($list);
        return implode(', ', $list) . ' e ' . $last;
    }

    public static function slugify(string $text): string
    {
        $s = trim((string) preg_replace('/[^a-z0-9]+/', '-', self::normalize($text)), '-');
        return $s !== '' ? $s : 'evento';
    }

    /** @param list<string> $list */
    public static function includesName(array $list, string $name): bool
    {
        $n = self::normalize($name);
        foreach ($list as $x) {
            if (self::normalize($x) === $n) {
                return true;
            }
        }
        return false;
    }

    /** @param list<string> $a @param list<string> $b */
    public static function sameNames(array $a, array $b): bool
    {
        if (count($a) !== count($b)) {
            return false;
        }
        $na = array_map([self::class, 'normalize'], $a);
        $nb = array_map([self::class, 'normalize'], $b);
        sort($na);
        sort($nb);
        return $na === $nb;
    }

    public static function json(mixed $value, bool $pretty = false): string
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
        return json_encode($value, $pretty ? $flags | JSON_PRETTY_PRINT : $flags);
    }
}
