<?php

namespace Nikba\Nine;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use LogicException;

final class Client
{
    use ManagesCrm;
    use ManagesPromotions;

    private Repository $cache;

    private RequestBudget $budget;

    private bool $refresh = false;

    private bool $pace = false;

    /** @internal Only wait before a request. Never replay an HTTP call. */
    public function paced(): self
    {
        $client = clone $this;
        $client->pace = true;

        return $client;
    }

    public function __construct(private Factory $http, #[\SensitiveParameter] private array $config, ?Repository $cache = null)
    {
        $this->cache = $cache ?? new Repository(new ArrayStore);
        $this->budget = new RequestBudget(
            $this->cache,
            'nine:rate:'.hash('sha256', (string) $config['account']),
            (int) ($config['rate_limit'] ?? 5),
            max(1, (int) ($config['rate_window'] ?? 10)),
        );
        if (! in_array($config['lang'], ['ro', 'ru'], true) || trim((string) $config['account']) === '') {
            throw new InvalidArgumentException('Invalid nine.lang or nine.account');
        }
    }

    /** @internal */
    public function withSourceLock(string $reference, \Closure $work): mixed
    {
        return $this->cache->getStore()->lock('nine:source:'.$reference, max(300, (int) $this->config['timeout'] * 10))->block(3, $work);
    }

    private function request(): PendingRequest
    {
        $key = trim((string) $this->config['key']);
        if ($key === '') {
            throw new LogicException('Missing NINE_API_KEY');
        }

        try {
            $this->budget->acquire();
        } catch (ApiException $e) {
            if (! $this->pace || $e->reason !== 'local_rate_limit' || ! $e->retryAfter || $e->retryAfter > 30) {
                throw $e;
            }
            Sleep::for($e->retryAfter)->seconds();
            $this->budget->acquire();
        }

        return $this->http->baseUrl('https://partners-api.999.md')
            ->acceptJson()->withBasicAuth($key, '')->withoutRedirecting()
            ->connectTimeout(5)->timeout(max(1, (int) $this->config['timeout']));
    }

    private function read(Response $response): array
    {
        $data = $response->json();
        $status = $response->status();
        if (! $response->successful() || ! is_array($data) || isset($data['error']) || ($data['success'] ?? true) === false) {
            $error = is_array($data['error'] ?? null) ? $data['error'] : [];
            $retry = $status === 429 ? $this->budget->pause(trim((string) $response->header('Retry-After'))) : null;
            throw new ApiException(
                $status,
                is_string($error['reason'] ?? null) ? $error['reason'] : ($retry ? 'rate_limited' : 'invalid_response'),
                is_string($error['message'] ?? null) ? $error['message'] : 'Unexpected 999.md response',
                is_array($error['errors'] ?? null) ? $error['errors'] : [],
                $retry,
            );
        }

        return $data;
    }

    private function get(string $path, string $field, array $query = []): array
    {
        if ($field !== 'cash') {
            $query['lang'] = $this->config['lang'];
        }
        $response = $this->request()->get($path, $query);
        $data = $this->read($response);
        if (! ResponseShape::valid($field, $data[$field] ?? null, $path)) {
            throw new ApiException($response->status(), 'invalid_response', "Missing or invalid $field in 999.md response");
        }

        return $data;
    }

    private function localizedRequest(array $query = []): PendingRequest
    {
        return $this->request()->withQueryParameters(['lang' => $this->config['lang']] + $query);
    }

    /** Return a separate client that refreshes catalog entries on every lookup. */
    public function freshCatalog(): self
    {
        $client = clone $this;
        $client->refresh = true;

        return $client;
    }

    private function catalog(string $path, string $field, array $query = []): array
    {
        $ttl = (int) ($this->config['catalog_ttl'] ?? 3600);
        $key = 'nine:catalog:v2:'.hash('sha256', serialize([
            $this->account(), $this->config['key'], $this->config['lang'], $path, $query,
        ]));
        if ($ttl > 0 && ! $this->refresh && is_array($cached = $this->cache->get($key))) {
            return $cached;
        }

        $data = $this->get($path, $field, $query);
        if ($ttl > 0) {
            $this->cache->put($key, $data, $ttl);
        }

        return $data;
    }

    public function categories(): array
    {
        return $this->catalog('categories', 'categories');
    }

    public function subcategories(int $category): array
    {
        return $this->catalog("categories/$category/subcategories", 'subcategories');
    }

    public function offerTypes(int $category, int $subcategory): array
    {
        return $this->catalog("categories/$category/subcategories/$subcategory/offer-types", 'offer_types');
    }

    public function features(int $category, int $subcategory, int $offer): array
    {
        return $this->catalog('features', 'features_groups', ['category_id' => $category, 'subcategory_id' => $subcategory, 'offer_type' => $offer]);
    }

    public function dependentOptions(int $subcategory, int $parent, int $option): array
    {
        return $this->catalog('dependent_options', 'options', ['subcategory_id' => $subcategory, 'dependency_feature_id' => $parent, 'parent_option_id' => $option]);
    }

    public function cash(): array
    {
        return $this->get('cash', 'cash');
    }

    public function phoneNumbers(): array
    {
        return $this->get('phone_numbers', 'phone_numbers');
    }

    public function adverts(int $page = 1, int $size = 30, array $states = []): array
    {
        if ($page < 1 || $size < 1) {
            throw new InvalidArgumentException('Invalid pagination');
        }

        return $this->get('adverts', 'adverts', ['page' => $page, 'page_size' => $size] + ($states ? ['states' => implode(',', $states)] : []));
    }

    private function path(string $id): string
    {
        if (! preg_match('/^[a-zA-Z0-9_-]+$/D', $id)) {
            throw new InvalidArgumentException('Invalid advert ID');
        }

        return "adverts/$id";
    }

    public function advert(string $id): array
    {
        return $this->get($this->path($id), 'id');
    }

    public function advertFeatures(string $id): array
    {
        return $this->get($this->path($id).'/features', 'featuresGroups');
    }

    /** @param resource|string $contents Binary data or a readable stream. */
    public function upload(mixed $contents, string $filename): string
    {
        if (! is_resource($contents) && ! is_string($contents)) {
            throw new InvalidArgumentException('Expected image bytes or stream');
        }
        $result = $this->read($this->request()->attach('file', $contents, basename($filename))->post('images'));

        return $this->identifier($result['image_id'] ?? null);
    }

    private function identifier(mixed $value): string
    {
        if (! is_string($value) || trim($value) === '') {
            throw new ApiException(200, 'invalid_response', 'Missing 999.md identifier');
        }

        return $value;
    }

    public function ensurePaidAllowed(): void
    {
        if ($this->config['allow_paid'] !== true) {
            throw new LogicException('Paid 999.md operations disabled');
        }
    }

    public function account(): string
    {
        return $this->config['account'];
    }

    public function preview(Advert $advert): array
    {
        $schema = $this->features($advert->category, $advert->subcategory, $advert->offer);
        $advert->validate($schema, $this);

        return $advert->payload();
    }

    /** Paid operation. Use Publisher for persistent duplicate protection. */
    public function create(Advert $advert, ?\Closure $beforeSend = null): string
    {
        $this->ensurePaidAllowed();
        $payload = $this->preview($advert);
        $request = $this->request();
        if ($beforeSend) {
            $beforeSend();
        }
        $result = $this->read($request->post('adverts', $payload));

        return $this->identifier($result['advert']['id'] ?? null);
    }

    private function checked(Response $response, callable $valid): array
    {
        $data = $this->read($response);
        if (! $valid($data)) {
            throw new ApiException($response->status(), 'invalid_response', 'Unexpected 999.md response structure');
        }

        return $data;
    }

    private function success(Response $response): array
    {
        return $this->checked($response, static fn (array $data) => ($data['success'] ?? null) === true);
    }

    public function update(string $id, array $features): void
    {
        $features = Advert::normalize($features, true);
        $this->success($this->localizedRequest()->patch($this->path($id), ['features' => $features]));
    }

    public function visibility(string $id, bool $visible): void
    {
        $this->success($this->localizedRequest()->put($this->path($id).'/access_policy', ['access_policy' => $visible ? 'public' : 'private']));
    }

    public function republish(string $id): void
    {
        $this->ensurePaidAllowed();
        $this->success($this->localizedRequest()->post($this->path($id).'/republish'));
    }
}
