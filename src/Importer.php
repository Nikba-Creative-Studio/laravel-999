<?php

namespace Nikba\Nine;

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;

final class Importer
{
    public function __construct(private Client $client, private DatabaseManager $db) {}

    public function inventory(): Builder
    {
        return $this->db->table('nine_inventory')->where('account', $this->client->account());
    }

    /** Upsert one page. Never delete records based on a filtered or partial response. */
    public function page(int $page = 1, int $size = 30, array $states = []): array
    {
        return (new History($this->client, $this->db))->track('import', null, null, null, function () use ($page, $size, $states) {
            $data = $this->client->paced()->adverts($page, $size, $states);
            if (isset($data['page']) && (int) $data['page'] !== $page) {
                throw new ApiException(200, 'invalid_response', 'Unexpected inventory page');
            }
            $rows = [];
            foreach ($data['adverts'] as $advert) {
                $rows[] = $this->row($advert);
            }
            foreach (array_chunk($rows, 100) as $chunk) {
                $this->store($chunk);
            }
            $count = count($rows);
            $perPage = max(1, (int) ($data['page_size'] ?? $size));
            $more = $count > 0 && (isset($data['total']) ? $page * $perPage < $data['total'] : $count >= $perPage);

            return ['page' => $page, 'count' => $count, 'next' => $more ? $page + 1 : null];
        });
    }

    /** Fetch the owned advert by ID and create an explicit local association. */
    public function link(string $source, string $id): void
    {
        $account = $this->client->account();
        $reference = Publisher::reference($account, $source);
        (new History($this->client, $this->db))->track('link', $source, $id, null, function () use ($id, $source, $account, $reference) {
            $remote = $this->row($this->client->advert($id));
            $catalog = $remote['catalog'];
            try {
                $this->db->connection()->transaction(function () use ($remote, $source, $account, $reference, $catalog, $id) {
                    $links = $this->db->table('nine_publications');
                    $existing = (clone $links)->where('reference', $reference)->lockForUpdate()->first();
                    if ($existing && ($existing->advert_id !== $id || $existing->catalog !== $catalog)) {
                        throw new LogicException('Source already linked or pending. Check the existing association.');
                    }
                    if (! $existing) {
                        $links->insert(compact('reference', 'account', 'source', 'catalog') + ['advert_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
                    }
                    $this->store([$remote]);
                });
            } catch (UniqueConstraintViolationException $e) {
                throw new LogicException('This advert or source is already linked', 0, $e);
            }
        });
    }

    private function store(array $rows): void
    {
        if ($rows) {
            $this->db->table('nine_inventory')->upsert($rows, ['account', 'advert_id'], ['catalog', 'title', 'state', 'price', 'expires', 'updated_at']);
        }
    }

    private function row(array $advert): array
    {
        $ids = [$advert['categories']['category']['id'] ?? null, $advert['categories']['subcategory']['id'] ?? null, $advert['offer_type'] ?? null];
        foreach ($ids as $id) {
            if (! ctype_digit((string) $id) || (int) $id < 1) {
                throw new ApiException(200, 'invalid_response', 'Incomplete advert catalog');
            }
        }

        return [
            'account' => $this->client->account(), 'advert_id' => (string) $advert['id'], 'catalog' => implode('/', $ids),
            'title' => $advert['title'] ?? null, 'state' => $advert['state'] ?? null,
            'price' => isset($advert['price']) ? json_encode($advert['price'], JSON_THROW_ON_ERROR) : null,
            'expires' => $advert['expire'] ?? null, 'created_at' => now(), 'updated_at' => now(),
        ];
    }
}
