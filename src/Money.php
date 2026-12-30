<?php
declare(strict_types=1);

namespace Nexus;

/** Money is text or whole cents, never a float, so 0.1 + 0.2 problems cannot happen. */
final class Money
{
    public static function parse(mixed $value): ?string
    {
        if (is_float($value)) $value = number_format($value, 2, '.', '');
        if (!is_int($value) && !is_string($value)) return null;
        $text = trim((string) $value);
        if (!preg_match('/^(\d{1,12}|\d{1,3}(?:,\d{3}){1,3})(?:\.(\d{1,2}))?$/', $text, $match)) return null;
        return ltrim(str_replace(',', '', $match[1]), '0') === ''
            ? '0.' . str_pad($match[2] ?? '', 2, '0')
            : ltrim(str_replace(',', '', $match[1]), '0') . '.' . str_pad($match[2] ?? '', 2, '0');
    }

    public static function cents(string $amount): int
    {
        return (int) str_replace('.', '', $amount);
    }
}
