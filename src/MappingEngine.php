<?php
declare(strict_types=1);

namespace Nexus;

/** Turns a source payload into a destination payload. No database, so it is easy to test. */
final class MappingEngine
{
    public const TYPES = ['string', 'money', 'date', 'integer'];
    public const TRANSFORMATIONS = ['trim', 'uppercase', 'lowercase'];

    /** @return array{data: array, errors: array<string, string>} */
    public static function map(array $fields, array $payload): array
    {
        $data = [];
        $errors = [];
        foreach ($fields as $field) {
            $value = self::read($payload, $field['source_field']);
            if ($value === null || $value === '') $value = $field['default_value'];
            if ($value === null || $value === '') {
                if ($field['required']) $errors[$field['source_field']] = 'This field is required.';
                continue;
            }
            $value = self::transform($value, $field['transformation']);
            $converted = self::convert($value, $field['data_type']);
            if ($converted === null) $errors[$field['source_field']] = "Not a valid {$field['data_type']} value.";
            else $data[$field['destination_field']] = $converted;
        }
        return ['data' => $data, 'errors' => $errors];
    }

    /** "customer.name" reads $payload['customer']['name']. */
    private static function read(array $payload, string $path): mixed
    {
        $value = $payload;
        foreach (explode('.', $path) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) return null;
            $value = $value[$part];
        }
        return $value;
    }

    private static function transform(mixed $value, ?string $name): mixed
    {
        if (!is_string($value)) return $value;
        return match ($name) {
            'uppercase' => strtoupper(trim($value)),
            'lowercase' => strtolower(trim($value)),
            default => trim($value),
        };
    }

    private static function convert(mixed $value, string $type): string|int|null
    {
        return match ($type) {
            'string' => (is_string($value) && $value !== '' && strlen($value) <= 255) || is_int($value) ? (string) $value : null,
            'money' => Money::parse($value),
            'integer' => filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE),
            'date' => is_string($value) ? self::date($value) : null,
            default => null,
        };
    }

    private static function date(string $value): ?string
    {
        foreach (['!Y-m-d', '!d/m/Y'] as $format) {
            $date = \DateTimeImmutable::createFromFormat($format, $value);
            $problems = \DateTimeImmutable::getLastErrors();
            if ($date && (!$problems || $problems['warning_count'] + $problems['error_count'] === 0)) return $date->format('Y-m-d');
        }
        return null;
    }
}
