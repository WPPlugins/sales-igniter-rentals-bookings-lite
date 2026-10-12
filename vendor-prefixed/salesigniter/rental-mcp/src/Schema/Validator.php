<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Schema;

/**
 * A small JSON Schema (2020-12 subset) validator for tool inputs and outputs, no dependencies.
 *
 * Supported: type (one or a list), enum, const, properties, required, additionalProperties (bool or schema), items,
 * minItems, maxItems, minLength, maxLength (in characters), pattern, minimum, maximum, format (date, date-time, uri),
 * anyOf, oneOf, allOf, default (applied by applyDefaults()). Unknown keywords are ignored, as the spec allows.
 *
 * Values are PHP values decoded with `json_decode(..., true)`: a JSON object is a string-keyed array, an empty
 * array counts as either an object or a list.
 */
final class Validator
{
    /**
     * @param array<string, mixed> $schema
     * @return list<string> Violations as "path: problem" (empty when valid).
     */
    public static function validate(mixed $value, array $schema, string $path = '$'): array
    {
        $errors = [];
        self::check($value, $schema, $path, $errors);
        return $errors;
    }

    /**
     * Fills in `default` values of missing object properties, recursively (objects only).
     *
     * @param array<string, mixed> $schema
     */
    public static function applyDefaults(mixed $value, array $schema): mixed
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            return $value;
        }
        $props = $schema['properties'] ?? null;
        if (!is_array($props)) {
            return $value;
        }
        foreach ($props as $name => $sub) {
            if (!is_array($sub)) {
                continue;
            }
            if (!array_key_exists($name, $value) && array_key_exists('default', $sub)) {
                $value[$name] = $sub['default'];
            } elseif (array_key_exists($name, $value)) {
                $value[$name] = self::applyDefaults($value[$name], $sub);
            }
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<string> $errors
     */
    private static function check(mixed $value, array $schema, string $path, array &$errors): void
    {
        if (isset($schema['type'])) {
            $types = is_array($schema['type']) ? $schema['type'] : [$schema['type']];
            $ok = false;
            foreach ($types as $type) {
                if (is_string($type) && self::isType($value, $type)) {
                    $ok = true;
                    break;
                }
            }
            if (!$ok) {
                $errors[] = $path . ': expected ' . implode(' or ', array_map('strval', $types)) . ', got ' . self::typeOf($value);
                return;
            }
        }
        if (array_key_exists('const', $schema) && !self::same($value, $schema['const'])) {
            $errors[] = $path . ': must be ' . self::show($schema['const']);
        }
        if (isset($schema['enum']) && is_array($schema['enum'])) {
            $found = false;
            foreach ($schema['enum'] as $option) {
                if (self::same($value, $option)) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $errors[] = $path . ': must be one of ' . implode(', ', array_map([self::class, 'show'], $schema['enum']));
            }
        }
        foreach (['anyOf', 'oneOf'] as $keyword) {
            if (isset($schema[$keyword]) && is_array($schema[$keyword])) {
                $matches = 0;
                foreach ($schema[$keyword] as $option) {
                    if (is_array($option) && self::validate($value, $option, $path) === []) {
                        $matches++;
                    }
                }
                if ($matches === 0 || ($keyword === 'oneOf' && $matches > 1)) {
                    $errors[] = $path . ': does not match ' . ($keyword === 'oneOf' ? 'exactly one' : 'any') . ' of the allowed shapes';
                }
            }
        }
        if (isset($schema['allOf']) && is_array($schema['allOf'])) {
            foreach ($schema['allOf'] as $option) {
                if (is_array($option)) {
                    self::check($value, $option, $path, $errors);
                }
            }
        }
        if (is_string($value)) {
            self::checkString($value, $schema, $path, $errors);
        } elseif (is_int($value) || is_float($value)) {
            if (isset($schema['minimum']) && is_numeric($schema['minimum']) && $value < $schema['minimum']) {
                $errors[] = $path . ': must be at least ' . $schema['minimum'];
            }
            if (isset($schema['maximum']) && is_numeric($schema['maximum']) && $value > $schema['maximum']) {
                $errors[] = $path . ': must be at most ' . $schema['maximum'];
            }
        } elseif (is_array($value)) {
            $isList = array_is_list($value);
            if ($value === [] || !$isList) {
                self::checkObject($value, $schema, $path, $errors);
            }
            if ($isList) {
                self::checkList($value, $schema, $path, $errors);
            }
        }
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<string> $errors
     */
    private static function checkString(string $value, array $schema, string $path, array &$errors): void
    {
        $length = self::length($value);
        if (isset($schema['minLength']) && is_int($schema['minLength']) && $length < $schema['minLength']) {
            $errors[] = $path . ': must be at least ' . $schema['minLength'] . ' characters';
        }
        if (isset($schema['maxLength']) && is_int($schema['maxLength']) && $length > $schema['maxLength']) {
            $errors[] = $path . ': must be at most ' . $schema['maxLength'] . ' characters';
        }
        if (isset($schema['pattern']) && is_string($schema['pattern'])) {
            $regex = '/' . str_replace('/', '\/', $schema['pattern']) . '/u';
            if (@preg_match($regex, $value) !== 1) {
                $errors[] = $path . ': does not match the pattern ' . $schema['pattern'];
            }
        }
        if (isset($schema['format']) && is_string($schema['format']) && !self::formatOk($value, $schema['format'])) {
            $errors[] = $path . ': is not a valid ' . $schema['format'];
        }
    }

    /**
     * @param array<array-key, mixed> $value
     * @param array<string, mixed> $schema
     * @param list<string> $errors
     */
    private static function checkObject(array $value, array $schema, string $path, array &$errors): void
    {
        $props = isset($schema['properties']) && is_array($schema['properties']) ? $schema['properties'] : [];
        if (isset($schema['required']) && is_array($schema['required'])) {
            foreach ($schema['required'] as $name) {
                if (is_string($name) && !array_key_exists($name, $value)) {
                    $errors[] = $path . ': missing required property "' . $name . '"';
                }
            }
        }
        foreach ($value as $name => $item) {
            $name = (string) $name;
            if (isset($props[$name]) && is_array($props[$name])) {
                self::check($item, $props[$name], $path . '.' . $name, $errors);
                continue;
            }
            $additional = $schema['additionalProperties'] ?? true;
            if ($additional === false) {
                $errors[] = $path . ': unknown property "' . $name . '"';
            } elseif (is_array($additional)) {
                self::check($item, $additional, $path . '.' . $name, $errors);
            }
        }
    }

    /**
     * @param list<mixed> $value
     * @param array<string, mixed> $schema
     * @param list<string> $errors
     */
    private static function checkList(array $value, array $schema, string $path, array &$errors): void
    {
        $count = count($value);
        if (isset($schema['minItems']) && is_int($schema['minItems']) && $count < $schema['minItems']) {
            $errors[] = $path . ': must have at least ' . $schema['minItems'] . ' items';
        }
        if (isset($schema['maxItems']) && is_int($schema['maxItems']) && $count > $schema['maxItems']) {
            $errors[] = $path . ': must have at most ' . $schema['maxItems'] . ' items';
        }
        if (isset($schema['items']) && is_array($schema['items'])) {
            foreach ($value as $i => $item) {
                self::check($item, $schema['items'], $path . '[' . $i . ']', $errors);
            }
        }
    }

    private static function isType(mixed $value, string $type): bool
    {
        return match ($type) {
            'string' => is_string($value),
            'integer' => is_int($value) || (is_float($value) && floor($value) === $value && abs($value) < 9.0E15),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'null' => $value === null,
            'object' => is_array($value) && ($value === [] || !array_is_list($value)),
            'array' => is_array($value) && array_is_list($value),
            default => true,
        };
    }

    private static function typeOf(mixed $value): string
    {
        return match (true) {
            is_string($value) => 'string',
            is_int($value) => 'integer',
            is_float($value) => 'number',
            is_bool($value) => 'boolean',
            $value === null => 'null',
            is_array($value) => array_is_list($value) && $value !== [] ? 'array' : 'object',
            default => 'unknown',
        };
    }

    private static function same(mixed $a, mixed $b): bool
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return $a == $b;
        }
        return $a === $b;
    }

    private static function show(mixed $value): string
    {
        return is_string($value) ? '"' . $value . '"' : (string) json_encode($value);
    }

    private static function length(string $value): int
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($value, 'UTF-8');
        }
        return (int) preg_match_all('/./us', $value);
    }

    private static function formatOk(string $value, string $format): bool
    {
        switch ($format) {
            case 'date':
                if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1) {
                    return false;
                }
                return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
            case 'date-time':
                return preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:\d{2})$/', $value) === 1;
            case 'uri':
                return preg_match('/^[a-z][a-z0-9+.-]*:[^\s]+$/i', $value) === 1;
            default:
                return true;
        }
    }
}
