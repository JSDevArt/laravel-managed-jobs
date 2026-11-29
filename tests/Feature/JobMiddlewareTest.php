<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Feature;

use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use JSDevArt\LaravelManagedJobs\Enums\JobRequeueReason;
use JSDevArt\LaravelManagedJobs\Enums\JobStatusEnum;
use JSDevArt\LaravelManagedJobs\Events\JobCompleted;
use JSDevArt\LaravelManagedJobs\Events\JobFailed;
use JSDevArt\LaravelManagedJobs\Events\JobProgressUpdated;
use JSDevArt\LaravelManagedJobs\Events\JobRequeued;
use JSDevArt\LaravelManagedJobs\Events\JobStarted;
use JSDevArt\LaravelManagedJobs\Jobs\Middleware\EnsureLifecycleIsTracked;
use JSDevArt\LaravelManagedJobs\Models\ManagedJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\ArrayPayload;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\CompletingJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\OverlappingJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\OverriddenMiddlewareJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\PresetMiddlewareJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\ProgressMiddleware;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\TestOwner;
use JSDevArt\LaravelManagedJobs\Tests\QueueTestCase;

class JobMiddlewareTest extends QueueTestCase
{
    public function test_middleware_declared_in_job_middleware_runs_with_lifecycle_tracking(): void
    {
        $record = $this->dispatchManaged(OverlappingJob::class);

        $this->assertSame(JobStatusEnum::PENDING, $record->fresh()->status);

        $this->runWorker();

        $record->refresh();
        $this->assertSame(JobStatusEnum::COMPLETED, $record->status);
        $this->assertSame(1, $record->attempts);
        $this->assertSame(100, $record->progress_percentage);
        $this->assertSame(JobStatusEnum::RUNNING, $this->fired(JobStarted::class)[0]['status']);
        $this->assertSame(JobStatusEnum::COMPLETED, $this->fired(JobCompleted::class)[0]['status']);
        $this->assertSame([], $this->fired(JobRequeued::class));
    }

    public function test_middleware_added_with_through_at_dispatch_runs_with_lifecycle_tracking(): void
    {
        $record = $this->createRecord(CompletingJob::class);

        CompletingJob::dispatch($record)->through([new ProgressMiddleware]);

        $this->runWorker();

        $record->refresh();
        $this->assertSame(JobStatusEnum::COMPLETED, $record->status);
        $this->assertSame('through middleware', $this->fired(JobProgressUpdated::class)[0]['progress_message']);
        $this->assertSame(JobStatusEnum::RUNNING, $this->fired(JobProgressUpdated::class)[0]['status']);
        $this->assertCount(1, $this->fired(JobStarted::class));
        $this->assertCount(1, $this->fired(JobCompleted::class));
    }

    public function test_overriding_middleware_without_the_package_middleware_fails_on_first_run(): void
    {
        $record = $this->dispatchManaged(OverriddenMiddlewareJob::class);

        $this->runWorker();

        $record->refresh();
        $this->assertSame(JobStatusEnum::FAILED, $record->status);
        $this->assertStringContainsString('jobMiddleware()', $record->failed_reason);
        $this->assertStringContainsString(OverriddenMiddlewareJob::class, $record->failed_reason);
        $this->assertNotNull($record->finished_at);
        $this->assertSame(0, $record->progress_percentage);
        $this->assertSame([], $this->fired(JobStarted::class));
        $this->assertCount(1, $this->fired(JobFailed::class));
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_through_at_dispatch_keeps_the_overridden_middleware_detection(): void
    {
        $record = $this->createRecord(OverriddenMiddlewareJob::class);

        OverriddenMiddlewareJob::dispatch($record)->through([new ProgressMiddleware]);

        $this->runWorker();

        $record->refresh();
        $this->assertSame(JobStatusEnum::FAILED, $record->status);
        $this->assertStringContainsString('jobMiddleware()', $record->failed_reason);
        $this->assertSame(0, $record->progress_percentage);
        $this->assertSame([], $this->fired(JobStarted::class));
    }

    public function test_middleware_set_before_the_base_constructor_is_kept(): void
    {
        $job = new PresetMiddlewareJob($this->createRecord(CompletingJob::class));

        $this->assertInstanceOf(EnsureLifecycleIsTracked::class, $job->middleware[0]);
        $this->assertInstanceOf(ProgressMiddleware::class, $job->middleware[1]);
        $this->assertCount(2, $job->middleware);
    }

    public function test_a_job_released_by_without_overlapping_waits_in_pending_without_failing(): void
    {
        Event::fake([JobRequeued::class]);

        $record = $this->dispatchManaged(OverlappingJob::class);
        $lock   = Cache::lock((new WithoutOverlapping('report'))->getLockKey(new OverlappingJob($record)), 60);
        $lock->get();

        $this->runWorkerOnce();

        $record->refresh();
        $this->assertSame(JobStatusEnum::PENDING, $record->status);
        $this->assertSame(1, $record->attempts);
        $this->assertNull($record->failed_reason);
        $this->assertNull($record->finished_at);
        $this->assertSame(0, $record->progress_percentage);
        $this->assertSame(1, $this->queuedManagedJobs());
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame([], $this->fired(JobFailed::class));
        Event::assertDispatchedTimes(JobRequeued::class, 1);
        Event::assertDispatched(JobRequeued::class, fn (JobRequeued $event): bool =>
            $event->jobRecord->is($record)
            && $event->jobRecord->attempts === 1
            && $event->reason === JobRequeueReason::MIDDLEWARE);

        $lock->release();
        $this->runWorker();

        $record->refresh();
        $this->assertSame(JobStatusEnum::COMPLETED, $record->status);
        $this->assertSame(2, $record->attempts);
    }

    public function test_a_job_stopped_while_waiting_stays_stopped_when_the_worker_fails_it_for_exhausted_attempts(): void
    {
        $record = $this->dispatchManaged(OverlappingJob::class);
        Cache::lock((new WithoutOverlapping('report'))->getLockKey(new OverlappingJob($record)), 60)->get();

        $this->runWorkerOnce();
        $this->runWorkerOnce();
        $this->runWorkerOnce();
        $this->assertSame(3, $record->fresh()->attempts);
        $this->assertSame(JobStatusEnum::PENDING, $record->fresh()->status);

        ManagedJob::query()->whereKey($record->getKey())->update(['status' => JobStatusEnum::STOPPED]);

        $this->runWorker();

        $record->refresh();
        $this->assertSame(JobStatusEnum::STOPPED, $record->status);
        $this->assertNull($record->failed_reason);
        $this->assertNotNull($record->finished_at);
        $this->assertSame([], $this->fired(JobFailed::class));
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertSame(0, $this->queuedManagedJobs());
    }

    private function createRecord(string $type): ManagedJob
    {
        return ManagedJob::create([
            'type'       => $type,
            'status'     => JobStatusEnum::PENDING,
            'payload'    => (new ArrayPayload)->toArray(),
            'owner_type' => (new TestOwner)->getMorphClass(),
            'owner_id'   => TestOwner::create()->getKey(),
        ]);
    }
}
