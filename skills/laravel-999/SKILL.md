---
name: laravel-999
description: Integrate nikba/laravel-999 into Laravel 12 or 13 apps. Use for 999.md catalog discovery, Eloquent mapping, previews, uploads, importing existing adverts, Eloquent sync, queues, bulk processing, history, paid promotions, CRM chat and webhook setup, and troubleshooting duplicate listings or HTTP 429 errors.
---

# Integrate the 999.md Partners API

Work in the consuming Laravel project. Respond in the developer's language. Inspect the installed package version, application models, casts, storage, policies, tenant scope and test conventions relevant to the request. Keep application code outside `vendor/`. Read the installed guide at `vendor/nikba/laravel-999/README.md` (RO), `README.ru.md` or `README.en.md` for version-specific signatures. When working in the package repository, use the root guides.

## Set up only what the integration needs

- Check `composer show nikba/laravel-999` and `php artisan --version`. If missing and the task includes installation, run `composer require nikba/laravel-999:^1.3.0`. Laravel auto-discovers the provider. Use `php artisan vendor:publish --tag=nine-config` if custom configuration is needed. Preserve existing settings.
- Document empty `NINE_API_KEY`, stable `NINE_ACCOUNT`, `NINE_LANG=ro` or `ru`, and `NINE_ALLOW_PAID=false` in the app's environment template. Read credentials from server configuration. Never print secrets, log Authorization headers, or include tokens in fixtures, code, job payloads or chat. The key is the Basic Auth username with an empty password. The local account alias is separate.
- For persistent synchronization, publish `nine-migrations` and inspect pending migrations before applying them in the intended environment. Preview-only integration needs no publication table. For multiple accounts bind a separate client per tenant with the correct key and account alias. Avoid changing shared configuration inside long-lived workers.

For upgrades to 1.1.1, pause sync workers before applying the new unique index. Republish `nine-migrations` without overwriting customized migrations. Check the app's table prefix and inspect duplicate non-null links before migrating.

```sql
SELECT account, advert_id, COUNT(*) AS links
FROM nine_publications
WHERE advert_id IS NOT NULL
GROUP BY account, advert_id
HAVING COUNT(*) > 1
```

If conflicts exist, preserve the rows and ask the operator to identify the correct product. Reconciliation rejects an ID already linked in that account. Multiple pending rows are valid. After upgrading, compare any project skill copy with the bundled skill before replacing it.

## Discover and map

Use authorized catalog reads or supplied fixtures. Run `php artisan nine:catalog`, then append the actual category ID, subcategory ID and offer type ID one at a time. Add `--fresh` on 1.1+ to refresh stale data. For a 404, recheck the offer types for that subcategory. Never assume an example combination applies to the developer's product.

Read `features_groups[].features[]` from the creation schema. The editor uses `featuresGroups[].feature[]` with integer IDs. Version 1.1.1 accepts these and sends strings. Extract only the ID and changed value plus unit if required. Avoid sending the full editor object. Inspect required flags, types, units and options. Resolve dependent choices with `Client::dependentOptions` on an instance, passing subcategory, parent feature ID and selected parent option ID. Keep 999.md option IDs as strings. Local primary keys may differ.

Build a small application mapper using `Nikba\Nine\FeatureMap` with trusted paths or closures. For example, given a verified price feature 2 and title feature 12, combine these rules with the other required fields from the schema.

```php
$map = new \Nikba\Nine\FeatureMap($categoryId, $subcategoryId, $offerId, [
    2 => ['from' => 'price_mdl', 'unit' => 'mdl'],
    12 => 'title',
] + $otherRules);
$draft = $map->map($product);
$payload = app(\Nikba\Nine\Client::class)->preview($draft);
```

Use integer amounts in the selected unit. Check the app's money convention before converting. Preserve false and zero. Use optional rules for nullable optional fields. Verify image IDs and verified phone numbers. Uploading sends data externally and consumes quota. For a read-only preview use existing IDs or fixtures. Persist the entire returned image ID per account and image revision. Omitted PATCH fields keep their previous values. Empty contacts hide the number.

On 1.1.1+, use 12 and 13 with translated values or separate IDs 1336/1337 (RU/RO title) and 1338/1339 (RU/RO description). Never mix both forms for one field. Test transformations without sending writes via `Advert::normalize($changes, patch: true)`. Use HTTP(S) video URLs, 7–15 phone digits with an optional leading plus, latitude within ±90 and longitude within ±180. An empty refreshed option list replaces previous choices. Stop on `invalid_response` even for HTTP 200. Never substitute a default account balance or empty catalog for malformed data.

## Synchronize safely

Keep preview and mutation paths separate. Use the project's policies and validate tenant ownership. Only perform live writes when the user authorizes the action and target. Creation and republication incur charges. Leave paid operations off during setup and tests.

- Use `app(\Nikba\Nine\Publisher::class)->sync($source, $draft)` after transaction commit. Use a stable source such as tenant, model type and immutable primary key. Changing it can create another paid listing. The first sync creates, later syncs patch. Before enabling paid sync, check for manually published listings missing a local link. Reconciliation only works for pending reservations. A direct `create()` bypasses tracking.
- Do not replay a paid request after an ambiguous response. When a pending reservation has a null advert ID, verify the worker has stopped and identify the exact remote listing before using `reconcile($source, $id)`. Never guess from the title alone. Do not remove a reservation just to unblock a job.
- For 1.1+, use a shared lock-capable cache across workers. Catch `Nikba\Nine\ApiException` with status 429 and defer reads by `retryAfter` seconds. Never loop on 429. Avoid automatic job retries of paid actions.

## Import and automation in 1.3.0+

- Pause sync workers, publish `nine-migrations` without forcing overwrites and review pending migrations. The third migration adds inventory, history, a payload fingerprint and visibility tracking. Old links receive a full mapped update on their first sync. Refresh cached configuration and restart workers after deployment.
- Inspect `nine:import --page=1` or `nine:import --all` when authorized to read and store listing summaries. This updates local inventory without publishing products or linking by title. Verify the exact source, account and remote ID before `nine:import --source=product:42 --id=123456789`. Link existing adverts before enabling any creates. Keep `reconcile()` for pending reservations.
- Adapt `vendor/nikba/laravel-999/examples/ProductAdapter.php`. Bind `SyncAdapter` or set `NINE_ADAPTER`. Stream stable source keys from `sources()` and fetch fresh scoped data in `resolve()`. Return an Advert for updates, SyncAction::Skip for unknown or ineligible records and SyncAction::Hide only for an explicit stock or visibility rule. Do not publish, upload, save the model or trigger recursive events from the adapter. Automatic restore applies only after a confirmed hide by the package.
- For opt-in Eloquent synchronization add `SyncsWithNine` and `nineSource(): string` to the model. Enable `NINE_AUTO_SYNC` only when authorized. Queued saves dispatch after commit. Deletes, pivot changes and mass SQL updates may need explicit dispatch. For periodic runs use Laravel's scheduler with `nine:sync --all --queue` only when requested. Avoid double scheduling.
- Use `SyncManager::run` on an instance for one source and `bulk` for iterables. The manager skips unlinked sources by default. `--create` plus paid permission can charge once per new source. Avoid unattended paid creates. `--force` sends unchanged local data. Local hashes cannot detect remote edits. Do not infer a completed batch from the dispatched count.
- Choose an asynchronous queue, shared lock-capable cache, stable account context and a worker listening on `NINE_QUEUE`. Allow for network timeouts and local pacing. The worker must resolve the same account as the submitting process. Use `nine:history --batch=UUID` or `--source=KEY` to inspect attempts. Keep raw API data and contact details out of history and keys. Direct Client operations are outside this history. A create marked `uncertain` needs operator reconciliation before any retry.
- Test repeat imports, link conflicts, disabled paid operations, unchanged saves, transaction rollback, hide/restore, partial batch failure and uncertain outcomes using isolated storage and HTTP fakes.

## Promotions and CRM in 1.2.0+

Use the installed guide for arguments and allowed values. Read the advert and relevant settings before changing promotions. Confirm the target and scope of any live activation, including price, duration, recurring fees and renewal. Do not enable paid calls for a test. The local paid flag does not cancel services already running.

- Read `autorepublisher($id)`. Enable `setAutorepublisher` with lowercase weekdays and at least one enabled time slot after checking the time zone. Each run costs money. Pass false to stop.
- Use `label` to inspect availability and price before `applyLabel`. Choose 1, 3 or 7 days. Use `removeLabel` to stop.
- Check `boosterSettings` and verify a public advert without an active package. `setBoosterSettings` starts or resumes promotion. Use integer bani, 100–700 per click and at least 1000 daily. On 500, keep the prior state unknown and avoid starting another campaign. Use `pauseBooster` to pause.
- `startPackage` purchases lite, plus or turbo. Keep autoRenew false unless recurring renewal is explicitly requested.
- CRM writes are independent of the paid flag. Only send an authorized message to a verified existing channel with `sendCrmMessage`. Do not retry 403 or 409, or replay uncertain sends.
- One webhook per business account. Read `crmWebhook` before changing it. A 404 can indicate no webhook. Use `createCrmWebhook` for a new approved HTTPS destination and select chat and/or event. `updateCrmWebhook` replaces the full object. Preserve the masked credentials returned by GET unless replacement or removal was requested. An empty string clears the secret. `deleteCrmWebhook` expects HTTP 204. Keep credentials, URLs and message content out of logs.
- The host app handles incoming HTTP POSTs. Verify the intended account and authenticate the request using the integration's agreed mechanism before processing. Validate event_type, user_id, timestamp and data. For chat use data.channel_id and an authorized sender identity. For account events allow a missing ad_id. Separate webhook ingestion from outgoing replies and prevent duplicate processing.

## Verify and deliver

Use Laravel HTTP fakes with `Http::preventStrayRequests()`, a separate test database and an isolated array cache. Cover the actual model mapping, missing required values and permissions. Assert that preview sends only GET requests. For sync, fake an `advert.id` creation response and a subsequent `success: true` update, then assert one POST and one PATCH. Test 429 and uncertain outcomes when implementing jobs. Run focused tests and list the changed files, deployment settings, unverified assumptions and any live actions separately.
