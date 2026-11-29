<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs;

use JSDevArt\LaravelManagedJobs\Jobs\BaseJob;

class FileRegisteringJob extends BaseJob
{
    public function handle(): void
    {
        $this->addFile('exports/report.csv', 'report.csv', 'text/csv', 14);
    }
}
