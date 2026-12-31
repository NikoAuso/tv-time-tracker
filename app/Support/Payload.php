<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Lettura tollerante di JSON esterno (TMDB, export di TV Time): ciò che non ha
 * il tipo atteso vale come assente, invece di interrompere sync e import.
 */
class Payload
{
    /**
     * @return array<string, mixed>
     */
    public static function row(mixed $value): array
    {
        return is_array($value) ? array_filter($value, is_string(...), ARRAY_FILTER_USE_KEY) : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function rows(mixed $value): array
    {
        return is_array($value) ? array_values(array_map(self::row(...), array_filter($value, is_array(...)))) : [];
    }

    public static function int(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    public static function string(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }

    /**
     * Interi letti dal campo $field di ogni riga, saltando gli assenti.
     *
     * @return list<int>
     */
    public static function ints(mixed $rows, string $field): array
    {
        $values = array_map(self::int(...), array_column(self::rows($rows), $field));

        return array_values(array_filter($values, fn (?int $n): bool => $n !== null));
    }
}
