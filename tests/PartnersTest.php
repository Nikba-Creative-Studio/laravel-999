<?php

use Illuminate\Support\Facades\Http;
use Nikba\Nine\ApiException;
use Nikba\Nine\Client;
use Nikba\Nine\NineServiceProvider;
use Orchestra\Testbench\TestCase;

final class PartnersTest extends TestCase
{
    private const SCHEDULE = ['monday' => ['enabled' => true, 'times' => ['09:00', '13:30']]];

    private const HOOK = ['crm_type' => 'generic', 'events' => ['chat', 'event'], 'hook_url' => 'https://example.org/999', 'credentials' => '***'];

    protected function getPackageProviders($app): array
    {
        return [NineServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['nine.key' => 'fixture', 'nine.allow_paid' => true, 'nine.lang' => 'ru', 'nine.rate_limit' => 100, 'nine.cache_store' => 'array']);
        Http::preventStrayRequests();
    }

    private function rejected(array $calls, string $exception): void
    {
        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('Request should have been rejected locally');
            } catch (Exception $e) {
                $this->assertInstanceOf($exception, $e);
            }
        }
        Http::assertNothingSent();
    }

    public function test_paid_guard_and_free_stops(): void
    {
        config(['nine.allow_paid' => false]);
        $api = app(Client::class);
        Http::fakeSequence()->push(['success' => true, 'action' => 'stop'])->push(['settings' => ['state' => 'inactive']])->push(['success' => true]);
        $this->rejected([
            fn () => $api->setAutorepublisher('42', true, self::SCHEDULE),
            fn () => $api->applyLabel('42', 1),
            fn () => $api->setBoosterSettings('42', 100, 1000, 3),
            fn () => $api->startPackage('42', 'plus'),
        ], LogicException::class);
        $this->assertSame('stop', $api->setAutorepublisher('42', false)['action']);
        $this->assertSame('inactive', $api->removeLabel('42')['settings']['state']);
        $api->pauseBooster('42');
        Http::assertSent(fn ($r) => $r->method() === 'PUT' && $r->data() === ['enabled' => false]);
        Http::assertSentCount(3);
    }

    public function test_invalid_promotions_never_reach_network(): void
    {
        $c = app(Client::class);
        $this->rejected([
            fn () => $c->setAutorepublisher('42', true),
            fn () => $c->setAutorepublisher('42', 'false', self::SCHEDULE),
            fn () => $c->setAutorepublisher('42', true, ['monday' => ['enabled' => false, 'times' => ['10:00']]]),
            fn () => $c->setAutorepublisher('42', true, ['today' => ['enabled' => true, 'times' => ['10:00']]]),
            fn () => $c->setAutorepublisher('42', true, ['sunday' => ['enabled' => true, 'times' => ['24:00']]]),
            fn () => $c->applyLabel('42', 1, 2),
            fn () => $c->applyLabel('42', 0),
            fn () => $c->setBoosterSettings('42', 99, 1000, 1),
            fn () => $c->setBoosterSettings('42', 701, 1000, 1),
            fn () => $c->setBoosterSettings('42', 100, 999, 1),
            fn () => $c->setBoosterSettings('42', 100, 1000, 2),
            fn () => $c->startPackage('42', 'enterprise'),
            fn () => $c->startPackage('42', 'lite', 'off'),
            fn () => $c->startPackage('../', 'lite'),
        ], InvalidArgumentException::class);
    }

    public function test_schedule_and_label_query(): void
    {
        Http::fakeSequence()->push(['enabled' => false, 'schedule' => null])->push(['success' => true, 'action' => 'start'])
            ->push(['available_options' => ['duration' => [1, 3, 7]], 'settings' => ['state' => 'inactive']])->push(['settings' => ['state' => 'active']]);
        $c = app(Client::class);
        $this->assertFalse($c->autorepublisher('42')['enabled']);
        $this->assertSame('start', $c->setAutorepublisher('42', true, self::SCHEDULE)['action']);
        $this->assertSame([1, 3, 7], $c->label('42')['available_options']['duration']);
        $this->assertSame('active', $c->applyLabel('42', 8)['settings']['state']);
        Http::assertSent(fn ($r) => $r->method() === 'PUT' && $r->data() === ['enabled' => true, 'schedule' => self::SCHEDULE]);
        Http::assertSent(function ($r) {
            parse_str(parse_url($r->url(), PHP_URL_QUERY) ?? '', $query);

            return $r->method() === 'POST' && $query == ['lang' => 'ru', 'label' => '8', 'duration' => '3'];
        });
    }

    public function test_bani_and_package_renewal_are_explicit(): void
    {
        Http::fakeSequence()->push(['state' => 'paused', 'ad_id' => '42', 'total_clicks' => 12])->push(['success' => true])->push(['success' => true])->push(['success' => true]);
        $c = app(Client::class);
        $this->assertSame(12, $c->boosterSettings('42')['total_clicks']);
        $c->setBoosterSettings('42', 700, 1200, 999);
        $c->startPackage('42', 'lite');
        $c->startPackage('42', 'turbo', true);
        Http::assertSent(fn ($r) => $r->data() === ['click_price' => 700, 'daily_limit' => 1200, 'period' => 999]);
        foreach (['lite' => 'off', 'turbo' => 'on'] as $name => $renew) {
            Http::assertSent(fn ($r) => str_ends_with($r->url(), '/package/start') && $r->data() === ['ad_id' => '42', 'package_name' => $name, 'package_renew_automatically' => $renew]);
        }
    }

    public function test_webhook_lifecycle_and_credential_handling(): void
    {
        Http::fakeSequence()->push(self::HOOK)->push(self::HOOK)->push(self::HOOK)->push(self::HOOK)->push(self::HOOK)->push('', 204);
        $api = app(Client::class);
        $url = self::HOOK['hook_url'];
        $api->createCrmWebhook('generic', ['chat', 'event'], $url);
        $hook = $api->crmWebhook();
        foreach ([$hook['credentials'], 'new-value', ''] as $credential) {
            $api->updateCrmWebhook($hook['crm_type'], $hook['events'], $url, $credential);
        }
        $api->deleteCrmWebhook();
        Http::assertSentCount(6);
        $this->assertArrayNotHasKey('credentials', Http::recorded()[0][0]->data());
        foreach (['***', 'new-value', ''] as $index => $value) {
            $request = Http::recorded()[$index + 2][0];
            $this->assertSame('PUT', $request->method());
            $this->assertSame(array_replace(self::HOOK, ['credentials' => $value]), $request->data());
        }
    }

    public function test_invalid_crm_input(): void
    {
        $api = app(Client::class);
        $this->rejected([
            fn () => $api->createCrmWebhook('other', ['chat'], self::HOOK['hook_url']),
            fn () => $api->createCrmWebhook('generic', ['chat'], 'http://example.org'),
            fn () => $api->updateCrmWebhook('zoho', [], self::HOOK['hook_url'], ''),
            fn () => $api->updateCrmWebhook('zoho', ['events'], self::HOOK['hook_url'], ''),
            fn () => $api->sendCrmMessage('channel', 'sender', '  '),
            fn () => $api->sendCrmMessage('', 'sender', 'text'),
        ], InvalidArgumentException::class);
    }

    public function test_chat_and_api_errors_are_not_retried(): void
    {
        Http::fakeSequence()->push(['msg_id' => 123, 'sent_at' => '2026-12-23T11:00:00Z'])
            ->push(['error' => ['reason' => 'conflict']], 409)->push(['error' => ['reason' => 'forbidden']], 403)
            ->push(['error' => ['reason' => 'not_found']], 404)
            ->push(['error' => ['reason' => 'server_error', 'errors' => [['field' => 'boosterSettings.Booster']]]], 500)
            ->push(['error' => ['reason' => 'too_many_requests']], 429, ['Retry-After' => '15']);
        $api = app(Client::class);
        $send = fn () => $api->sendCrmMessage('channel', 'sender', 'Salut!');
        $this->assertSame(123, $send()['msg_id']);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/crm/message/') && $r->data() === ['channel_id' => 'channel', 'sender_user_id' => 'sender', 'text' => 'Salut!']);
        foreach ([409 => $send, 403 => $send, 404 => fn () => $api->crmWebhook(), 500 => fn () => $api->boosterSettings('42'), 429 => $send] as $status => $call) {
            try {
                $call();
                $this->fail();
            } catch (ApiException $e) {
                $this->assertSame($status, $e->status);
                if ($status === 429) {
                    $this->assertSame(15, $e->retryAfter);
                }
            }
        }
        Http::assertSentCount(6);
    }

    public function test_missing_confirmations_fail_closed(): void
    {
        Http::fake(fn () => Http::response(['unrelated' => true]));
        $c = app(Client::class);
        foreach ([fn () => $c->autorepublisher('42'), fn () => $c->label('42'), fn () => $c->boosterSettings('42'), fn () => $c->startPackage('42', 'lite'), fn () => $c->crmWebhook(), fn () => $c->sendCrmMessage('channel', 'sender', 'test'), fn () => $c->deleteCrmWebhook()] as $call) {
            try {
                $call();
                $this->fail();
            } catch (ApiException $e) {
                $this->assertSame('invalid_response', $e->reason);
            }
        }
    }
}
