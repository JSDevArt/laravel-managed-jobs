<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use JSDevArt\LaravelManagedJobs\Enums\JobRequeueReason;
use JSDevArt\LaravelManagedJobs\Enums\JobStatusEnum;
use JSDevArt\LaravelManagedJobs\Events\JobCompleted;
use JSDevArt\LaravelManagedJobs\Events\JobFailed;
use JSDevArt\LaravelManagedJobs\Events\JobProgressUpdated;
use JSDevArt\LaravelManagedJobs\Events\JobRequeued;
use JSDevArt\LaravelManagedJobs\Events\JobStarted;
use JSDevArt\LaravelManagedJobs\Models\ManagedJob;
use JSDevArt\LaravelManagedJobs\Support\DeliveryTracker;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\RetriedFailingJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\UniqueRetriedFailingJob;
use JSDevArt\LaravelManagedJobs\Tests\QueueTestCase;

class RetryLifecycleTest extends QueueTestCase
{
    public function test_a_failed_attempt_with_attempts_left_waits_in_pending_until_picked_up_again(): void
    {
        $record = $this->dispatchManaged(RetriedFailingJob::class);
        $this->assertSame(0, $record->fresh()->attempts);

        $this->runWorkerOnce();

        $record->refresh();
        $this->assertSame(JobStatusEnum::PENDING, $record->status);
        $this->assertSame(1, $record->attempts);
        $this->assertNull($record->failed_reason);
        $this->assertNull($record->finished_at);
        $this->assertSame([], $this->fired(JobFailed::class));

        $this->runWorkerOnce();

        $this->assertSame(JobStatusEnum::RUNNING, $this->fired(JobStarted::class)[1]['status']);
        $this->assertSame(2, $this->fired(JobStarted::class)[1]['attempts']);
        $this->assertSame(['attempt' => 2], $record->fresh()->state);
    }

    public function test_a_job_that_fails_every_attempt_ends_failed_with_its_reason(): void
    {
        $record = $this->dispatchManaged(RetriedFailingJob::class);

        $this->runWorker();

        $record->refresh();
        $this->assertSame(JobStatusEnum::FAILED, $record->status);
        $this->assertSame(3, $record->attempts);
        $this->assertSame('Synthetic failure', $record->failed_reason);
        $this->assertNotNull($record->finished_at);
        $this->assertCount(3, $this->fired(JobStarted::class));
        $this->assertCount(2, $this->fired(JobRequeued::class));
        $this->assertCount(1, $this->fired(JobFailed::class));
        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    public function test_each_requeue_after_an_exception_fires_job_requeued_with_its_count(): void
    {
        Event::fake([JobRequeued::class]);

        $record = $this->dispatchManaged(RetriedFailingJob::class);

        $this->runWorker();

        $counts = [];
        Event::assertDispatched(JobRequeued::class, function (JobRequeued $event) use ($record, &$counts): bool {
            $counts[] = $event->jobRecord->attempts;

            return $event->jobRecord->is($record) && $event->reason === JobRequeueReason::EXCEPTION;
        });
        Event::assertDispatchedTimes(JobRequeued::class, 2);
        $this->assertSame([1, 2], $counts);
    }

    public function test_a_stopped_job_that_the_queue_retries_stays_stopped(): void
    {
        $record = $this->dispatchManaged(RetriedFailingJob::class);
        $this->stopWhenProgressIsReported();

        $this->runWorker();

        $record->refresh();
        $this->assertSame(JobStatusEnum::STOPPED, $record->status);
        $this->assertNotNull($record->finished_at);
        $this->assertSame(['attempt' => 1], $record->state);
        $this->assertCount(1, $this->fired(JobStarted::class));
        $this->assertSame([], $this->fired(JobRequeued::class));
        $this->assertSame([], $this->fired(JobFailed::class));
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_a_job_stopped_while_waiting_for_a_retry_does_not_run_again(): void
    {
        $record = $this->dispatchManaged(RetriedFailingJob::class);

        $this->runWorkerOnce();
        $this->assertSame(JobStatusEnum::PENDING, $record->fresh()->status);

        ManagedJob::query()->whereKey($record->getKey())->update(['status' => JobStatusEnum::STOPPED]);

        $this->runWorker();

        $record->refresh();
        $this->assertSame(JobStatusEnum::STOPPED, $record->status);
        $this->assertNotNull($record->finished_at);
        $this->assertSame(['attempt' => 1], $record->state);
        $this->assertCount(1, $this->fired(JobStarted::class));
        $this->assertCount(1, $this->fired(JobProgressUpdated::class));
        $this->assertSame([], $this->fired(JobCompleted::class));
        $this->assertSame([], $this->fired(JobFailed::class));
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_a_late_requeue_does_not_overwrite_a_later_pickup(): void
    {
        Event::fake([JobRequeued::class]);

        $record = $this->dispatchManaged(RetriedFailingJob::class);
        $staleDelivery = $record->fresh()->forceFill(['attempts' => 1]);
        ManagedJob::query()->whereKey($record->getKey())->update([
            'status'   => JobStatusEnum::RUNNING,
            'attempts' => 2,
        ]);

        app(DeliveryTracker::class)->markWaiting($staleDelivery, JobRequeueReason::EXCEPTION);

        $record->refresh();
        $this->assertSame(JobStatusEnum::RUNNING, $record->status);
        $this->assertSame(2, $record->attempts);
        Event::assertNotDispatched(JobRequeued::class);
    }

    public function test_a_unique_job_waiting_for_a_retry_is_returned_by_a_repeated_dispatch(): void
    {
        $first = $this->dispatchManaged(UniqueRetriedFailingJob::class);

        $this->runWorkerOnce();
        $this->assertSame(JobStatusEnum::PENDING, $first->fresh()->status);

        $second = $this->dispatchManaged(UniqueRetriedFailingJob::class);

        $this->assertTrue($second->is($first));
        $this->assertSame(1, ManagedJob::query()->count());
        $this->assertSame(1, $this->queuedManagedJobs());
    }

    private function stopWhenProgressIsReported(): void
    {
        Event::listen(JobProgressUpdated::class, function (JobProgressUpdated $event): void {
            ManagedJob::query()
                ->whereKey($event->jobRecord->getKey())
                ->update(['status' => JobStatusEnum::STOPPED]);
        });
    }
}
