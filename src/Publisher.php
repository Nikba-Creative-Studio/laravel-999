<?php

namespace Nikba\Nine;

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;

final class Publisher
{
    public function __construct(private Client $client, private DatabaseManager $db) {}

    /** Resolve an uncertain POST only after the operator identifies the remote advert. */
    public function reconcile(string $source, string $id): void
    {
        $account = $this->client->account();
        $reference = hash('sha256', json_encode([$account, $source], JSON_THROW_ON_ERROR));
        $links = $this->db->table('nine_publications')->useWritePdo()->where('account', $account);
        if ((clone $links)->where('advert_id', $id)->exists()) {
            throw new LogicException('This advert is already linked to a source in this account');
        }
        $remote = $this->client->advert($id);
        $catalog = implode('/', [
            $remote['categories']['category']['id'] ?? '',
            $remote['categories']['subcategory']['id'] ?? '',
            $remote['offer_type'] ?? '',
        ]);
        try {
            if ((string) ($remote['id'] ?? '') !== $id || ! $links
                ->where('reference', $reference)->where('catalog', $catalog)->whereNull('advert_id')
                ->update(['advert_id' => $id, 'updated_at' => now()])) {
                throw new LogicException('No matching pending publication');
            }
        } catch (UniqueConstraintViolationException $e) {
            throw new LogicException('This advert was linked concurrently', 0, $e);
        }
    }

    public function sync(string $source, Advert $advert): string
    {
        if (trim($source) === '' || strlen($source) > 255) {
            throw new LogicException('Invalid source key');
        }
        $db = $this->db->connection();
        if ($db->transactionLevel() > 0) {
            throw new LogicException('Publish after commit');
        }
        $account = $this->client->account();
        $reference = hash('sha256', json_encode([$account, $source], JSON_THROW_ON_ERROR));
        $catalog = implode('/', [$advert->category, $advert->subcategory, $advert->offer]);
        $query = $db->table('nine_publications')->useWritePdo()->where('reference', $reference);
        $row = $query->first();
        if ($row) {
            if (! $row->advert_id) {
                throw new LogicException('Publication pending. Check the 999.md account before retrying.');
            }
            if ($row->catalog !== $catalog) {
                throw new LogicException('Cannot change catalog via PATCH');
            }
            $this->client->preview($advert);
            $this->client->update($row->advert_id, $advert->features);
            $query->update(['updated_at' => now()]);

            return $row->advert_id;
        }

        $reserved = false;
        try {
            $id = $this->client->create($advert, function () use ($db, $reference, $source, $account, $catalog, &$reserved) {
                // Reserve after validation, before the paid POST. The primary key serializes competing creates.
                $db->table('nine_publications')->insert(compact('reference', 'source', 'account', 'catalog') + ['created_at' => now(), 'updated_at' => now()]);
                $reserved = true;
            });
        } catch (ApiException $e) {
            if ($reserved && $e->status >= 400 && $e->status < 500 && $e->status !== 408) {
                $query->whereNull('advert_id')->delete();
            }
            throw $e;
        }
        if (! $query->whereNull('advert_id')->update(['advert_id' => $id, 'updated_at' => now()])) {
            throw new LogicException("Could not save 999.md ID $id");
        }

        return $id;
    }
}
