<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs;

use JSDevArt\LaravelManagedJobs\Jobs\BaseJob;

class LongRunningJob extends BaseJob
{
    public int $tries = 2;

    public int $timeout = 120;

    public function handle(): void
    {
        $this->updateProgress(100, 'done');
    }
}
