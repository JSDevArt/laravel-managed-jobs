<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs;

use JSDevArt\LaravelManagedJobs\Jobs\BaseJob;

class CompletingJob extends BaseJob
{
    public function handle(): void {}
}
