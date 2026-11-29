<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs;

use JSDevArt\LaravelManagedJobs\Jobs\BaseJob;
use RuntimeException;

class RetriedFailingJob extends BaseJob
{
    public int $tries = 3;

    public function handle(): void
    {
        $this->saveState(['attempt' => $this->attempts()]);
        $this->updateProgress(50, 'working');

        throw new RuntimeException('Synthetic failure');
    }
}
