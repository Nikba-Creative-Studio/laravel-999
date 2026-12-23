<?php

use Illuminate\Support\Facades\Http;
use Nikba\Nine\Advert;
use Nikba\Nine\Client;
use Nikba\Nine\NineServiceProvider;
use Orchestra\Testbench\TestCase;

/** Optional Swagger compatibility check. No actual API or account is needed. */
final class ContractAuditTest extends TestCase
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

    public function test_operations_against_swagger(): void
    {
        $file = getenv('NINE_SPEC');
        if (! $file) {
            $this->markTestSkipped('Point NINE_SPEC at the downloaded Swagger JSON');
        }
        $spec = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $schema = ['features_groups' => [['features' => [['id' => '12', 'type' => 'textbox_text', 'required' => true]]]]];
        Http::fake(fn () => Http::response($schema + ['categories' => [], 'subcategories' => [], 'offer_types' => [], 'options' => [], 'cash' => 0, 'phone_numbers' => [], 'adverts' => [], 'id' => '42', 'featuresGroups' => [], 'advert' => ['id' => '42'], 'success' => true, 'image_id' => 'image.jpg']));
        $c = app(Client::class);
        $c->categories();
        $c->subcategories(2);
        $c->offerTypes(2, 19);
        $c->dependentOptions(19, 5, 100);
        $c->cash();
        $c->phoneNumbers();
        $c->adverts(2, 50, ['hidden', 'public']);
        $c->advert('42');
        $c->advertFeatures('42');
        $c->upload('image', 'image.jpg');
        $draft = new Advert(2, 19, 776, [['id' => '12', 'value' => 'Demo']]);
        $c->create($draft);
        $c->update('42', $draft->features);
        $c->visibility('42', false);
        $c->republish('42');
        $covered = [];
        $langs = [];
        foreach (Http::recorded() as [$r]) {
            $this->assertTrue($r->hasHeader('Authorization', 'Basic '.base64_encode('fixture:')));
            $this->assertStringStartsWith('https://'.$spec['host'].'/', $r->url());
            $path = str_replace(['/adverts/42', '/categories/2', '/subcategories/19'], ['/adverts/{adId}', '/categories/{categoryID}', '/subcategories/{subcategoryID}'], parse_url($r->url(), PHP_URL_PATH));
            $operation = $spec['paths'][$path][strtolower($r->method())] ?? null;
            $this->assertNotNull($operation, $path);
            $key = $r->method().' '.$path;
            $covered[$key] = true;
            parse_str(parse_url($r->url(), PHP_URL_QUERY) ?? '', $query);
            foreach ($operation['parameters'] ?? [] as $p) {
                if ($p['name'] === 'lang' && ($query['lang'] ?? null) !== 'ru') {
                    $langs[] = $key;
                }
                if (! ($p['required'] ?? false)) {
                    continue;
                }
                if ($p['in'] === 'query') {
                    $this->assertArrayHasKey($p['name'], $query);
                }
                if ($p['in'] === 'formData') {
                    $this->assertTrue($r->hasFile($p['name']));
                }
                if ($p['in'] === 'body') {
                    $definition = basename($p['schema']['$ref']);
                    $this->assertEqualsCanonicalizing(array_keys($spec['definitions'][$definition]['properties']), array_keys($r->data()));
                }
            }
            if ($key === 'GET /adverts') {
                $this->assertSame('hidden,public', $query['states']);
            }
        }
        $missing = [];
        foreach ($spec['paths'] as $path => $operations) {
            foreach ($operations as $method => $op) {
                $key = strtoupper($method).' '.$path;
                if (! isset($covered[$key])) {
                    $missing[] = $key;
                }
            }
        }
        fwrite(STDOUT, json_encode(['covered' => count($covered), 'missing' => $missing, 'lang_missing' => $langs], JSON_UNESCAPED_SLASHES).PHP_EOL);
        $this->assertSame([], $langs);
        $this->assertCount(15, $covered);
    }
}
