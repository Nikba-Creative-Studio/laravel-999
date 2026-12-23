<?php

namespace Nikba\Nine;

use Illuminate\Console\Command;

final class ImportCommand extends Command
{
    protected $signature = 'nine:import {--page=1} {--size=30} {--state=*} {--all : Continue to the last page} {--source= : Stable local key} {--id= : Existing advert ID to link}';

    protected $description = 'Read the 999.md inventory or link an owned advert without publishing';

    public function handle(Importer $importer): int
    {
        $source = $this->option('source');
        $id = $this->option('id');
        if ($source !== null || $id !== null) {
            if ($source === null || $id === null || $this->option('all') || $this->option('state')) {
                $this->error('Use --source and --id together without --all or --state');

                return self::INVALID;
            }
            $importer->link($source, $id);
            $this->info('Linked existing advert');

            return self::SUCCESS;
        }
        $page = (int) $this->option('page');
        $size = (int) $this->option('size');
        if ($page < 1 || $size < 1) {
            return self::INVALID;
        }
        do {
            try {
                $result = $importer->page($page, $size, $this->option('state'));
            } catch (ApiException $e) {
                $this->error("HTTP {$e->status}. Resume with --page=$page and the same filters and size.".($e->retryAfter ? " Wait {$e->retryAfter}s." : ''));

                return self::FAILURE;
            }
            $this->info("Page $page, imported {$result['count']}");
            $page = $result['next'];
        } while ($page !== null && $this->option('all'));

        return self::SUCCESS;
    }
}
