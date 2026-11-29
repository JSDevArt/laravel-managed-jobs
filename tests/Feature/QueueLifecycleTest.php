<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use JSDevArt\LaravelManagedJobs\Enums\JobStatusEnum;
use JSDevArt\LaravelManagedJobs\Events\JobCompleted;
use JSDevArt\LaravelManagedJobs\Events\JobFailed;
use JSDevArt\LaravelManagedJobs\Events\JobProgressUpdated;
use JSDevArt\LaravelManagedJobs\Events\JobStarted;
use JSDevArt\LaravelManagedJobs\Models\ManagedJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\CompletingJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\FailingJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\ResumableJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\StoppableLoopJob;
use JSDevArt\LaravelManagedJobs\Tests\QueueTestCase;

class QueueLifecycleTest extends QueueTestCase
{
    public function test_a_queued_job_moves_from_pending_to_running_to_completed(): void
    {
        $record = $this->dispatchManaged(CompletingJob::class);

        $this->assertSame(JobStatusEnum::PENDING, $record->fresh()->status);
        $this->assertSame(1, DB::table('jobs')->count());

        $this->runWorker();

        $record->refresh();
        $this->assertSame(JobStatusEnum::COMPLETED, $record->status);
        $this->assertNotNull($record->started_at);
        $this->assertNotNull($record->finished_at);
        $this->assertSame(0, DB::table('jobs')->count());

        $this->assertSame(JobStatusEnum::RUNNING, $this->fired(JobStarted::class)[0]['status']);
        $this->assertSame(JobStatusEnum::COMPLETED, $this->fired(JobCompleted::class)[0]['status']);
        $this->assertSame([], $this->fired(JobFailed::class));
    }

    public function test_a_job_that_throws_with_one_attempt_ends_failed_with_its_reason(): void
    {
        $record = $this->dispatchManaged(FailingJob::class);

        $this->runWorker();

        $record->refresh();
        $this->assertSame(JobStatusEnum::FAILED, $record->status);
        $this->assertSame('Synthetic failure', $record->failed_reason);
        $this->assertNotNull($record->finished_at);
        $this->assertCount(1, $this->fired(JobFailed::class));
        $this->assertSame([], $this->fired(JobCompleted::class));
        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    public function test_a_job_with_two_attempts_completes_when_the_second_attempt_succeeds(): void
    {
        $record = $this->dispatchManaged(ResumableJob::class);

        $this->runWorker();

        $record->refresh();
        $this->assertSame(JobStatusEnum::COMPLETED, $record->status);
        $this->assertNull($record->failed_reason);
        $this->assertCount(2, $this->fired(JobStarted::class));
        $this->assertCount(1, $this->fired(JobCompleted::class));
        $this->assertSame([], $this->fired(JobFailed::class));
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_a_job_stopped_from_outside_returns_on_its_next_loop_and_stays_stopped(): void
    {
        $record = $this->dispatchManaged(StoppableLoopJob::class);

        Event::listen(JobProgressUpdated::class, function (JobProgressUpdated $event): void {
            if ($event->jobRecord->progress_percentage === 40) {
                ManagedJob::query()
                    ->whereKey($event->jobRecord->getKey())
                    ->update(['status' => JobStatusEnum::STOPPED]);
            }
        });

        $this->runWorker();

        $record->refresh();
        $this->assertSame(JobStatusEnum::STOPPED, $record->status);
        $this->assertNotNull($record->finished_at);
        $this->assertSame(40, $record->progress_percentage);
        $this->assertCount(2, $this->fired(JobProgressUpdated::class));
        $this->assertSame([], $this->fired(JobCompleted::class));
    }
}
