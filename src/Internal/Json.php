<?php

declare(strict_types=1);

namespace BasilBook\Canadia\Internal;

/**
 * JSON as JavaScript's `JSON.stringify` writes it, so PHP sends Canadia the very bytes the
 * TypeScript does: no escaped slashes or Unicode, floats in their shortest form.
 *
 * @internal
 */
final class Json
{
    public static function encode(mixed $value): string
    {
        $was = ini_set('serialize_precision', '-1');
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } finally {
            if ($was !== false) {
                ini_set('serialize_precision', $was);
            }
        }
    }

    /** A value as JavaScript's `String(x)` writes it. */
    public static function string(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_string($value) => $value,
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value) => \BasilBook\Khqr\Currency::jsNumber($value),
            default => '[object Object]',
        };
    }

    /** A value as JavaScript's `Number(x)` reads it; null for NaN. */
    public static function number(mixed $value): int|float|null
    {
        return match (true) {
            $value === null, $value === false => 0,
            $value === true => 1,
            is_int($value), is_float($value) => $value,
            is_string($value) => trim($value) === '' ? 0 : (is_numeric(trim($value)) ? trim($value) + 0 : null),
            default => null,
        };
    }
}
