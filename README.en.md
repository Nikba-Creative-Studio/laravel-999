# Nikba · Laravel 999.md

[Română](https://github.com/Nikba-Creative-Studio/laravel-999/blob/main/README.md) · [Русский](https://github.com/Nikba-Creative-Studio/laravel-999/blob/main/README.ru.md) · [English](https://github.com/Nikba-Creative-Studio/laravel-999/blob/main/README.en.md)

Publish listings from Laravel to 999.md through the [Partners API](https://partners-api.999.md/api/documentation). The package includes an HTTP client, Eloquent and array mapping, catalog validation and a local record of published listings. Your application provides the admin interface and checks operator permissions.

Laravel 12 requires PHP 8.2 or later. Laravel 13 requires PHP 8.3 or later. We tested both versions with PHP 8.5 and SQLite.

## Install with Composer

```bash
composer require nikba/laravel-999:^1.0
php artisan vendor:publish --tag=nine-config
php artisan vendor:publish --tag=nine-migrations
php artisan migrate
```

Laravel discovers the service provider automatically. Only `Publisher` requires the migration.

To install directly from GitHub, run this before `composer require`.

```bash
composer config repositories.nine vcs https://github.com/Nikba-Creative-Studio/laravel-999.git
```

## Configuration

Set these variables in the server’s `.env` file.

```dotenv
NINE_API_KEY=
NINE_ACCOUNT=client-01
NINE_LANG=ro
NINE_ALLOW_PAID=false
```

Enter the client’s API key. Keep the local account identifier when rotating the key. Change it when switching to a different 999.md account. The API supports `ro` and `ru`. Refresh cached configuration and restart queue workers after changes. Keep the key out of browser code and logs.

## Choose fields

Explore the catalog with GET requests. Replace the sample IDs with the ones that apply to the client’s listings.

```bash
php artisan nine:catalog
php artisan nine:catalog 270
php artisan nine:catalog 270 1401
php artisan nine:catalog 270 1401 776
```

These commands list categories, subcategories, offer types and the field schema in order. In PHP, call `categories()`, `subcategories(270)`, `offerTypes(270, 1401)` and `features(270, 1401, 776)` on `Client`. For dependent options, `dependentOptions(1401, 5, 12869)` takes the subcategory ID, parent field ID and selected option ID.

## Map a product

This example assumes whole euros, 999.md option IDs stored as strings and an array of image IDs. Adapt the mapping to the field schema and product attributes. Define rules on the server and include only fields approved for publication.

```php
use Nikba\Nine\Client;
use Nikba\Nine\FeatureMap;
use Nikba\Nine\Publisher;

$api = app(Client::class);
$map = new FeatureMap(270, 1401, 776, [
    2  => ['from' => 'price_eur', 'unit' => 'eur'],
    5  => 'marketplace.brand_id',
    7  => 'marketplace.model_id',
    12 => fn ($p) => ['ro' => $p->title_ro, 'ru' => $p->title_ru],
    13 => 'description',
    14 => ['from' => 'nine_image_ids', 'optional' => true],
    16 => fn ($p) => [$p->seller->verified_phone],
]);

$draft = $map->map($product);
$payload = $api->preview($draft);
```

`preview()` loads the schema and dependent options, checks structure, required fields, common types and units, then returns the payload without publishing. The platform handles special rules, moderation, balance and final validation. To build a listing manually, use `new Advert(270, 1401, 776, $features)` from `Nikba\Nine`. Each feature looks like `['id' => '2', 'value' => 100, 'unit' => 'eur']`.

### Images and contacts

Upload each new image once. Store complete IDs including metadata in display order. The documented limit is 1,200 uploads per account per day.

```php
$stream = Storage::disk('public')->readStream($photo->path);
if (!is_resource($stream)) {
    throw new RuntimeException('Image unavailable');
}
try {
    $imageId = $api->upload($stream, basename($photo->path));
} finally {
    if (is_resource($stream)) {
        fclose($stream);
    }
}
```

Call `$api->phoneNumbers()` for verified numbers. An empty list in field 16 hides the phone number. Check the balance in MDL with `$api->cash()`.

## Publish and update

**999.md charges for creating and republishing listings.** Set `NINE_ALLOW_PAID=true` only after checking the mapping and approving the costs. Call sync from an authorized action after the local transaction commits.

```php
$source = 'product:'.$product->getKey();
$id = app(Publisher::class)->sync($source, $draft);
```

The first sync creates a listing and saves its ID in `nine_publications`. Later calls with the same account and source send PATCH. Omitted fields remain unchanged. The category and offer type are fixed. Use a stable, unique source key that includes the tenant where applicable. Workers must share a database. If two workers create the same listing concurrently, the unique key can trigger a SQL exception for the second worker.

```php
$api->update($id, [['id' => '2', 'value' => 125, 'unit' => 'eur']]);
$api->visibility($id, false); // hide
$api->visibility($id, true);  // show
$details = $api->advert($id);
$fields = $api->advertFeatures($id);
$page = $api->adverts(1, 30, ['public', 'hidden']);
```

`update()` checks the structure of partial changes. Only field 1640 accepts null to remove the old price. `$api->republish($id)` is a separate paid action. Calling `$api->create($draft)` directly bypasses local tracking and can create duplicates. Disabling paid actions still allows edits, uploads and visibility changes.

## Errors and recovery

- `InvalidArgumentException` indicates invalid local data. `Nikba\Nine\ApiException` exposes `status`, `reason`, `errors` and the API message. Transport issues can raise `Illuminate\Http\Client\ConnectionException`.
- An HTTP 4xx rejection except 408 releases the reservation. Fix the cause before trying again.
- If creation is uncertain, a row with a null `advert_id` blocks another attempt. Once the worker stops, inspect the account’s listings. When you identify the right listing, run `app(Publisher::class)->reconcile($source, $id)`. The method checks the ID and catalog via GET. The operator must verify the product.
- If the platform confirms no listing was created, remove only the pending reservation for that account and source before retrying. Never schedule automatic retries for republishing.

## Tests

Run `composer install` and `composer test` in the package directory. Tests use Testbench, SQLite and simulated HTTP responses. See the [API specification](https://partners-api.999.md/api/scalar/spec).
