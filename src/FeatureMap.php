<?php

namespace Nikba\Nine;

use Closure;
use InvalidArgumentException;

/** Map trusted application paths or transformations to 999.md fields. */
final readonly class FeatureMap
{
    public function __construct(private int $category, private int $subcategory, private int $offer, private array $fields) {}

    public function map(array|object $model): Advert
    {
        $features = [];
        foreach ($this->fields as $id => $definition) {
            $rule = is_array($definition) ? $definition : ['from' => $definition];
            $source = $rule['from'] ?? null;
            if (! is_string($source) && ! $source instanceof Closure) {
                throw new InvalidArgumentException("Invalid mapping for feature $id");
            }
            $value = $source instanceof Closure ? $source($model) : data_get($model, $source);
            if ($value === null) {
                if ($rule['optional'] ?? false) {
                    continue;
                }
                throw new InvalidArgumentException("Missing source value for feature $id");
            }
            $feature = ['id' => (string) $id, 'value' => $value];
            if (isset($rule['unit'])) {
                $unit = $rule['unit'];
                $feature['unit'] = $unit instanceof Closure ? $unit($model) : $unit;
            }
            $features[] = $feature;
        }

        return new Advert($this->category, $this->subcategory, $this->offer, $features);
    }
}
