<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Nikba\Nine\Advert;
use Nikba\Nine\ApiException;
use Nikba\Nine\Client;
use Nikba\Nine\NineServiceProvider;
use Nikba\Nine\Publisher;
use Orchestra\Testbench\TestCase;

/** Regression tests from the v1.1.0 audit. No actual API or account is needed. */
final class RegressionTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [NineServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['nine.key' => 'fixture', 'nine.account' => 'default', 'nine.catalog_ttl' => 3600, 'nine.lang' => 'ru', 'nine.allow_paid' => true, 'nine.rate_limit' => 100, 'nine.cache_store' => 'array', 'database.default' => 'testing']);
        Http::preventStrayRequests();
    }

    public function test_invalid_values_are_rejected_by_preview(): void
    {
        $cases = [
            ['15', 'upload_videos', ['not-a-url']],
            ['16', 'contacts', ['not-a-phone']],
            ['99', 'location_map_marker', ['lat' => 120, 'lon' => 250]],
        ];
        $accepted = [];
        Http::fakeSequence()->push(['features_groups' => [['features' => array_map(fn ($case) => ['id' => $case[0], 'type' => $case[1]], $cases)]]]);
        foreach ($cases as [$id,$type,$value]) {
            try {
                app(Client::class)->preview(new Advert(2, 19, 776, [compact('id', 'value')]));
                $accepted[] = $type;
            } catch (InvalidArgumentException $e) {
            }
        }
        $this->assertSame([], $accepted);
    }

    public function test_edit_input_with_numeric_id(): void
    {
        Http::fakeSequence()->push(['featuresGroups' => [['feature' => [['id' => 12, 'value' => 'Old']]]]])->push(['success' => true]);
        $c = app(Client::class);
        $id = $c->advertFeatures('42')['featuresGroups'][0]['feature'][0]['id'];
        try {
            $c->update('42', [['id' => $id, 'value' => 'New']]);
        } catch (InvalidArgumentException $e) {
            $this->fail($e->getMessage());
        }
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->method() === 'PATCH' && $request['features'][0]['id'] === '12');
    }

    public function test_split_title_format_documented_by_999(): void
    {
        Http::fakeSequence()->push(['features_groups' => [['features' => [['id' => '12', 'type' => 'textbox_text', 'required' => true], ['id' => '13', 'type' => 'textarea_text']]]]]);
        $fields = [];
        foreach ([1336, 1337, 1338, 1339] as $id) {
            $fields[] = ['id' => (string) $id, 'value' => 'Demo'.$id];
        }
        try {
            $payload = app(Client::class)->preview(new Advert(2, 19, 776, $fields));
            $this->assertSame([['id' => '12', 'value' => ['ru' => 'Demo1336', 'ro' => 'Demo1337']], ['id' => '13', 'value' => ['ru' => 'Demo1338', 'ro' => 'Demo1339']]], $payload['features']);
        } catch (InvalidArgumentException $e) {
            $this->fail($e->getMessage());
        }
        Http::assertSentCount(1);
    }

    public function test_empty_refresh_does_not_resurrect_removed_options(): void
    {
        Http::fakeSequence()->push(['options' => [['id' => '10']]])->push(['options' => []])->push(['options' => []]);
        $c = app(Client::class);
        $c->dependentOptions(19, 5, 1);
        $c->freshCatalog()->dependentOptions(19, 5, 1);
        $this->assertSame([], $c->dependentOptions(19, 5, 1)['options']);
    }

    public function test_malformed_get_response(): void
    {
        Http::fakeSequence()->push(['unrelated' => true]);
        $this->expectException(ApiException::class);
        app(Client::class)->cash();
    }

    public function test_one_remote_listing_cannot_be_linked_to_two_products_by_accident(): void
    {
        foreach (glob(__DIR__.'/../database/migrations/*.php') as $file) {
            (require $file)->up();
        }
        foreach (['p1', 'p2'] as $source) {
            DB::table('nine_publications')->insert(['account' => 'default', 'source' => $source, 'reference' => hash('sha256', json_encode(['default', $source])), 'catalog' => '2/19/776', 'advert_id' => $source === 'p1' ? '42' : null]);
        }
        Http::fakeSequence()->push(['id' => '42', 'offer_type' => 776, 'categories' => ['category' => ['id' => '2'], 'subcategory' => ['id' => '19']]]);
        try {
            app(Publisher::class)->reconcile('p2', '42');
        } catch (LogicException $e) {
        }
        $this->assertSame(1, DB::table('nine_publications')->where('advert_id', '42')->count());
    }

    public function test_standard_feature_shapes_and_translations(): void
    {
        $examples = [
            ['12', 'textbox_text', ['ro' => 'Titlu', 'ru' => 'Заголовок']],
            ['13', 'textarea_text', "First\nSecond"],
            ['64', 'textbox_numeric', 0],
            ['2', 'textbox_numeric_measurement', 100],
            ['78', 'check_box', false],
            ['7', 'drop_down_options', '123'],
            ['14', 'upload_images', ['img.jpg?metadata=example']],
            ['15', 'upload_videos', ['https://example.org/demo']],
            ['16', 'contacts', ['without_number' => true, 'phone_numbers' => []]],
            ['99', 'location_map_marker', ['lat' => 47.0, 'lon' => 28.8, 'bearing' => 0, 'pitch' => 0, 'zoom' => 12]],
        ];
        $fields = $input = [];
        foreach ($examples as [$id,$type,$value]) {
            $fields[] = compact('id', 'type') + ['required' => true, 'options' => [['id' => '123']], 'units' => ['eur']];
            $input[] = compact('id', 'value') + ($id === '2' ? ['unit' => 'eur'] : []);
        }
        Http::fakeSequence()->push(['features_groups' => [['features' => $fields]]]);
        $this->assertSame($input, app(Client::class)->preview(new Advert(2, 19, 776, $input))['features']);
        Http::assertSentCount(1);
    }

    public function test_explicit_id_conversion_and_ru_language_for_reads(): void
    {
        Http::fakeSequence()->push(['featuresGroups' => [['feature' => [['id' => 12, 'value' => 'Old']]]]])->push(['success' => true]);
        $c = app(Client::class);
        $id = $c->advertFeatures('42')['featuresGroups'][0]['feature'][0]['id'];
        $c->update('42', [['id' => (string) $id, 'value' => 'New']]);
        Http::assertSent(fn ($r) => $r->method() === 'GET' && $r['lang'] === 'ru');
        Http::assertSent(fn ($r) => $r->method() === 'PATCH' && $r['features'][0]['id'] === '12');
    }
}
