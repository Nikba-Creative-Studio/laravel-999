<?php

use Illuminate\Support\Facades\Http;
use Nikba\Nine\ApiException;
use Nikba\Nine\Client;
use Nikba\Nine\FeatureMap;
use Nikba\Nine\NineServiceProvider;
use Orchestra\Testbench\TestCase;

final class TrafficTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [NineServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['nine.key' => 'fake', 'nine.allow_paid' => true, 'nine.cache_store' => 'array', 'nine.rate_limit' => 20]);
        Http::preventStrayRequests();
        $this->freezeTime();
    }

    public function test_catalog_ttl_and_refresh_across_instances(): void
    {
        config(['nine.catalog_ttl' => 60]);
        Http::fakeSequence()->push(['categories' => [['id' => '1']]])->push(['categories' => [['id' => '2']]])->push(['categories' => [['id' => '3']]]);
        $client = app(Client::class);
        $this->assertSame([['id' => '1']], $client->categories()['categories']);
        $this->assertSame([['id' => '1']], app(Client::class)->categories()['categories']);
        $this->artisan('nine:catalog --fresh')->assertSuccessful();
        $this->assertSame([['id' => '2']], $client->categories()['categories']);
        $this->travel(61)->seconds();
        $this->assertSame([['id' => '3']], $client->categories()['categories']);
        Http::assertSentCount(3);
    }

    public function test_keys_separate_language_account_token_and_options(): void
    {
        Http::fake(fn () => Http::response(['options' => [['id' => '1']]]));
        foreach ([[], ['nine.lang' => 'ru'], ['nine.key' => 'other'], ['nine.account' => 'second']] as $change) {
            config($change);
            $client = app(Client::class);
            $client->dependentOptions(19, 5, 34);
            $client->dependentOptions(19, 5, 34);
            $client->dependentOptions(19, 5, 35);
        }
        Http::assertSentCount(8);
    }

    public function test_account_endpoints_always_read_live(): void
    {
        Http::fake(fn () => Http::response(['cash' => 0, 'phone_numbers' => [], 'adverts' => [], 'id' => '123', 'featuresGroups' => []]));
        $client = app(Client::class);
        for ($i = 0; $i < 2; $i++) {
            $client->cash();
            $client->phoneNumbers();
            $client->adverts();
            $client->advert('123');
            $client->advertFeatures('123');
        }
        Http::assertSentCount(10);
    }

    public function test_error_is_not_cached_and_ttl_zero_disables_cache(): void
    {
        Http::fakeSequence()->push(['error' => ['reason' => 'not_found']], 404)->push(['offer_types' => [['id' => '1']]])->push(['offer_types' => [['id' => '2']]]);
        try {
            app(Client::class)->offerTypes(270, 1401);
            $this->fail();
        } catch (ApiException $e) {
            $this->assertSame(404, $e->status);
        }
        $this->assertSame([['id' => '1']], app(Client::class)->offerTypes(270, 1401)['offer_types']);
        config(['nine.catalog_ttl' => 0]);
        $this->assertSame([['id' => '2']], app(Client::class)->offerTypes(270, 1401)['offer_types']);
    }

    public function test_window_is_shared_across_languages_but_not_accounts(): void
    {
        config(['nine.rate_limit' => 2, 'nine.rate_window' => 10]);
        Http::fake(fn () => Http::response(['categories' => [['id' => '1']], 'cash' => 0, 'success' => true]));
        $client = app(Client::class);
        $client->categories();
        $client->categories();
        $this->travel(4)->seconds();
        $client->cash();
        config(['nine.lang' => 'ru']);
        try {
            app(Client::class)->republish('123');
            $this->fail();
        } catch (ApiException $e) {
            $this->assertSame('local_rate_limit', $e->reason);
            $this->assertSame(6, $e->retryAfter);
        }
        config(['nine.account' => 'other']);
        app(Client::class)->cash();
        $this->travel(6)->seconds();
        $client->cash();
        Http::assertSentCount(4);
        Http::assertNotSent(fn ($r) => $r->method() === 'POST');
    }

    public function test_non_json_429_pauses_requests_without_replaying_paid_action(): void
    {
        Http::fakeSequence()->push(['categories' => [['id' => '1']]])->push('Too many requests', 429, ['Retry-After' => '22'])->push(['cash' => 5]);
        $client = app(Client::class);
        $client->categories();
        try {
            $client->republish('123');
            $this->fail();
        } catch (ApiException $e) {
            $this->assertSame(429, $e->status);
            $this->assertSame(22, $e->retryAfter);
        }
        $this->travel(5)->seconds();
        $this->assertSame([['id' => '1']], $client->categories()['categories']);
        try {
            app(Client::class)->cash();
            $this->fail();
        } catch (ApiException $e) {
            $this->assertSame('cooldown', $e->reason);
            $this->assertSame(17, $e->retryAfter);
        }
        $this->travel(17)->seconds();
        $this->assertSame(5, $client->cash()['cash']);
        Http::assertSentCount(3);
    }

    public function test_retry_after_date_and_missing_header(): void
    {
        $this->travelTo(now()->startOfSecond());
        Http::fakeSequence()->push([], 429, ['Retry-After' => now()->addSeconds(30)->toRfc7231String()])->push([], 429);
        foreach ([30, 10] as $seconds) {
            try {
                app(Client::class)->cash();
                $this->fail();
            } catch (ApiException $e) {
                $this->assertSame($seconds, $e->retryAfter);
            }
            $this->travel($seconds)->seconds();
        }
    }

    public function test_documented_mapping_previews_the_verified_required_fields(): void
    {
        $fields = [
            ['id' => '7', 'type' => 'drop_down_options', 'options' => [['id' => '101']]],
            ['id' => '2', 'type' => 'textbox_numeric_measurement', 'units' => ['mdl', 'eur', 'usd']],
            ['id' => '686', 'type' => 'drop_down_options', 'options' => [['id' => '202']]],
            ['id' => '12', 'type' => 'textbox_text'],
            ['id' => '14', 'type' => 'upload_images'],
        ];
        $schema = array_map(fn ($field) => $field + ['required' => true], $fields);
        $schema[] = ['id' => '13', 'type' => 'textarea_text'];
        $schema[] = ['id' => '16', 'type' => 'contacts'];
        Http::fakeSequence()->push(['features_groups' => [['features' => $schema]]]);
        $map = new FeatureMap(2, 19, 776, [
            2 => ['from' => 'price_eur', 'unit' => 'eur'],
            7 => 'marketplace.region_id',
            686 => 'marketplace.type_id',
            12 => fn ($p) => ['ro' => $p->title_ro, 'ru' => $p->title_ru],
            13 => 'description',
            14 => 'nine_image_ids',
            16 => fn ($p) => [$p->seller->verified_phone],
        ]);
        $product = (object) ['price_eur' => 10, 'marketplace' => ['region_id' => '101', 'type_id' => '202'], 'title_ro' => 'Titlu', 'title_ru' => 'Заголовок', 'description' => 'Demo', 'nine_image_ids' => ['demo.jpg'], 'seller' => (object) ['verified_phone' => '37300000000']];
        $draft = $map->map($product);
        $client = app(Client::class);
        $this->assertSame($draft->payload(), $client->preview($draft));
        $product->nine_image_ids = [];
        try {
            $client->preview($map->map($product));
            $this->fail();
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('feature 14', $e->getMessage());
        }
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'GET');
    }
}
