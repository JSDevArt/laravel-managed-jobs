<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs;

use DateTimeInterface;
use JSDevArt\LaravelManagedJobs\Jobs\BaseJob;
use RuntimeException;

class DeadlineJob extends BaseJob
{
    public int $backoff = 60;

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(5);
    }

    public function handle(): void
    {
        throw new RuntimeException('Service unavailable');
    }
}
