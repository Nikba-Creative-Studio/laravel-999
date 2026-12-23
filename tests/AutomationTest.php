<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Nikba\Nine\Advert;
use Nikba\Nine\History;
use Nikba\Nine\Importer;
use Nikba\Nine\NineServiceProvider;
use Nikba\Nine\Publisher;
use Nikba\Nine\SyncAction;
use Nikba\Nine\SyncAdapter;
use Nikba\Nine\SyncJob;
use Nikba\Nine\SyncManager;
use Nikba\Nine\SyncsWithNine;
use Orchestra\Testbench\TestCase;

final class DemoCatalog implements SyncAdapter
{
    public array $items = [];

    public function sources(): iterable
    {
        yield from array_keys($this->items);
    }

    public function resolve(string $source): Advert|SyncAction
    {
        return $this->items[$source] ?? throw new LogicException('private-details');
    }
}

final class DemoProduct extends Model
{
    use SyncsWithNine;

    protected $guarded = [];

    public $timestamps = false;

    public function nineSource(): string
    {
        return 'item:'.$this->getKey();
    }
}

final class AutomationTest extends TestCase
{
    private DemoCatalog $catalog;

    protected function getPackageProviders($app): array
    {
        return [NineServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'testing', 'nine.key' => 'fixture', 'nine.account' => 'a', 'nine.cache_store' => 'array', 'nine.rate_limit' => 100, 'nine.allow_paid' => false, 'nine.adapter' => DemoCatalog::class, 'nine.auto_sync' => false]);
        foreach (glob(__DIR__.'/../database/migrations/*.php') as $file) {
            (require $file)->up();
        }
        $this->app->instance(DemoCatalog::class, $this->catalog = new DemoCatalog);
        Http::preventStrayRequests();
    }

    private function remote(string $id = '42', string $state = 'public'): array
    {
        return compact('id', 'state') + ['title' => 'Example', 'price' => ['value' => 20, 'unit' => 'mdl'], 'categories' => ['category' => ['id' => '2'], 'subcategory' => ['id' => '19']], 'offer_type' => 776, 'contacts' => ['hidden-private-data']];
    }

    private function schema(): array
    {
        return ['features_groups' => [['features' => [['id' => '2', 'type' => 'textbox_numeric_measurement', 'units' => ['mdl']]]]]];
    }

    private function draft(int $value = 10): Advert
    {
        return new Advert(2, 19, 776, [['id' => '2', 'value' => $value, 'unit' => 'mdl']]);
    }

    private function linked(string $source = 'p1', string $id = '42'): void
    {
        DB::table('nine_publications')->insert(['reference' => Publisher::reference('a', $source), 'source' => $source, 'account' => 'a', 'catalog' => '2/19/776', 'advert_id' => $id]);
    }

    public function test_import_pages_and_reimport_keep_links_manual(): void
    {
        Http::fakeSequence()->push(['adverts' => [$this->remote()], 'page_size' => 1, 'total' => 2])->push(['adverts' => [$this->remote('43')], 'page_size' => 1, 'total' => 2])->push(['adverts' => [$this->remote('42', 'hidden')], 'total' => 1]);
        $this->artisan('nine:import --all --size=1')->assertSuccessful();
        $this->artisan('nine:import --state=hidden')->assertSuccessful();
        $this->assertDatabaseCount('nine_inventory', 2);
        $this->assertDatabaseCount('nine_publications', 0);
        $this->assertDatabaseHas('nine_inventory', ['state' => 'hidden', 'advert_id' => '42']);
        $this->assertStringNotContainsString('hidden-private-data', app(Importer::class)->inventory()->get()->toJson());
        Http::assertSent(fn ($r) => $r['page'] == 2);
        Http::assertSent(fn ($r) => ($r->data()['states'] ?? null) === 'hidden');
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
    }

    public function test_explicit_link_is_idempotent_rejects_conflicts_and_is_scoped(): void
    {
        Http::fakeSequence()->push($this->remote())->push($this->remote())->push($this->remote())->push($this->remote('43'))->push($this->remote());
        $this->artisan('nine:import --source=p1 --id=42')->assertSuccessful();
        $import = app(Importer::class);
        $import->link('p1', '42');
        foreach ([['p2', '42'], ['p1', '43']] as $args) {
            try {
                $import->link(...$args);
                $this->fail();
            } catch (LogicException $e) {
                $this->assertDatabaseCount('nine_publications', 1);
            }
        }
        config(['nine.account' => 'b']);
        $this->assertSame(0, app(Importer::class)->inventory()->count());
        app(Importer::class)->link('p1', '42');
        $this->assertDatabaseCount('nine_publications', 2);
        $this->assertSame(1, app(History::class)->entries()->count());
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
    }

    public function test_link_does_not_override_pending_create(): void
    {
        $this->linked();
        DB::table('nine_publications')->update(['advert_id' => null]);
        Http::fakeSequence()->push($this->remote());
        $this->expectException(LogicException::class);
        app(Importer::class)->link('p1', '42');
    }

    public function test_manager_is_linked_only_by_default_and_skips_unchanged(): void
    {
        config(['nine.allow_paid' => true]);
        $this->catalog->items['p1'] = $this->draft();
        Http::fakeSequence()->push($this->schema())->push(['advert' => ['id' => '42']])->push(['success' => true])->push(['success' => true]);
        $manager = app(SyncManager::class);
        $this->assertSame('unlinked', $manager->run('p1')['action']);
        Http::assertNothingSent();
        $this->assertSame('create', $manager->run('p1', create: true)['action']);
        $this->assertSame('unchanged', $manager->run('p1')['action']);
        $this->catalog->items['p1'] = $this->draft(20);
        $this->assertSame('update', $manager->run('p1')['action']);
        $this->assertSame('update', $manager->run('p1', force: true)['action']);
        $this->assertDatabaseHas('nine_history', ['action' => 'create', 'advert_id' => '42', 'status' => 'success']);
        Http::assertSentCount(4);
    }

    public function test_out_of_stock_and_recovery_do_not_republish(): void
    {
        $this->linked();
        Http::fakeSequence()->push($this->remote())->push(['success' => true])->push($this->schema())->push(['success' => true])->push(['success' => true]);
        $m = app(SyncManager::class);
        $this->catalog->items['p1'] = SyncAction::Hide;
        $this->assertSame('hide', $m->run('p1')['action']);
        $this->assertSame('unchanged', $m->run('p1')['action']);
        $this->catalog->items['p1'] = $this->draft(55);
        $this->assertSame('restore', $m->run('p1')['action']);
        Http::assertSent(fn ($r) => $r->method() === 'PUT' && $r['access_policy'] === 'private');
        Http::assertSent(fn ($r) => $r->method() === 'PUT' && $r['access_policy'] === 'public');
        Http::assertNotSent(fn ($r) => $r->method() === 'POST');
        $this->assertDatabaseHas('nine_publications', ['hidden_by_sync' => false]);
    }

    public function test_manually_hidden_advert_stays_hidden(): void
    {
        $this->linked();
        Http::fakeSequence()->push($this->remote('42', 'hidden'))->push($this->schema())->push(['success' => true]);
        $m = app(SyncManager::class);
        $this->catalog->items['p1'] = SyncAction::Hide;
        $this->assertSame('skipped', $m->run('p1')['action']);
        $this->catalog->items['p1'] = $this->draft();
        $m->run('p1');
        Http::assertNotSent(fn ($r) => $r->method() === 'PUT');
    }

    public function test_batch_isolates_failures_and_records_sanitized_outcomes(): void
    {
        foreach (['p1', 'p2', 'p3'] as $i => $source) {
            $this->linked($source, (string) ($i + 1));
        }
        $this->catalog->items = ['p2' => $this->draft(), 'p3' => $this->draft()];
        Http::fakeSequence()->push($this->schema())->push(['error' => ['reason' => 'bad_request', 'message' => 'private-details']], 400)->push(['success' => true]);
        $batch = app(SyncManager::class)->bulk(['p1', 'p2', 'p3'], queue: false);
        $this->assertSame(['failed' => 2, 'update' => 1], $batch['counts']);
        $rows = app(History::class)->entries(batch: $batch['batch'])->get();
        $this->assertCount(3, $rows);
        $this->assertStringNotContainsString('private-details', $rows->toJson());
        $this->assertDatabaseHas('nine_history', ['source' => 'p2', 'status' => 'failed', 'http_status' => 400]);
        $this->artisan('nine:history --source=p3')->expectsOutputToContain('p3')->assertSuccessful();
    }

    public function test_queued_batch_does_not_serialize_models_or_tokens(): void
    {
        Queue::fake();
        $this->catalog->items = ['p1' => $this->draft(), 'p2' => SyncAction::Skip];
        $this->artisan('nine:sync --all --queue')->assertSuccessful();
        Queue::assertPushed(SyncJob::class, 2);
        Queue::assertPushed(SyncJob::class, fn ($job) => $job->afterCommit && ! $job->create && $job->batch && ! str_contains(serialize($job), 'fixture') && ! str_contains(serialize($job), 'mdl'));
        Http::assertNothingSent();
    }

    public function test_model_opt_in_after_commit_and_rollback(): void
    {
        Schema::create('demo_products', function (Blueprint $table) {
            $table->id();
            $table->integer('amount');
        });
        config(['queue.default' => 'sync']);
        $p = DemoProduct::create(['amount' => 1]);
        $this->assertDatabaseCount('nine_history', 0);
        config(['nine.auto_sync' => true]);
        DB::beginTransaction();
        $p->update(['amount' => 2]);
        $this->assertDatabaseCount('nine_history', 0);
        DB::rollBack();
        $this->assertDatabaseCount('nine_history', 0);
        DB::transaction(fn () => $p->update(['amount' => 3]));
        $this->assertDatabaseHas('nine_history', ['source' => 'item:1', 'action' => 'unlinked']);
        Http::assertNothingSent();
    }

    public function test_job_defers_rate_limited_updates_and_blocks_wrong_account(): void
    {
        $this->linked();
        $this->catalog->items['p1'] = $this->draft();
        Http::fakeSequence()->push([], 429, ['Retry-After' => 17]);
        $job = new SyncJob('a', 'p1');
        $job->withFakeQueueInteractions();
        $job->handle(app(SyncManager::class));
        $job->assertReleased(17);
        $this->assertSame(1, (new SyncJob('a', 'p1', true))->tries());
        $this->expectExceptionMessage('account mismatch');
        (new SyncJob('b', 'p1'))->handle(app(SyncManager::class));
    }

    public function test_unknown_paid_result_stays_reserved_and_never_replays(): void
    {
        config(['nine.allow_paid' => true]);
        $this->catalog->items['p1'] = $this->draft();
        Http::fakeSequence()->push($this->schema())->push([], 502);
        $m = app(SyncManager::class);
        $r = $m->bulk(['p1', 'p1'], queue: false, create: true);
        $this->assertSame(2, $r['counts']['failed']);
        $this->assertDatabaseHas('nine_publications', ['source' => 'p1', 'advert_id' => null]);
        $this->assertDatabaseHas('nine_history', ['source' => 'p1', 'action' => 'create', 'status' => 'uncertain']);
        Http::assertSentCount(2);
    }

    public function test_batch_waits_for_local_capacity_before_one_paid_post(): void
    {
        config(['nine.allow_paid' => true, 'nine.rate_limit' => 1, 'nine.rate_window' => 2]);
        Sleep::fake(syncWithCarbon: true);
        Http::fakeSequence()->push($this->schema())->push(['advert' => ['id' => '42']]);
        $this->catalog->items = ['p1' => $this->draft()];
        $result = app(SyncManager::class)->bulk(queue: false, create: true);
        $this->assertSame(['create' => 1], $result['counts']);
        Http::assertSentCount(2);
        Sleep::assertSleptTimes(1);
    }

    public function test_job_reloads_current_data_instead_of_old_payload(): void
    {
        $this->linked();
        Queue::fake();
        $this->catalog->items['p1'] = $this->draft(1);
        app(SyncManager::class)->dispatch('p1');
        $this->catalog->items['p1'] = $this->draft(35);
        Http::fakeSequence()->push($this->schema())->push(['success' => true]);
        $job = unserialize(serialize(Queue::pushed(SyncJob::class)->first()));
        $job->handle(app(SyncManager::class));
        Http::assertSent(fn ($r) => $r->method() === 'PATCH' && $r['features'][0]['value'] === 35);
    }

    public function test_skip_and_paid_opt_in_from_cli(): void
    {
        $this->linked();
        $this->catalog->items = ['p1' => SyncAction::Skip, 'p2' => $this->draft()];
        $this->artisan('nine:sync p1 p2')->assertSuccessful();
        $this->artisan('nine:sync p2 --create')->assertFailed();
        $this->assertDatabaseHas('nine_history', ['source' => 'p1', 'action' => 'skipped']);
        $this->assertDatabaseHas('nine_history', ['source' => 'p2', 'action' => 'create', 'status' => 'failed']);
        Http::assertNothingSent();
    }

    public function test_database_worker_executes_serialized_job_after_commit(): void
    {
        Schema::create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        config(['queue.default' => 'database', 'queue.connections.database.connection' => 'testing', 'nine.queue' => 'nine']);
        $this->linked();
        $this->catalog->items['p1'] = $this->draft();
        Http::fakeSequence()->push($this->schema())->push(['success' => true]);
        DB::transaction(function () {
            app(SyncManager::class)->dispatch('p1');
            $this->assertDatabaseCount('jobs', 0);
        });
        $this->assertDatabaseHas('jobs', ['queue' => 'nine']);
        $this->catalog->items['p1'] = $this->draft(19);
        $this->artisan('queue:work database --queue=nine --once --sleep=0')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseHas('nine_history', ['action' => 'update', 'status' => 'success']);
        Http::assertSent(fn ($r) => $r->method() === 'PATCH' && $r['features'][0]['value'] === 19);
    }

    public function test_sync_migration_preserves_legacy_links_on_rollback_and_reapply(): void
    {
        $this->linked();
        $migration = require glob(__DIR__.'/../database/migrations/*000003*')[0];
        $migration->down();
        $this->assertFalse(Schema::hasColumn('nine_publications', 'payload_hash'));
        $this->assertDatabaseHas('nine_publications', ['advert_id' => '42']);
        $migration->up();
        $this->assertDatabaseHas('nine_publications', ['advert_id' => '42', 'payload_hash' => null, 'hidden_by_sync' => false]);
    }
}
