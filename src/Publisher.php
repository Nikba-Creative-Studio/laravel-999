<?php

namespace Nikba\Nine;

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;

final class Publisher
{
    public function __construct(private Client $client, private DatabaseManager $db) {}

    public function account(): string
    {
        return $this->client->account();
    }

    /** @internal */
    public function paced(): self
    {
        return new self($this->client->paced(), $this->db);
    }

    /** @internal */
    public static function reference(string $account, string $source): string
    {
        if (trim($source) === '' || strlen($source) > 255) {
            throw new LogicException('Invalid source key');
        }

        return hash('sha256', json_encode([$account, $source], JSON_THROW_ON_ERROR));
    }

    /** Resolve an uncertain POST only after the operator identifies the remote advert. */
    public function reconcile(string $source, string $id): void
    {
        $account = $this->client->account();
        $reference = self::reference($account, $source);
        $links = $this->db->table('nine_publications')->useWritePdo()->where('account', $account);
        (new History($this->client, $this->db))->track('reconcile', $source, $id, null, function () use ($links, $id, $reference) {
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
        });
    }

    public function sync(string $source, Advert $advert): string
    {
        return $this->process($source, fn () => $advert, create: true, force: true)['id'];
    }

    /** Resolve under the source lock so a queued job cannot replay a stale snapshot. */
    public function process(string $source, callable $resolve, bool $create = false, bool $force = false, ?string $batch = null): array
    {
        if ($this->db->connection()->transactionLevel() > 0) {
            throw new LogicException('Publish after commit');
        }
        $account = $this->client->account();
        $reference = self::reference($account, $source);

        return $this->client->withSourceLock($reference, function () use ($reference, $source, $resolve, $create, $force, $batch, $account) {
            $history = new History($this->client, $this->db);
            $query = $this->db->table('nine_publications')->useWritePdo()->where('reference', $reference);
            $row = $query->first();
            $id = $row->advert_id ?? null;
            $track = fn (string $action, callable $operation) => $history->track($action, $source, $id, $batch, $operation);
            $skip = fn (string $action) => $track($action, fn () => ['action' => $action, 'id' => $id]);
            if (! $row && ! $create) {
                return $skip('unlinked');
            }
            if ($row && ! $id) {
                return $track('pending', function () {
                    throw new LogicException('Publication pending. Check the 999.md account before retrying.');
                });
            }
            try {
                $item = $resolve($source);
                if (! $item instanceof Advert && ! $item instanceof SyncAction) {
                    throw new LogicException('Expected Advert or SyncAction');
                }
                if ($item instanceof Advert) {
                    $catalog = implode('/', [$item->category, $item->subcategory, $item->offer]);
                    if ($row && $row->catalog !== $catalog) {
                        throw new LogicException('Cannot change catalog via PATCH');
                    }
                    $hash = hash('sha256', json_encode($item->payload(), JSON_THROW_ON_ERROR));
                }
            } catch (\Throwable $e) {
                return $track('resolve', fn () => throw $e);
            }
            if ($item === SyncAction::Skip || (! $row && $item === SyncAction::Hide)) {
                return $skip('skipped');
            }
            if ($item === SyncAction::Hide) {
                if ($row->hidden_by_sync && ! $force) {
                    return $skip('unchanged');
                }

                return $track('hide', function () use ($id, $query) {
                    // Do not take ownership of an advert already hidden by an operator.
                    if (($this->client->advert($id)['state'] ?? null) !== 'public') {
                        return ['action' => 'skipped', 'id' => $id];
                    }
                    $this->client->visibility($id, false);
                    $query->update(['hidden_by_sync' => true, 'updated_at' => now()]);

                    return ['action' => 'hide', 'id' => $id];
                });
            }
            if (! $row) {
                $id = $track('create', fn () => $this->createReserved($reference, $source, $account, $catalog, $item, $hash));

                return ['action' => 'create', 'id' => $id];
            }
            $action = 'unchanged';
            if ($force || $row->payload_hash !== $hash) {
                $track('update', function () use ($id, $item, $query, $hash) {
                    $this->client->preview($item);
                    $this->client->update($id, $item->features);
                    $query->update(['payload_hash' => $hash, 'updated_at' => now()]);
                });
                $action = 'update';
            }
            if ($row->hidden_by_sync) {
                $track('restore', function () use ($id, $query) {
                    $this->client->visibility($id, true);
                    $query->update(['hidden_by_sync' => false, 'updated_at' => now()]);
                });
                $action = 'restore';
            }

            return $action === 'unchanged' ? $skip($action) : ['action' => $action, 'id' => $id];
        });
    }

    private function createReserved(string $reference, string $source, string $account, string $catalog, Advert $advert, string $hash): string
    {
        $db = $this->db->connection();
        $query = $db->table('nine_publications')->where('reference', $reference);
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
        if (! $query->whereNull('advert_id')->update(['advert_id' => $id, 'payload_hash' => $hash, 'updated_at' => now()])) {
            throw new LogicException("Could not save 999.md ID $id");
        }

        return $id;
    }
}
