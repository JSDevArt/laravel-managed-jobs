<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs;

use JSDevArt\LaravelManagedJobs\Jobs\BaseJob;

class OutOfRangeProgressJob extends BaseJob
{
    public function handle(): void
    {
        $this->updateProgress(150, 'above range');
        $this->updateProgress(-10, 'below range');
    }
}
