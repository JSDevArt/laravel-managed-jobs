<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;

class UniqueCompletingJob extends CompletingJob implements ShouldBeUnique
{
    public function uniqueId(): string
    {
        return $this->jobExecution->payload['key'] ?? '';
    }
}
