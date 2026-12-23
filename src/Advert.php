<?php

namespace Nikba\Nine;

use InvalidArgumentException;

final readonly class Advert
{
    public function __construct(public int $category, public int $subcategory, public int $offer, public array $features)
    {
        if (min($category, $subcategory, $offer) < 1) {
            throw new InvalidArgumentException('Invalid catalog IDs');
        }
        self::checkStructure($features, false);
    }

    public function payload(): array
    {
        return ['category_id' => (string) $this->category, 'subcategory_id' => (string) $this->subcategory, 'offer_type' => (string) $this->offer, 'features' => $this->features];
    }

    public static function checkStructure(array $features, bool $patch): void
    {
        if (! $features || ! array_is_list($features)) {
            throw new InvalidArgumentException('Expected a non-empty feature list');
        }
        $values = [];
        foreach ($features as $field) {
            $id = $field['id'] ?? null;
            if (! is_string($id) || ! ctype_digit($id) || array_key_exists($id, $values) || ! array_key_exists('value', $field)) {
                throw new InvalidArgumentException('Expected unique string feature IDs and values');
            }
            $value = $values[$id] = $field['value'];
            if ($value === null && ! ($patch && $id === '1640')) {
                throw new InvalidArgumentException("Invalid null for $id");
            }
            if ($id === '2' && (! is_int($value) || empty($field['unit']))) {
                throw new InvalidArgumentException('Expected integer price and currency');
            }
        }
        if (isset($values[1640],$values[2]) && $values[1640] <= $values[2]) {
            throw new InvalidArgumentException('Original price must exceed current price');
        }
    }

    public function validate(array $schema, Client $client): void
    {
        $fields = [];
        foreach ($schema['features_groups'] ?? [] as $group) {
            foreach ($group['features'] ?? [] as $field) {
                $fields[$field['id']] = $field;
            }
        }
        if (! $fields) {
            throw new ApiException(200, 'invalid_schema', 'Missing feature definitions');
        }
        $input = array_column($this->features, null, 'id');
        foreach ($fields as $id => $field) {
            if (($field['required'] ?? false) && ! isset($input[$id])) {
                throw new InvalidArgumentException("Missing required feature $id");
            }
        }
        foreach ($input as $id => $item) {
            $field = $fields[$id] ?? throw new InvalidArgumentException("Unknown feature $id");
            $v = $item['value'];
            $unit = $item['unit'] ?? null;
            $valid = match ($field['type']) {
                'textbox_text','textarea_text' => self::text($v, $field['type'] === 'textarea_text'),
                'check_box' => is_bool($v),
                'textbox_numeric' => is_int($v),
                'textbox_numeric_measurement' => is_int($v) && is_string($unit) && $unit !== '' && (empty($field['units']) || in_array($unit, $field['units'], true)),
                'drop_down_options' => $this->option($v, $field, $input, $client),
                'upload_images','upload_videos' => self::strings($v) && $v !== [],
                'contacts' => self::strings($v) || (is_array($v) && is_bool($v['without_number'] ?? null) && self::strings($v['phone_numbers'] ?? null)),
                'location_map_marker' => is_array($v) && is_numeric($v['lat'] ?? null) && is_numeric($v['lon'] ?? null),
                default => true, // Provider-specific structured fields are validated remotely.
            };
            if (! $valid) {
                throw new InvalidArgumentException("Invalid feature $id ({$field['type']})");
            }
        }
    }

    private static function text(mixed $value, bool $multiline): bool
    {
        if (is_string($value)) {
            $value = ['ro' => $value];
        }
        if (! is_array($value) || ! $value || array_diff(array_keys($value), ['ro', 'ru'])) {
            return false;
        }
        foreach ($value as $text) {
            if (! is_string($text) || trim($text) === '' || (! $multiline && strpbrk($text, "\r\n") !== false)) {
                return false;
            }
        }

        return true;
    }

    private static function strings(mixed $list): bool
    {
        return is_array($list) && array_is_list($list) && ! array_filter($list, fn ($v) => ! is_string($v) || trim($v) === '');
    }

    private function option(mixed $value, array $field, array $input, Client $client): bool
    {
        if (! is_string($value) || $value === '') {
            return false;
        }
        $parent = $field['depends_on'] ?? null;
        $options = $field['options'] ?? [];
        if ($parent !== null && $parent !== '') {
            $selected = $input[$parent]['value'] ?? null;
            if (! is_string($selected) || ! ctype_digit($selected)) {
                return false;
            }
            $options = $client->dependentOptions($this->subcategory, (int) $parent, (int) $selected)['options'] ?? [];
            if (! $options) {
                return false;
            }
        }

        return ! $options || in_array($value, array_column($options, 'id'), true);
    }
}
