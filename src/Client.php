<?php

namespace Nikba\Nine;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use InvalidArgumentException;
use LogicException;

final class Client
{
    public function __construct(private Factory $http, #[\SensitiveParameter] private array $config)
    {
        if (! in_array($config['lang'], ['ro', 'ru'], true) || trim((string) $config['account']) === '') {
            throw new InvalidArgumentException('Invalid nine.lang or nine.account');
        }
    }

    private function request(): PendingRequest
    {
        $key = trim((string) $this->config['key']);
        if ($key === '') {
            throw new LogicException('Missing NINE_API_KEY');
        }

        return $this->http->baseUrl('https://partners-api.999.md')
            ->acceptJson()->withBasicAuth($key, '')->withoutRedirecting()
            ->connectTimeout(5)->timeout(max(1, (int) $this->config['timeout']));
    }

    private function read(Response $response): array
    {
        $data = $response->json();
        if (! $response->successful() || ! is_array($data) || isset($data['error']) || ($data['success'] ?? true) === false) {
            $error = $data['error'] ?? [];
            throw new ApiException($response->status(), $error['reason'] ?? 'invalid_response', $error['message'] ?? 'Unexpected 999.md response', $error['errors'] ?? []);
        }

        return $data;
    }

    private function get(string $path, array $query = []): array
    {
        return $this->read($this->request()->get($path, $query + ['lang' => $this->config['lang']]));
    }

    public function categories(): array
    {
        return $this->get('categories');
    }

    public function subcategories(int $category): array
    {
        return $this->get("categories/$category/subcategories");
    }

    public function offerTypes(int $category, int $subcategory): array
    {
        return $this->get("categories/$category/subcategories/$subcategory/offer-types");
    }

    public function features(int $category, int $subcategory, int $offer): array
    {
        return $this->get('features', ['category_id' => $category, 'subcategory_id' => $subcategory, 'offer_type' => $offer]);
    }

    public function dependentOptions(int $subcategory, int $parent, int $option): array
    {
        return $this->get('dependent_options', ['subcategory_id' => $subcategory, 'dependency_feature_id' => $parent, 'parent_option_id' => $option]);
    }

    public function cash(): array
    {
        return $this->read($this->request()->get('cash'));
    }

    public function phoneNumbers(): array
    {
        return $this->get('phone_numbers');
    }

    public function adverts(int $page = 1, int $size = 30, array $states = []): array
    {
        if ($page < 1 || $size < 1) {
            throw new InvalidArgumentException('Invalid pagination');
        }

        return $this->get('adverts', ['page' => $page, 'page_size' => $size] + ($states ? ['states' => implode(',', $states)] : []));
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
        return $this->get($this->path($id));
    }

    public function advertFeatures(string $id): array
    {
        return $this->get($this->path($id).'/features');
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

    private function success(Response $response): void
    {
        if (($this->read($response)['success'] ?? null) !== true) {
            throw new ApiException($response->status(), 'invalid_response', 'Missing success confirmation');
        }
    }

    public function update(string $id, array $features): void
    {
        Advert::checkStructure($features, true);
        $this->success($this->request()->patch($this->path($id), ['features' => $features]));
    }

    public function visibility(string $id, bool $visible): void
    {
        $this->success($this->request()->put($this->path($id).'/access_policy', ['access_policy' => $visible ? 'public' : 'private']));
    }

    public function republish(string $id): void
    {
        $this->ensurePaidAllowed();
        $this->success($this->request()->post($this->path($id).'/republish'));
    }
}
