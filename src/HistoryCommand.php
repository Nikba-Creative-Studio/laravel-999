<?php

namespace Nikba\Nine;

use Illuminate\Console\Command;

final class HistoryCommand extends Command
{
    protected $signature = 'nine:history {--source=} {--batch=} {--limit=30}';

    protected $description = 'Show recent 999.md operations for the current account';

    public function handle(History $history): int
    {
        $columns = ['id', 'created_at', 'source', 'advert_id', 'action', 'status', 'http_status', 'reason', 'batch'];
        $rows = $history->entries($this->option('source'), $this->option('batch'))->limit(max(1, (int) $this->option('limit')))->get($columns);
        $this->table($columns, $rows->map(fn ($row) => (array) $row)->all());

        return self::SUCCESS;
    }
}
