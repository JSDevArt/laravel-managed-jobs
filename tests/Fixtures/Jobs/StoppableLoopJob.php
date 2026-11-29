<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs;

use JSDevArt\LaravelManagedJobs\Jobs\BaseJob;

class StoppableLoopJob extends BaseJob
{
    public function handle(): void
    {
        foreach (range(1, 5) as $step) {
            if ($this->isStopped()) {
                return;
            }

            $this->updateProgress($step * 20, "step {$step}");
        }
    }
}
