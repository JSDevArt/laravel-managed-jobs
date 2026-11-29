<?php

namespace JSDevArt\LaravelManagedJobs\Events;

use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use JSDevArt\LaravelManagedJobs\Enums\JobRequeueReason;
use JSDevArt\LaravelManagedJobs\Models\ManagedJob;
use JSDevArt\LaravelManagedJobs\Support\BroadcastChannelResolver;

class JobRequeued implements ShouldBroadcast
{
    public function __construct(
        public readonly ManagedJob $jobRecord,
        public readonly JobRequeueReason $reason,
    ) {}

    public function broadcastOn(): array
    {
        return BroadcastChannelResolver::forJob($this->jobRecord);
    }

    public function broadcastAs(): string
    {
        return 'job.requeued';
    }

    public function broadcastWith(): array
    {
        return [
            'job_id'   => $this->jobRecord->getKey(),
            'status'   => $this->jobRecord->status->value,
            'attempts' => $this->jobRecord->attempts,
            'reason'   => $this->reason->value,
        ];
    }
}
