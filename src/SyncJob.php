<?php

namespace Nikba\Nine;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use LogicException;

final class SyncJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    public function __construct(
        public readonly string $account,
        public readonly string $source,
        public readonly bool $create = false,
        public readonly bool $force = false,
        public readonly ?string $batch = null,
    ) {}

    public function tries(): int
    {
        return $this->create ? 1 : 10;
    }

    public function handle(SyncManager $manager): void
    {
        if ($this->account !== $manager->account()) {
            throw new LogicException('999.md worker account mismatch');
        }
        try {
            $manager->run($this->source, $this->create, $this->force, $this->batch);
        } catch (ApiException $e) {
            if (! $this->create && $e->status === 429 && $this->job && ! $this->job instanceof \Illuminate\Queue\Jobs\SyncJob && $this->attempts() < $this->tries()) {
                $this->release(max(1, $e->retryAfter ?? 10));

                return;
            }
            throw $e;
        }
    }
}
