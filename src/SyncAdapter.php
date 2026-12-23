<?php

namespace Nikba\Nine;

interface SyncAdapter
{
    /** @return iterable<string> Stable local identifiers, preferably streamed. */
    public function sources(): iterable;

    /** Read current application data. Do not upload or publish from this method. */
    public function resolve(string $source): Advert|SyncAction;
}
