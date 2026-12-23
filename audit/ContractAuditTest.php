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
        $hook = ['crm_type' => 'generic', 'events' => ['chat'], 'hook_url' => 'https://example.org/hook', 'credentials' => '***'];
        $ok = ['success' => true];
        Http::fakeSequence()
            ->push(['categories' => []])->push(['subcategories' => []])->push(['offer_types' => []])
            ->push(['options' => []])->push(['cash' => 0])->push(['phone_numbers' => []])
            ->push(['adverts' => []])->push(['id' => '42'])->push(['featuresGroups' => []])
            ->push(['image_id' => 'image.jpg'])->push($schema)->push(['advert' => ['id' => '42']])
            ->push($ok)->push($ok)->push($ok)
            ->push(['enabled' => false, 'schedule' => null])->push($ok + ['action' => 'autorepublisher start'])
            ->push(['available_options' => [], 'settings' => ['state' => 'inactive']])
            ->push(['settings' => ['state' => 'active']])->push(['settings' => ['state' => 'inactive']])
            ->push(['state' => 'inactive', 'ad_id' => '42'])->push($ok)->push($ok)->push($ok)
            ->push(['msg_id' => 123, 'sent_at' => '2026-12-23T12:00:00Z'])
            ->push($hook)->push($hook)->push($hook)->push('', 204);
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
        $c->autorepublisher('42');
        $c->setAutorepublisher('42', true, ['monday' => ['enabled' => true, 'times' => ['10:30']]]);
        $c->label('42');
        $c->applyLabel('42', 5, 7);
        $c->removeLabel('42');
        $c->boosterSettings('42');
        $c->setBoosterSettings('42', 100, 1000, 7);
        $c->pauseBooster('42');
        $c->startPackage('42', 'lite');
        $c->sendCrmMessage('channel', 'sender', 'Message');
        $c->crmWebhook();
        $c->createCrmWebhook('generic', ['chat'], $hook['hook_url'], 'test');
        $c->updateCrmWebhook('generic', ['chat'], $hook['hook_url'], $hook['credentials']);
        $c->deleteCrmWebhook();
        $covered = [];
        $langs = [];
        foreach (Http::recorded() as [$r,$response]) {
            $this->assertTrue($r->hasHeader('Authorization', 'Basic '.base64_encode('fixture:')));
            $this->assertStringStartsWith('https://'.$spec['host'].'/', $r->url());
            $path = str_replace(['/adverts/42', '/categories/2', '/subcategories/19'], ['/adverts/{adId}', '/categories/{categoryID}', '/subcategories/{subcategoryID}'], parse_url($r->url(), PHP_URL_PATH));
            $operation = $spec['paths'][$path][strtolower($r->method())] ?? null;
            $this->assertNotNull($operation, $path);
            $key = $r->method().' '.$path;
            $this->assertArrayHasKey($response->status(), $operation['responses'], $key);
            $covered[$key] = true;
            parse_str(parse_url($r->url(), PHP_URL_QUERY) ?? '', $query);
            $allowed = array_column(array_filter($operation['parameters'] ?? [], fn ($p) => $p['in'] === 'query'), 'name');
            $this->assertSame([], array_diff(array_keys($query), $allowed), $key);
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
            $allowed = array_column(array_filter($operation['parameters'] ?? [], fn ($p) => $p['in'] === 'query'), 'name');
            $this->assertSame([], array_diff(array_keys($query), $allowed), $key);
            foreach ($operations as $method => $op) {
                $key = strtoupper($method).' '.$path;
                if (! isset($covered[$key])) {
                    $missing[] = $key;
                }
            }
        }
        fwrite(STDOUT, json_encode(['covered' => count($covered), 'missing' => $missing, 'lang_missing' => $langs], JSON_UNESCAPED_SLASHES).PHP_EOL);
        $this->assertSame([], $langs);
        $this->assertSame([], $missing);
        $this->assertCount(29, $covered);
        Http::assertSentCount(29);
    }
}
