<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs;

use JSDevArt\LaravelManagedJobs\Jobs\BaseJob;
use JSDevArt\LaravelManagedJobs\Models\ManagedJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\ProgressMiddleware;

class PresetMiddlewareJob extends BaseJob
{
    public function __construct(ManagedJob $jobExecution)
    {
        $this->middleware = [new ProgressMiddleware];

        parent::__construct($jobExecution);
    }

    public function handle(): void {}
}
