<?php

namespace JSDevArt\LaravelManagedJobs\Support;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobReleasedAfterException;
use JSDevArt\LaravelManagedJobs\Enums\JobRequeueReason;
use JSDevArt\LaravelManagedJobs\Enums\JobStatusEnum;
use JSDevArt\LaravelManagedJobs\Events\JobRequeued;
use JSDevArt\LaravelManagedJobs\Models\ManagedJob;
use WeakMap;

/**
 * Remembers which queue deliveries the lifecycle tracking picked up, keyed
 * weakly by the queue job so long-lived workers never accumulate entries.
 */
class DeliveryTracker
{
    private WeakMap $deliveries;

    public function __construct()
    {
        $this->deliveries = new WeakMap;
    }

    public function track(Job $delivery, ManagedJob $record): void
    {
        $this->deliveries[$delivery] = $record;
    }

    public function isTracked(Job $delivery): bool
    {
        return isset($this->deliveries[$delivery]);
    }

    public function handleReleasedAfterException(JobReleasedAfterException $event): void
    {
        $record = $this->deliveries[$event->job] ?? null;

        if ($record === null) {
            return;
        }

        $this->markWaiting($record, JobRequeueReason::EXCEPTION);
    }

    /**
     * RUNNING → PENDING while the queue holds the job for another attempt.
     * Any other status (STOPPED, FAILED, ...) is left untouched, and so is a
     * record another worker already picked up for a later attempt.
     */
    public function markWaiting(ManagedJob $record, JobRequeueReason $reason): void
    {
        $moved = ManagedJob::query()
            ->whereKey($record->getKey())
            ->where('status', JobStatusEnum::RUNNING)
            ->where('attempts', $record->attempts)
            ->update(['status' => JobStatusEnum::PENDING]);

        if ($moved === 0) {
            return;
        }

        event(new JobRequeued($record->refresh(), $reason));
    }
}
