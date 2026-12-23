<?php

namespace Nikba\Nine;

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Throwable;

final class History
{
    public function __construct(private Client $client, private DatabaseManager $db) {}

    public function entries(?string $source = null, ?string $batch = null): Builder
    {
        $query = $this->db->table('nine_history')->where('account', $this->client->account());
        if ($source !== null) {
            $query->where('source', $source);
        }
        if ($batch !== null) {
            $query->where('batch', $batch);
        }

        return $query->orderByDesc('id');
    }

    public function track(string $action, ?string $source, ?string $advertId, ?string $batch, callable $operation): mixed
    {
        $table = $this->db->table('nine_history');
        $id = $table->insertGetId([
            'account' => $this->client->account(), 'source' => $source, 'advert_id' => $advertId, 'batch' => $batch,
            'action' => $action, 'status' => 'running', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $record = $table->where('id', $id);
        try {
            $result = $operation();
        } catch (Throwable $error) {
            // Never persist request payloads, arbitrary exception messages or response bodies.
            $api = $error instanceof ApiException;
            $pending = $action === 'create' && $source !== null && $this->db->table('nine_publications')->useWritePdo()
                ->where('reference', Publisher::reference($this->client->account(), $source))->whereNull('advert_id')->exists();
            $record->update([
                'status' => $pending ? 'uncertain' : 'failed', 'http_status' => $api ? $error->status : null,
                'reason' => $api && preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $error->reason) ? $error->reason : class_basename($error),
                'updated_at' => now(),
            ]);
            throw $error;
        }
        if (is_array($result) && ($result['action'] ?? null) === 'skipped') {
            $action = 'skipped';
        }
        $record->update(['action' => $action, 'status' => 'success', 'updated_at' => now(), 'advert_id' => $action === 'create' ? $result : $advertId]);

        return $result;
    }
}
