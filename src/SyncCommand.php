<?php

namespace Nikba\Nine;

use Illuminate\Console\Command;

final class SyncCommand extends Command
{
    protected $signature = 'nine:sync {sources?*} {--all : Stream all adapter sources} {--queue : Dispatch one job per source} {--create : Permit paid creation for unlinked sources} {--force : Send even unchanged data}';

    protected $description = 'Synchronize selected listings or the whole catalog';

    public function handle(SyncManager $manager): int
    {
        $sources = $this->argument('sources');
        if ((bool) $sources === (bool) $this->option('all')) {
            $this->error('Specify source keys or --all');

            return self::INVALID;
        }
        $result = $manager->bulk($sources ?: null, $this->option('queue'), $this->option('create'), $this->option('force'),
            function ($source, $action, $reason) {
                if ($action === 'failed') {
                    $this->error((is_string($source) ? $source : 'invalid source').' '.$reason);
                }
            });
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));

        return isset($result['counts']['failed']) ? self::FAILURE : self::SUCCESS;
    }
}
