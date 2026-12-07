<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Strict raw scalar validation and source-specific extraction helpers for shipping inputs (B-02).
 *
 * Normalization policy across HTTP boundaries:
 * - GET location search reads query string parameters ONLY (`extractQueryField`).
 * - JSON POST quotation reads raw JSON object properties ONLY (`extractJsonOrFormPostField`)
 *   via `json_decode(..., false)`, rejecting floats (including 1.0), booleans,
 *   scientific notation, untrimmed whitespace strings, arrays, objects, malformed
 *   JSON, non-object JSON roots, and query-parameter conflicts.
 * - Form/multipart POST reads POST body parameters ONLY (`extractFormField`), rejecting
 *   conflicting query parameters so query strings never overwrite form fields.
 * - Ordinary query and form string inputs undergo Laravel `TrimStrings` middleware before
 *   controller inspection and must then match strict canonical integer syntax.
 */
final class ExactShippingInput
{
    public const MIN_LOCATION_ID = 1;

    public const MAX_LOCATION_ID = 2147483647;

    public const MIN_WEIGHT_GRAMS = 1;

    public const MAX_WEIGHT_GRAMS = 500000;

    public const MIN_LIMIT = 1;

    public const MAX_LIMIT = 50;

    public const MIN_OFFSET = 0;

    public const MAX_OFFSET = 1000;

    /**
     * Extract a raw, uncoerced field from the consistent authoritative source for the request.
     *
     * @return array{present: bool, value: mixed, conflict?: bool, malformed?: bool}
     */
    public static function extractRawRequestField(Request $request, string $key): array
    {
        if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
            return self::extractQueryField($request, $key);
        }

        return self::extractJsonOrFormPostField($request, $key);
    }

    /**
     * Extract a field strictly from the query string (used for GET location lookup).
     *
     * @return array{present: bool, value: mixed, conflict: bool, malformed: bool}
     */
    public static function extractQueryField(Request $request, string $key): array
    {
        $query = $request->query->all();
        if (array_key_exists($key, $query)) {
            return [
                'present' => true,
                'value' => $query[$key],
                'conflict' => false,
                'malformed' => false,
            ];
        }

        return ['present' => false, 'value' => null, 'conflict' => false, 'malformed' => false];
    }

    /**
     * Extract a field strictly from a JSON object body or form POST body, rejecting
     * query conflicts and malformed/non-object JSON without fallback.
     *
     * @return array{present: bool, value: mixed, conflict: bool, malformed: bool}
     */
    public static function extractJsonOrFormPostField(Request $request, string $key): array
    {
        if ($request->query->has($key)) {
            return ['present' => true, 'value' => null, 'conflict' => true, 'malformed' => false];
        }

        if ($request->isJson()) {
            $rawContent = $request->getContent();
            if ($rawContent === '') {
                return ['present' => true, 'value' => null, 'conflict' => false, 'malformed' => true];
            }

            try {
                $decoded = json_decode($rawContent, false, 32, JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                return ['present' => true, 'value' => null, 'conflict' => false, 'malformed' => true];
            }

            if (!$decoded instanceof \stdClass) {
                return ['present' => true, 'value' => null, 'conflict' => false, 'malformed' => true];
            }

            if (property_exists($decoded, $key)) {
                return [
                    'present' => true,
                    'value' => $decoded->{$key},
                    'conflict' => false,
                    'malformed' => false,
                ];
            }

            return ['present' => false, 'value' => null, 'conflict' => false, 'malformed' => false];
        }

        return self::extractFormField($request, $key);
    }

    /**
     * Extract a field strictly from form/multipart POST parameters, rejecting query conflicts.
     *
     * @return array{present: bool, value: mixed, conflict: bool, malformed: bool}
     */
    public static function extractFormField(Request $request, string $key): array
    {
        if ($request->query->has($key)) {
            return ['present' => true, 'value' => null, 'conflict' => true, 'malformed' => false];
        }

        $post = $request->request->all();
        if (array_key_exists($key, $post)) {
            return [
                'present' => true,
                'value' => $post[$key],
                'conflict' => false,
                'malformed' => false,
            ];
        }

        return ['present' => false, 'value' => null, 'conflict' => false, 'malformed' => false];
    }

    /**
     * Parse an exact integer or canonical decimal integer string within [$min, $max].
     */
    public static function parseInt(mixed $raw, int $min, int $max, bool $allowZero = false): ?int
    {
        if (is_int($raw)) {
            if ($raw === 0 && !$allowZero) {
                return null;
            }

            return ($raw >= $min && $raw <= $max) ? $raw : null;
        }

        if (!is_string($raw) || $raw === '') {
            return null;
        }

        if ($raw === '0') {
            return ($allowZero && $min <= 0 && $max >= 0) ? 0 : null;
        }

        if (preg_match('/^[1-9]\d{0,9}$/', $raw) !== 1) {
            return null;
        }

        $intVal = (int) $raw;
        if ((string) $intVal !== $raw) {
            return null;
        }

        return ($intVal >= $min && $intVal <= $max) ? $intVal : null;
    }

    public static function parsePositiveLocationId(mixed $raw): ?int
    {
        return self::parseInt($raw, self::MIN_LOCATION_ID, self::MAX_LOCATION_ID, false);
    }

    public static function parseWeightGrams(mixed $raw): ?int
    {
        return self::parseInt($raw, self::MIN_WEIGHT_GRAMS, self::MAX_WEIGHT_GRAMS, false);
    }

    public static function parseLimit(mixed $raw, int $default = 10): ?int
    {
        if ($raw === null || $raw === '') {
            return $default;
        }

        return self::parseInt($raw, self::MIN_LIMIT, self::MAX_LIMIT, false);
    }

    public static function parseOffset(mixed $raw, int $default = 0): ?int
    {
        if ($raw === null || $raw === '') {
            return $default;
        }

        return self::parseInt($raw, self::MIN_OFFSET, self::MAX_OFFSET, true);
    }
}
