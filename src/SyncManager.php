<?php

namespace Nikba\Nine;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

final class SyncManager
{
    public function __construct(private Publisher $publisher, private SyncAdapter $adapter, private Dispatcher $bus) {}

    public function account(): string
    {
        return $this->publisher->account();
    }

    public function run(string $source, bool $create = false, bool $force = false, ?string $batch = null): array
    {
        $publisher = $batch === null ? $this->publisher : $this->publisher->paced();

        return $publisher->process($source, $this->adapter->resolve(...), $create, $force, $batch);
    }

    public function dispatch(string $source, bool $create = false, bool $force = false, ?string $batch = null): void
    {
        Publisher::reference($this->account(), $source);
        $job = new SyncJob($this->account(), $source, $create, $force, $batch);
        $this->bus->dispatch($job->onQueue(config('nine.queue'))->afterCommit());
    }

    /** Stream identifiers. A failure in one item does not abort the remaining batch. */
    public function bulk(?iterable $sources = null, bool $queue = true, bool $create = false, bool $force = false, ?callable $progress = null): array
    {
        $batch = (string) Str::uuid();
        $counts = [];
        foreach ($sources ?? $this->adapter->sources() as $source) {
            $reason = null;
            try {
                if (! is_string($source)) {
                    throw new LogicException('Expected a string source');
                }
                if ($queue) {
                    $this->dispatch($source, $create, $force, $batch);
                    $action = 'dispatched';
                } else {
                    $action = $this->run($source, $create, $force, $batch)['action'];
                }
            } catch (Throwable $e) {
                $action = 'failed';
                $reason = $e instanceof ApiException ? $e->reason : class_basename($e);
            }
            $counts[$action] = ($counts[$action] ?? 0) + 1;
            if ($progress) {
                $progress($source, $action, $reason);
            }
        }

        return ['batch' => $batch, 'counts' => $counts];
    }
}
