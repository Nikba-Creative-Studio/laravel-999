<?php

namespace Nikba\Nine;

/** Optional Eloquent integration. Deletion is left to explicit application policy. */
trait SyncsWithNine
{
    abstract public function nineSource(): string;

    public static function bootSyncsWithNine(): void
    {
        static::saved(function ($model) {
            if (config('nine.auto_sync') === true) {
                app(SyncManager::class)->dispatch($model->nineSource());
            }
        });
    }
}
