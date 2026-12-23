<?php

use Illuminate\Support\Facades\Http;
use Nikba\Nine\Advert;
use Nikba\Nine\ApiException;
use Nikba\Nine\Client;
use Nikba\Nine\FeatureMap;
use Nikba\Nine\NineServiceProvider;
use Nikba\Nine\Publisher;
use Orchestra\Testbench\TestCase;

final class IntegrationTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [NineServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['nine.key' => 'fake-key', 'nine.allow_paid' => true, 'database.default' => 'testing']);
        foreach (glob(__DIR__.'/../database/migrations/*.php') as $migration) {
            (require $migration)->up();
        }
        Http::preventStrayRequests();
    }

    private function schema(): array
    {
        return ['features_groups' => [['features' => [
            ['id' => '12', 'type' => 'textbox_text', 'required' => true],
            ['id' => '2', 'type' => 'textbox_numeric_measurement', 'units' => ['eur']],
            ['id' => '5', 'type' => 'drop_down_options', 'options' => [['id' => '34']]],
            ['id' => '7', 'type' => 'drop_down_options', 'depends_on' => '5'],
        ]]]];
    }

    private function draft(): Advert
    {
        return new Advert(2, 19, 776, [['id' => '12', 'value' => ['ro' => 'Titlu', 'ru' => 'Заголовок']], ['id' => '2', 'value' => 100, 'unit' => 'eur']]);
    }

    public function test_sync_creates_once_then_patches(): void
    {
        Http::fakeSequence()->push($this->schema())->push(['advert' => ['id' => '123']])->push(['success' => true]);
        $publisher = app(Publisher::class);
        $this->assertSame('123', $publisher->sync('product:5', $this->draft()));
        config(['nine.allow_paid' => false]);
        $this->assertSame('123', app(Publisher::class)->sync('product:5', $this->draft()));
        Http::assertSentCount(3);
        Http::assertSent(fn ($r) => $r->method() === 'POST' && $r->url() === 'https://partners-api.999.md/adverts' && $r->data() === $this->draft()->payload() && $r->hasHeader('Authorization', 'Basic '.base64_encode('fake-key:')));
        Http::assertSent(fn ($r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/adverts/123?lang=ro') && $r->data() === ['features' => $this->draft()->features]);
    }

    public function test_uncertain_result_blocks_another_charge(): void
    {
        Http::fakeSequence()->push($this->schema())->push([], 502);
        try {
            app(Publisher::class)->sync('p', $this->draft());
            $this->fail();
        } catch (ApiException $e) {
            $this->assertSame(502, $e->status);
        }
        $this->assertDatabaseHas('nine_publications', ['source' => 'p', 'advert_id' => null]);
        $this->expectExceptionMessage('Publication pending');
        app(Publisher::class)->sync('p', $this->draft());
    }

    public function test_explicit_rejection_releases_reservation(): void
    {
        Http::fakeSequence()->push($this->schema())->push(['error' => ['reason' => 'insufficient_funds', 'message' => 'Insufficient funds', 'errors' => null]], 400);
        try {
            app(Publisher::class)->sync('p', $this->draft());
            $this->fail();
        } catch (ApiException $e) {
            $this->assertSame('insufficient_funds', $e->reason);
        }
        $this->assertDatabaseCount('nine_publications', 0);
    }

    public function test_disabled_by_configuration(): void
    {
        config(['nine.allow_paid' => false]);
        $this->expectExceptionMessage('Paid 999.md operations disabled');
        app(Publisher::class)->sync('p', $this->draft());
    }

    public function test_catalog_command(): void
    {
        Http::fake(['*/features*' => Http::response($this->schema())]);
        $this->artisan('nine:catalog 2 19 776')->assertSuccessful();
        Http::assertSent(fn ($r) => $r->data() == ['category_id' => 2, 'subcategory_id' => 19, 'offer_type' => 776, 'lang' => 'ro']);
    }

    public function test_dependent_option_preview(): void
    {
        Http::fakeSequence()->push($this->schema())->push(['options' => [['id' => '45']]]);
        $draft = new Advert(2, 19, 776, [...$this->draft()->features, ['id' => '5', 'value' => '34'], ['id' => '7', 'value' => '45']]);
        $this->assertSame($draft->payload(), app(Client::class)->preview($draft));
        Http::assertSent(fn ($r) => $r->method() === 'GET' && str_contains($r->url(), '/dependent_options?') && $r['parent_option_id'] == 34 && $r['dependency_feature_id'] == 5);
    }

    public function test_invalid_unit_stops_before_reservation(): void
    {
        Http::fakeSequence()->push($this->schema());
        $features = $this->draft()->features;
        $features[1]['unit'] = 'kg';
        try {
            app(Publisher::class)->sync('p', new Advert(2, 19, 776, $features));
            $this->fail();
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('feature 2', $e->getMessage());
        }
        $this->assertDatabaseCount('nine_publications', 0);
        Http::assertSentCount(1);
    }

    public function test_upload_and_visibility(): void
    {
        Http::fakeSequence()->push(['image_id' => 'pic.jpg?metadata=x'])->push(['success' => true]);
        $client = app(Client::class);
        $this->assertSame('pic.jpg?metadata=x', $client->upload('contents', 'pic.jpg'));
        $client->visibility('123', false);
        Http::assertSent(fn ($r) => $r->hasFile('file', 'contents', 'pic.jpg'));
        Http::assertSent(fn ($r) => $r->method() === 'PUT' && $r['access_policy'] === 'private');
    }

    public function test_null_is_only_allowed_for_original_price(): void
    {
        Http::fakeSequence()->push(['success' => true]);
        app(Client::class)->update('123', [['id' => '1640', 'value' => null]]);
        $this->expectException(InvalidArgumentException::class);
        app(Client::class)->update('123', [['id' => '2', 'value' => null, 'unit' => 'eur']]);
    }

    public function test_mapping_preserves_zero_and_false(): void
    {
        $map = new FeatureMap(2, 19, 776, [
            2 => ['from' => 'price.amount', 'unit' => fn ($item) => strtolower($item['price']['currency'])],
            78 => 'enabled',
            14 => ['from' => 'images', 'optional' => true],
        ]);
        $draft = $map->map(['price' => ['amount' => 0, 'currency' => 'EUR'], 'enabled' => false]);
        $this->assertSame([['id' => '2', 'value' => 0, 'unit' => 'eur'], ['id' => '78', 'value' => false]], $draft->features);
    }

    public function test_reconcile_after_missing_id_does_not_post_again(): void
    {
        Http::fakeSequence()->push($this->schema())->push(['advert' => []])->push([
            'id' => '123', 'categories' => ['category' => ['id' => '2'], 'subcategory' => ['id' => '19']], 'offer_type' => 776,
        ]);
        $publisher = app(Publisher::class);
        try {
            $publisher->sync('p', $this->draft());
            $this->fail();
        } catch (ApiException $e) {
            $this->assertSame('invalid_response', $e->reason);
        }
        $publisher->reconcile('p', '123');
        $this->assertDatabaseHas('nine_publications', ['source' => 'p', 'advert_id' => '123']);
        Http::assertSentCount(3);
    }

    public function test_republish_disabled(): void
    {
        config(['nine.allow_paid' => false]);
        $this->expectExceptionMessage('Paid 999.md operations disabled');
        app(Client::class)->republish('123');
    }

    public function test_throttled_create_does_not_leave_pending_reservation(): void
    {
        config(['nine.rate_limit' => 1]);
        Http::fakeSequence()->push($this->schema());
        try {
            app(Publisher::class)->sync('product:42', $this->draft());
            $this->fail();
        } catch (ApiException $e) {
            $this->assertSame('local_rate_limit', $e->reason);
        }
        Http::assertSentCount(1);
        $this->assertDatabaseCount('nine_publications', 0);
    }

    public function test_skill_installation_targets(): void
    {
        $codex = NineServiceProvider::pathsToPublish(NineServiceProvider::class, 'nine-skill-codex');
        $claude = NineServiceProvider::pathsToPublish(NineServiceProvider::class, 'nine-skill-claude');
        $this->assertSame([base_path('.agents/skills/laravel-999')], array_values($codex));
        $this->assertSame([base_path('.claude/skills/laravel-999/SKILL.md')], array_values($claude));
        $this->assertFileEquals(array_key_first($codex).'/SKILL.md', array_key_first($claude));
        $this->assertFileExists(array_key_first($codex).'/agents/openai.yaml');
    }
}
