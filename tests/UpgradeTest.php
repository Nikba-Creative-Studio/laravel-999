<?php

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Nikba\Nine\ApiException;
use Nikba\Nine\Client;
use Nikba\Nine\NineServiceProvider;
use Orchestra\Testbench\TestCase;

final class UpgradeTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [NineServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'testing', 'nine.key' => 'fixture', 'nine.cache_store' => 'array', 'nine.rate_limit' => 100]);
        Http::preventStrayRequests();
        (require glob(__DIR__.'/../database/migrations/*000001*')[0])->up();
    }

    private function link(string $source, ?string $id, string $account = 'a'): void
    {
        DB::table('nine_publications')->insert(['source' => $source, 'reference' => hash('sha256', $source), 'account' => $account, 'catalog' => '2/19/776', 'advert_id' => $id]);
    }

    public function test_duplicate_preflight_preserves_existing_rows(): void
    {
        $this->link('one', '42');
        $this->link('two', '42');
        try {
            (require glob(__DIR__.'/../database/migrations/*000002*')[0])->up();
            $this->fail();
        } catch (LogicException $e) {
            $this->assertStringContainsString('Duplicate 999.md', $e->getMessage());
        }
        $this->assertDatabaseCount('nine_publications', 2);
    }

    public function test_unique_index_allows_pending_and_other_accounts_and_rolls_back(): void
    {
        $this->link('one', '42');
        $migration = require glob(__DIR__.'/../database/migrations/*000002*')[0];
        $migration->up();
        $this->link('two', '42', 'b');
        $this->link('three', null);
        $this->link('four', null);
        try {
            $this->link('five', '42');
            $this->fail();
        } catch (UniqueConstraintViolationException $e) {
            $this->assertDatabaseCount('nine_publications', 4);
        }
        $migration->down();
        $this->link('five', '42');
        $this->assertDatabaseCount('nine_publications', 5);
    }

    public function test_malformed_reads_are_rejected_before_caching(): void
    {
        Http::fakeSequence()->push(['features_groups' => [['features' => [['id' => '7']]]]])->push(['features_groups' => [], 'extra' => true])->push(['id' => '43'])->push(['cash' => 'x'])->push(['adverts' => [null]])->push(['phone_numbers' => [[]]]);
        $api = app(Client::class);
        foreach ([fn () => $api->features(2, 19, 776), fn () => $api->advert('42'), fn () => $api->cash(), fn () => $api->adverts(), fn () => $api->phoneNumbers()] as $i => $read) {
            try {
                $read();
                $this->fail();
            } catch (ApiException $e) {
                $this->assertSame('invalid_response', $e->reason);
            }
            if ($i === 0) {
                $this->assertTrue($api->features(2, 19, 776)['extra']);
            }
        }
    }

    public function test_patch_normalizes_translations_and_rejects_ambiguity_and_malformed_inputs(): void
    {
        Http::fakeSequence()->push(['success' => true]);
        $api = app(Client::class);
        $api->update('42', [['id' => 1337, 'value' => 'Titlu']]);
        Http::assertSent(fn ($r) => $r['features'] === [['id' => '12', 'value' => ['ro' => 'Titlu']]]);
        foreach ([
            [['id' => 12, 'value' => 'x'], ['id' => 1336, 'value' => 'y']],
            [['id' => 1337, 'value' => 'y'], ['id' => '12', 'value' => 'x']],
            [['id' => 12, 'value' => 'x'], ['id' => '12', 'value' => 'y']],
            [['id' => 16, 'value' => ['without_number' => false, 'phone_numbers' => ['12ABC']]]],
            [['id' => 15, 'value' => ['file:///tmp/demo']]],
            [['id' => 99, 'value' => ['lat' => 45, 'lon' => 181]]],
        ] as $fields) {
            try {
                $api->update('42', $fields);
                $this->fail();
            } catch (InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
        Http::assertSentCount(1);
    }
}
