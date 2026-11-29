<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs;

class UntilProcessingForAnHourJob extends UntilProcessingCompletingJob
{
    public function uniqueFor(): int
    {
        return 3600;
    }
}
