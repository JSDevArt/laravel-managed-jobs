<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs;

use JSDevArt\LaravelManagedJobs\Jobs\BaseJob;
use RuntimeException;

class ResumableJob extends BaseJob
{
    public int $tries = 2;

    public function handle(): void
    {
        if ($this->attempts() === 1) {
            $this->saveState(['cursor' => 3]);

            throw new RuntimeException('First attempt fails');
        }

        $this->updateProgress(100, 'resumed at ' . $this->getState()['cursor']);
    }
}
