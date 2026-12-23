<?php

namespace App\Nine;

use App\Models\Product;
use Nikba\Nine\Advert;
use Nikba\Nine\FeatureMap;
use Nikba\Nine\SyncAction;
use Nikba\Nine\SyncAdapter;

final class ProductAdapter implements SyncAdapter
{
    public function sources(): iterable
    {
        foreach (Product::query()->select('id')->lazyById(200) as $product) {
            yield 'product:'.$product->getKey();
        }
    }

    public function resolve(string $source): Advert|SyncAction
    {
        if (! preg_match('/^product:([1-9][0-9]*)$/D', $source, $matches)) {
            return SyncAction::Skip;
        }
        $product = Product::query()->find($matches[1]);
        if (! $product || ! $product->nine_enabled) {
            return SyncAction::Skip;
        }
        if ($product->stock === null) {
            return SyncAction::Skip;
        }
        if ($product->stock <= 0) {
            return SyncAction::Hide;
        }

        return (new FeatureMap(2, 19, 776, [
            2 => ['from' => 'price_mdl', 'unit' => 'mdl'],
            7 => 'nine_region_id',
            686 => 'nine_type_id',
            12 => 'title',
            13 => ['from' => 'description', 'optional' => true],
            14 => 'nine_image_ids',
        ]))->map($product);
    }
}
