<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs;

use Illuminate\Support\Facades\Cache;
use RuntimeException;

class FlakyImportRowsJob extends ImportRowsJob
{
    public const FAILURES_LEFT = 'flaky-import-failures-left';

    protected function importRow(string $row): void
    {
        if ($row === 'row-3' && Cache::decrement(self::FAILURES_LEFT) >= 0) {
            throw new RuntimeException("Could not import {$row}");
        }
    }
}
