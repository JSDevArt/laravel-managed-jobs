<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs;

use Illuminate\Queue\Middleware\WithoutOverlapping;
use JSDevArt\LaravelManagedJobs\Jobs\BaseJob;

class OverlappingJob extends BaseJob
{
    public int $tries = 3;

    public function jobMiddleware(): array
    {
        return [new WithoutOverlapping('report')];
    }

    public function handle(): void
    {
        $this->updateProgress(100, 'done');
    }
}
