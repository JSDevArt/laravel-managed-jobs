<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs;

use JSDevArt\LaravelManagedJobs\Jobs\BaseJob;
use RuntimeException;

class FailingJob extends BaseJob
{
    public int $tries = 1;

    public function handle(): void
    {
        throw new RuntimeException('Synthetic failure');
    }
}
