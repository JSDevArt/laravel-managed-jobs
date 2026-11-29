<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Feature;

use Illuminate\Support\Facades\DB;
use JSDevArt\LaravelManagedJobs\Enums\JobStatusEnum;
use JSDevArt\LaravelManagedJobs\Events\JobCompleted;
use JSDevArt\LaravelManagedJobs\Events\JobFailed;
use JSDevArt\LaravelManagedJobs\Events\JobProgressUpdated;
use JSDevArt\LaravelManagedJobs\Events\JobStarted;
use JSDevArt\LaravelManagedJobs\Models\ManagedJob;
use JSDevArt\LaravelManagedJobs\Support\JobRunner;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\ArrayPayload;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\CompletingJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\FileRegisteringJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\OutOfRangeProgressJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\ResumableJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\TestOwner;
use JSDevArt\LaravelManagedJobs\Tests\QueueTestCase;

class OwnerlessJobTest extends QueueTestCase
{
    public function test_an_ownerless_job_is_stored_without_owner_and_runs_from_pending_to_completed(): void
    {
        $record = $this->dispatchOwnerless(CompletingJob::class);

        $this->assertSame(JobStatusEnum::PENDING, $record->fresh()->status);
        $this->assertNull($record->fresh()->owner_type);
        $this->assertNull($record->fresh()->owner_id);
        $this->assertNull($record->owner);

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

    public function test_an_ownerless_job_stores_its_progress_and_fires_progress_events(): void
    {
        $record = $this->dispatchOwnerless(OutOfRangeProgressJob::class);

        $this->runWorker();

        $updates = $this->fired(JobProgressUpdated::class);
        $this->assertSame([100, 0], array_column($updates, 'progress_percentage'));

        $record->refresh();
        $this->assertSame(0, $record->progress_percentage);
        $this->assertSame('below range', $record->progress_message);
    }

    public function test_an_ownerless_job_reads_the_checkpoint_saved_by_its_failed_attempt(): void
    {
        $record = $this->dispatchOwnerless(ResumableJob::class);

        $this->runWorker();

        $record->refresh();
        $this->assertSame(JobStatusEnum::COMPLETED, $record->status);
        $this->assertSame(['cursor' => 3], $record->state);
        $this->assertSame('resumed at 3', $record->progress_message);
        $this->assertCount(2, $this->fired(JobStarted::class));
    }

    public function test_an_ownerless_job_registers_its_files(): void
    {
        $record = $this->dispatchOwnerless(FileRegisteringJob::class);

        $this->runWorker();

        $files = $record->files()->get();
        $this->assertCount(1, $files);
        $this->assertSame('report.csv', $files->first()->filename);
        $this->assertSame(JobStatusEnum::COMPLETED, $record->fresh()->status);
    }

    public function test_owned_by_never_returns_ownerless_jobs(): void
    {
        $owner = TestOwner::create();
        $owned = JobRunner::dispatch(CompletingJob::class, new ArrayPayload, $owner);
        $this->dispatchOwnerless(CompletingJob::class);

        $result = ManagedJob::ownedBy($owner)->get();

        $this->assertSame(2, ManagedJob::query()->count());
        $this->assertCount(1, $result);
        $this->assertTrue($result->first()->is($owned));
    }

    private function dispatchOwnerless(string $job): ManagedJob
    {
        return JobRunner::dispatch($job, new ArrayPayload);
    }
}
