<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use JSDevArt\LaravelManagedJobs\Jobs\BaseJob;
use JSDevArt\LaravelManagedJobs\Support\JobRunner;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\ArrayPayload;

class SelfRequeuingBatchJob extends BaseJob implements ShouldBeUniqueUntilProcessing
{
    public function uniqueId(): string
    {
        return $this->jobExecution->payload['key'];
    }

    public function handle(): void
    {
        $remaining = $this->jobExecution->payload['remaining_batches'];

        if ($remaining === 0) {
            return;
        }

        JobRunner::dispatch(self::class, new ArrayPayload([
            'key'               => $this->uniqueId(),
            'remaining_batches' => $remaining - 1,
        ]));
    }
}
