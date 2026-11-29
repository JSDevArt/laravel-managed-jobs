<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs;

use Illuminate\Queue\Middleware\WithoutOverlapping;
use JSDevArt\LaravelManagedJobs\Jobs\BaseJob;

class OverriddenMiddlewareJob extends BaseJob
{
    public int $tries = 3;

    public function middleware(): array
    {
        return [new WithoutOverlapping('report')];
    }

    public function handle(): void
    {
        $this->updateProgress(100, 'handle ran');
    }
}
