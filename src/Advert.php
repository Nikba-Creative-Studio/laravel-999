<?php

namespace Nikba\Nine;

use InvalidArgumentException;

final readonly class Advert
{
    public array $features;

    public function __construct(public int $category, public int $subcategory, public int $offer, array $features)
    {
        if (min($category, $subcategory, $offer) < 1) {
            throw new InvalidArgumentException('Invalid catalog IDs');
        }
        $this->features = self::normalize($features, false);
    }

    public function payload(): array
    {
        return ['category_id' => (string) $this->category, 'subcategory_id' => (string) $this->subcategory, 'offer_type' => (string) $this->offer, 'features' => $this->features];
    }

    public static function checkStructure(array $features, bool $patch): void
    {
        self::normalize($features, $patch);
    }

    public static function normalize(array $features, bool $patch): array
    {
        if (! $features || ! array_is_list($features)) {
            throw new InvalidArgumentException('Expected a non-empty feature list');
        }
        $values = $result = $translated = [];
        $aliases = [1336 => [12, 'ru'], 1337 => [12, 'ro'], 1338 => [13, 'ru'], 1339 => [13, 'ro']];
        foreach ($features as $field) {
            if (! is_array($field)) {
                throw new InvalidArgumentException('Expected feature arrays');
            }
            $id = $field['id'] ?? null;
            if (is_int($id)) {
                $id = (string) $id;
            }
            if (! is_string($id) || ! ctype_digit($id) || array_key_exists($id, $values) || ! array_key_exists('value', $field)) {
                throw new InvalidArgumentException('Expected unique numeric feature IDs and values');
            }
            $field['id'] = $id;
            $value = $values[$id] = $field['value'];
            if (isset($aliases[$id])) {
                [$target, $language] = $aliases[$id];
                if (! is_string($value) || ! self::text($value, $target === 13) || isset($values[$target])) {
                    throw new InvalidArgumentException("Invalid or conflicting translation for $target");
                }
                $translated[$target] = true;
                $result[$target]['id'] = (string) $target;
                $result[$target]['value'][$language] = $value;

                continue;
            }
            if (isset($translated[$id])) {
                throw new InvalidArgumentException("Conflicting translation for $id");
            }
            $result[$id] = $field;
            if ($value === null && ! ($patch && $id === '1640')) {
                throw new InvalidArgumentException("Invalid null for $id");
            }
            if ($patch && is_array($value) && (array_key_exists('lat', $value) || array_key_exists('lon', $value)) && ! self::marker($value)) {
                throw new InvalidArgumentException("Invalid map coordinates for $id");
            }
            if ($id === '16' && ! self::contacts($value)) {
                throw new InvalidArgumentException('Invalid feature 16 (contacts)');
            }
            if (in_array($id, ['15', '2562', '2684'], true) && ! self::videos($value)) {
                throw new InvalidArgumentException("Invalid feature $id (upload_videos)");
            }
            if ($id === '2' && (! is_int($value) || empty($field['unit']))) {
                throw new InvalidArgumentException('Expected integer price and currency');
            }
        }
        if (isset($values[1640],$values[2]) && $values[1640] <= $values[2]) {
            throw new InvalidArgumentException('Original price must exceed current price');
        }

        return array_values($result);
    }

    private static function videos(mixed $list): bool
    {
        if (! self::strings($list)) {
            return false;
        }
        foreach ($list as $url) {
            if (! filter_var($url, FILTER_VALIDATE_URL) || ! in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
                return false;
            }
        }

        return true;
    }

    private static function contacts(mixed $value): bool
    {
        if (! is_array($value)) {
            return false;
        }
        if (! array_is_list($value)) {
            if (! is_bool($value['without_number'] ?? null)) {
                return false;
            }
            $value = $value['phone_numbers'] ?? null;
        }

        return self::strings($value) && ! array_filter($value, fn ($phone) => ! preg_match('/^\+?[0-9]{7,15}$/D', $phone));
    }

    private static function marker(mixed $value): bool
    {
        if (! is_array($value)) {
            return false;
        }
        foreach (['lat' => 90, 'lon' => 180] as $key => $maximum) {
            $n = $value[$key] ?? null;
            if (! is_numeric($n) || ! is_finite((float) $n) || abs((float) $n) > $maximum) {
                return false;
            }
        }

        return true;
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
                'upload_images' => self::strings($v) && $v !== [],
                'upload_videos' => self::videos($v) && $v !== [],
                'contacts' => self::contacts($v),
                'location_map_marker' => self::marker($v),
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

        return ! $options || in_array($value, array_map('strval', array_column($options, 'id')), true);
    }
}
