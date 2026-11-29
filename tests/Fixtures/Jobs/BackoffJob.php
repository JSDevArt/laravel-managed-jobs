<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs;

use JSDevArt\LaravelManagedJobs\Jobs\BaseJob;
use RuntimeException;

class BackoffJob extends BaseJob
{
    public int $tries = 3;

    public array $backoff = [10, 30];

    public function handle(): void
    {
        if ($this->attempts() < 3) {
            throw new RuntimeException('Service unavailable');
        }
    }
}
