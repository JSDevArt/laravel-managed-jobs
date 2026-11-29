<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;

class UntilProcessingCompletingJob extends CompletingJob implements ShouldBeUniqueUntilProcessing
{
    public function uniqueId(): string
    {
        return $this->jobExecution->payload['key'] ?? '';
    }
}
