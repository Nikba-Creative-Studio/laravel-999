# Nikba · Laravel 999.md

[Română](https://github.com/Nikba-Creative-Studio/laravel-999/blob/main/README.md) · [Русский](https://github.com/Nikba-Creative-Studio/laravel-999/blob/main/README.ru.md) · [English](https://github.com/Nikba-Creative-Studio/laravel-999/blob/main/README.en.md)

Publish listings from Laravel to 999.md through the [Partners API](https://partners-api.999.md/api/documentation). The package includes an HTTP client, Eloquent and array mapping, catalog validation and a local record of published listings. Your application provides the admin interface and checks operator permissions.

Laravel 12 requires PHP 8.2 or later. Laravel 13 requires PHP 8.3 or later. We tested both versions with PHP 8.5 and SQLite.

## Install with Composer

```bash
composer require nikba/laravel-999:^1.1.1
php artisan vendor:publish --tag=nine-config
php artisan vendor:publish --tag=nine-migrations
php artisan migrate
```

Laravel discovers the service provider automatically. Only `Publisher` requires the migration.

To install directly from GitHub, run this before `composer require`.

```bash
composer config repositories.nine vcs https://github.com/Nikba-Creative-Studio/laravel-999.git
```

## Upgrade to 1.1.1

If you use `Publisher`, pause synchronization and rerun the installation commands above. Publishing the migrations and running `php artisan migrate` adds a unique index on `(account, advert_id)`. Multiple pending rows with a null ID are allowed. Check for conflicts before migrating.

```sql
SELECT account, advert_id, COUNT(*) AS links
FROM nine_publications
WHERE advert_id IS NOT NULL
GROUP BY account, advert_id
HAVING COUNT(*) > 1
```

If the query returns rows, the migration stops without deleting data. Verify the correct product for each listing, resolve conflicts manually and run the migration again. Avoid automatically removing links. For an unlinked source, `sync()` can create a paid listing even if someone already published the product manually. `reconcile()` accepts pending reservations only and rejects listings already linked in the same account.

After upgrading, compare the installed skill with the bundled version and update the local copy. Add `--force` to the skill installation command only when it is safe to overwrite the current copy.

## Editing and validation

Read `features_groups[].features[]` for creation and `featuresGroups[].feature[]` for editing. The package accepts integer and numeric string feature IDs and sends strings. Submit only changed fields. This example prepares translations without publishing.

```php
$changes = \Nikba\Nine\Advert::normalize([
    ['id' => 1336, 'value' => 'Велосипед'],
    ['id' => 1337, 'value' => 'Bicicletă'],
], patch: true);
```

You can use 12 for the title and 13 for the description with `ro` and `ru` values. The package maps 1336/1337 to RU/RO titles and 1338/1339 to RU/RO descriptions. Avoid mixing both formats for the same field.

- Use HTTP(S) video URLs, phone numbers with 7–15 digits and an optional leading `+`, latitude between −90 and 90 and longitude between −180 and 180. Check verified numbers separately against the account.
- A valid empty list from `--fresh` replaces the old list. A response missing the expected minimum structure raises `ApiException` with reason `invalid_response`, even for HTTP 200. These responses are never cached.

## AI-assisted integration

From your Laravel application root, run the command for your agent. Installing this optional skill requires no API key.

| Agent | Artisan | Skill |
| --- | --- | --- |
| [Codex](https://developers.openai.com/codex/skills/) | `php artisan vendor:publish --tag=nine-skill-codex` | `$laravel-999` |
| [Claude Code](https://code.claude.com/docs/en/skills) | `php artisan vendor:publish --tag=nine-skill-claude` | `/laravel-999` |

> Integrate my Product model with 999.md, map the fields and test previews with simulated responses without publishing.

For other compatible agents, copy `vendor/nikba/laravel-999/skills/laravel-999` into their skills directory. For assistants without native support, attach `SKILL.md` as instructions. After upgrading, review the changes before replacing a customized copy.

## Configuration

Set these variables in the server’s `.env` file.

```dotenv
NINE_API_KEY=
NINE_ACCOUNT=client-01
NINE_LANG=ro
NINE_ALLOW_PAID=false
NINE_CATALOG_TTL=3600
NINE_RATE_LIMIT=5
NINE_RATE_WINDOW=10
```

Enter the client’s API key. Keep the local account identifier when rotating the key. Change it when switching to a different 999.md account. The API supports `ro` and `ru`. Refresh cached configuration and restart queue workers after changes. Keep the key out of browser code and logs.

## Caching and rate limits

The API key is sufficient for authentication. Keep the local `NINE_ACCOUNT` identifier consistent across workers. The package uses the application’s default cache. For multiple instances, set `NINE_CACHE_STORE` to a shared store with atomic locks, such as `redis`, and use the same cache prefix. The `array` driver is process-local.

- `NINE_CATALOG_TTL=3600` caches categories, subcategories, offer types, schemas and dependent options for one hour. Entries vary by account, API key, language and parameters. Set it to `0` to disable catalog caching. The package never caches balances, phone numbers, listings or errors.
- `NINE_RATE_LIMIT=5` and `NINE_RATE_WINDOW=10` allow up to 5 requests per account in a rolling 10-second window. This local default was chosen after observing a 429. The actual API quota may differ. Cache hits are free. Writes and uploads count. Setting `NINE_RATE_LIMIT=0` disables only the local limit.
- When throttled, `ApiException` provides `status=429` and `retryAfter` in seconds. The reason `local_rate_limit` means the client blocked the request locally. After an upstream 429 the client pauses requests for the duration of `Retry-After`, falling back to the configured window if absent. Requests blocked during this pause report `cooldown`. Reschedule reads after the delay. The package never replays requests automatically.
- Refresh an entry with `php artisan nine:catalog 2 19 776 --fresh` or `$api->freshCatalog()->features(2, 19, 776)`. A successful response updates the cache. On upgrade Laravel merges missing settings from the package defaults. If you cache configuration, run `php artisan config:cache` and restart workers.

The verified schema for `2 / 19 / 776` requires region (7), price (2), type (686), title (12) and images (14). For services, `270 / 1401` returned `18979` for offering services and `18976` for seeking services. On a 404, refresh the offer types with `php artisan nine:catalog 270 1401 --fresh` and check the IDs.

## Choose fields

Explore the catalog with GET requests. Replace the sample IDs with the ones that apply to the client’s listings.

```bash
php artisan nine:catalog
php artisan nine:catalog 2
php artisan nine:catalog 2 19
php artisan nine:catalog 2 19 776
```

These commands list categories, subcategories, offer types and the field schema in order. In PHP, call `categories()`, `subcategories(2)`, `offerTypes(2, 19)` and `features(2, 19, 776)` on `Client`. For dependent options, `dependentOptions($subcategoryId, $parentFeatureId, $optionId)` takes the subcategory ID, parent field ID and selected option ID.

## Map a product

This example assumes whole euros, 999.md option IDs stored as strings and an array of image IDs. Adapt the mapping to the field schema and product attributes. Define rules on the server and include only fields approved for publication.

```php
use Nikba\Nine\Client;
use Nikba\Nine\FeatureMap;
use Nikba\Nine\Publisher;

$api = app(Client::class);
$map = new FeatureMap(2, 19, 776, [
    2  => ['from' => 'price_eur', 'unit' => 'eur'],
    7  => 'marketplace.region_id',
    686 => 'marketplace.type_id',
    12 => fn ($p) => ['ro' => $p->title_ro, 'ru' => $p->title_ru],
    13 => 'description',
    14 => 'nine_image_ids',
    16 => fn ($p) => [$p->seller->verified_phone],
]);

$draft = $map->map($product);
$payload = $api->preview($draft);
```

`preview()` loads the schema and dependent options, checks structure, required fields, common types and units, then returns the payload without publishing. The platform handles special rules, moderation, balance and final validation. To build a listing manually, use `new Advert(2, 19, 776, $features)` from `Nikba\Nine`. Each feature looks like `['id' => '2', 'value' => 100, 'unit' => 'eur']`.

### Images and contacts

Upload each new image once. Store complete IDs including metadata in display order. The documented limit is 1,200 uploads per account per day.

```php
$stream = \Illuminate\Support\Facades\Storage::disk('public')->readStream($photo->path);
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
