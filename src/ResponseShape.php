<?php

namespace Nikba\Nine;

/** Validate the fields used by the integration while allowing new API properties. */
final class ResponseShape
{
    public static function valid(string $field, mixed $value, string $path): bool
    {
        if ($field === 'cash') {
            return is_int($value) || (is_float($value) && is_finite($value));
        }
        if ($field === 'id') {
            return is_string($value) && "adverts/$value" === $path;
        }
        if (! is_array($value) || ! array_is_list($value)) {
            return false;
        }
        foreach ($value as $row) {
            if (! is_array($row)) {
                return false;
            }
            $valid = match ($field) {
                'features_groups' => self::fields($row['features'] ?? null, true),
                'featuresGroups' => self::fields($row['feature'] ?? null, false),
                'phone_numbers' => is_string($row['phone_number'] ?? null) && $row['phone_number'] !== '',
                default => self::identifier($row['id'] ?? null),
            };
            if (! $valid) {
                return false;
            }
        }

        return true;
    }

    private static function fields(mixed $items, bool $schema): bool
    {
        if (! is_array($items) || ! array_is_list($items)) {
            return false;
        }
        foreach ($items as $field) {
            if (! self::identifier($field['id'] ?? null)) {
                return false;
            }
            if ($schema && (! is_string($field['type'] ?? null) || $field['type'] === '')) {
                return false;
            }
            if (isset($field['units']) && ! is_array($field['units'])) {
                return false;
            }
            if (isset($field['options']) && ! self::valid('options', $field['options'], '')) {
                return false;
            }
        }

        return true;
    }

    private static function identifier(mixed $id): bool
    {
        return is_int($id) || (is_string($id) && trim($id) !== '');
    }
}
