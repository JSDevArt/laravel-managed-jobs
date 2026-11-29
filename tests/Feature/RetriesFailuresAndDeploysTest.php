<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Feature;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use JSDevArt\LaravelManagedJobs\Enums\JobStatusEnum;
use JSDevArt\LaravelManagedJobs\Events\JobCompleted;
use JSDevArt\LaravelManagedJobs\Events\JobFailed;
use JSDevArt\LaravelManagedJobs\Events\JobProgressUpdated;
use JSDevArt\LaravelManagedJobs\Events\JobRequeued;
use JSDevArt\LaravelManagedJobs\Events\JobStarted;
use JSDevArt\LaravelManagedJobs\Models\ManagedJob;
use JSDevArt\LaravelManagedJobs\Support\JobRunner;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\ArrayPayload;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\BackoffJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\CompletingJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\DeadlineJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\FailingJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\FlakyImportRowsJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\LongRunningJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\ValidatingJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\TestOwner;
use JSDevArt\LaravelManagedJobs\Tests\QueueTestCase;

class RetriesFailuresAndDeploysTest extends QueueTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-03-10 12:00:00'));
    }

    public function test_tries_and_backoff_wait_between_attempts_and_complete_the_same_record(): void
    {
        $record = $this->dispatchManaged(BackoffJob::class);

        $this->runWorker();
        $this->assertSame(JobStatusEnum::PENDING, $record->fresh()->status);
        $this->assertSame(1, $record->fresh()->attempts);
        $this->assertSame(now()->addSeconds(10)->getTimestamp(), DB::table('jobs')->value('available_at'));

        $this->travel(10)->seconds();
        $this->runWorker();
        $this->assertSame(now()->addSeconds(30)->getTimestamp(), DB::table('jobs')->value('available_at'));

        $this->travel(30)->seconds();
        $this->runWorker();

        $this->assertSame(JobStatusEnum::COMPLETED, $record->fresh()->status);
        $this->assertSame(3, $record->fresh()->attempts);
        $this->assertSame(1, ManagedJob::count());
        $this->assertCount(3, $this->fired(JobStarted::class));
        $this->assertCount(2, $this->fired(JobRequeued::class));
        $this->assertSame([], $this->fired(JobFailed::class));
    }

    public function test_retry_until_keeps_retrying_until_the_deadline_and_then_fails(): void
    {
        $record = $this->dispatchManaged(DeadlineJob::class);

        foreach (range(1, 6) as $pickup) {
            $this->runWorker();
            $this->travel(61)->seconds();
        }

        $record->refresh();
        $this->assertSame(JobStatusEnum::FAILED, $record->status);
        $this->assertStringContainsString('attempted too many times', $record->failed_reason);
        $this->assertCount(1, $this->fired(JobFailed::class));
        $this->assertCount(5, $this->fired(JobStarted::class));
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_fail_marks_the_record_failed_without_using_the_remaining_tries(): void
    {
        $record = $this->dispatchManaged(ValidatingJob::class);

        $this->runWorker();

        $record->refresh();
        $this->assertSame(JobStatusEnum::FAILED, $record->status);
        $this->assertSame('The payload has no invoice_id.', $record->failed_reason);
        $this->assertNotNull($record->finished_at);
        $this->assertCount(1, $this->fired(JobStarted::class));
        $this->assertSame([], $this->fired(JobCompleted::class));
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    public function test_a_retried_attempt_resumes_from_the_saved_checkpoint(): void
    {
        Cache::put(FlakyImportRowsJob::FAILURES_LEFT, 1);
        $record = $this->dispatchRows();

        $this->runWorker();

        $record->refresh();
        $this->assertSame(JobStatusEnum::COMPLETED, $record->status);
        $this->assertSame(['next' => 4], $record->state);
        $this->assertSame([25, 50, 75, 100], $this->progressValues());
        $this->assertCount(2, $this->fired(JobStarted::class));
    }

    public function test_a_redelivered_job_after_a_dead_worker_reuses_its_record(): void
    {
        config(['queue.connections.database.retry_after' => 150]);
        $record = $this->dispatchManaged(LongRunningJob::class);
        $this->simulateWorkerDiedDuringAttempt($record);

        $this->runWorker();
        $this->assertSame(JobStatusEnum::RUNNING, $record->fresh()->status);

        $this->travel(151)->seconds();
        $this->runWorker();

        $record->refresh();
        $this->assertSame(JobStatusEnum::COMPLETED, $record->status);
        $this->assertSame(100, $record->progress_percentage);
        $this->assertSame(1, ManagedJob::count());
    }

    public function test_a_redelivered_job_without_attempts_left_fails_without_running_it(): void
    {
        config(['queue.connections.database.retry_after' => 150]);
        $record = $this->dispatchManaged(FailingJob::class);
        $this->simulateWorkerDiedDuringAttempt($record);

        $this->travel(151)->seconds();
        $this->runWorker();

        $record->refresh();
        $this->assertSame(JobStatusEnum::FAILED, $record->status);
        $this->assertStringContainsString('attempted too many times', $record->failed_reason);
        $this->assertSame([], $this->fired(JobStarted::class));
    }

    public function test_manually_retrying_a_failed_job_reuses_its_record_and_checkpoint(): void
    {
        Cache::put(FlakyImportRowsJob::FAILURES_LEFT, 2);
        $record = $this->dispatchRows();
        $this->runWorker();
        $failed = $record->fresh();
        $this->assertSame(JobStatusEnum::FAILED, $failed->status);
        $this->assertSame(['next' => 2], $failed->state);

        $this->travel(1)->minutes();
        $this->artisan('queue:retry', ['id' => ['all']])->assertSuccessful();
        $this->runWorker();

        $record->refresh();
        $this->assertSame(JobStatusEnum::COMPLETED, $record->status);
        $this->assertSame(['next' => 4], $record->state);
        $this->assertTrue($record->finished_at->greaterThan($failed->finished_at));
        $this->assertSame(JobStatusEnum::RUNNING, $this->fired(JobStarted::class)[2]['status']);
        $this->assertSame([25, 50, 75, 100], $this->progressValues());
        $this->assertSame(1, ManagedJob::count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_manually_retrying_a_job_whose_record_was_pruned_fails_without_running_it(): void
    {
        $record = $this->dispatchManaged(FailingJob::class);
        $this->runWorker();
        config(['managed-jobs.pruning.enabled' => true]);
        $this->travel(31)->days();
        $this->artisan('model:prune', ['--model' => [ManagedJob::class]])->assertSuccessful();
        $this->assertNull(ManagedJob::withTrashed()->find($record->getKey()));

        $this->retryAllFailedJobsAllowingMissingModels();
        $this->runWorker();

        $this->assertSame(0, ManagedJob::withTrashed()->count());
        $this->assertCount(1, $this->fired(JobStarted::class));
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    public function test_a_scheduled_managed_job_creates_a_new_record_on_every_run(): void
    {
        $owner = TestOwner::create();

        Schedule::call(function () use ($owner) {
            JobRunner::dispatch(CompletingJob::class, new ArrayPayload, $owner);
        })->dailyAt('02:00')->name('nightly-report');

        $this->travelTo(Carbon::parse('2026-03-11 02:00:00'));
        $this->artisan('schedule:run')->assertSuccessful();
        $this->runWorker();
        $first = ManagedJob::sole();

        $this->travelTo(Carbon::parse('2026-03-12 02:00:00'));
        $this->artisan('schedule:run')->assertSuccessful();
        $this->runWorker();

        $records = ManagedJob::query()->orderBy('job_id')->get();
        $this->assertCount(2, $records);
        $this->assertTrue($records[0]->is($first));
        $this->assertTrue($records[0]->finished_at->equalTo($first->finished_at));
        $this->assertSame(JobStatusEnum::COMPLETED, $records[1]->status);
        $this->assertTrue($records[1]->finished_at->greaterThan($first->finished_at));
    }

    private function retryAllFailedJobsAllowingMissingModels(): void
    {
        try {
            Artisan::call('queue:retry', ['id' => ['all']]);
        } catch (ModelNotFoundException) {
            return;
        }
    }

    private function dispatchRows(): ManagedJob
    {
        return JobRunner::dispatch(
            FlakyImportRowsJob::class,
            new ArrayPayload(['rows' => ['row-1', 'row-2', 'row-3', 'row-4']]),
            TestOwner::create(),
        );
    }

    private function progressValues(): array
    {
        return array_column($this->fired(JobProgressUpdated::class), 'progress_percentage');
    }

    private function simulateWorkerDiedDuringAttempt(ManagedJob $record): void
    {
        DB::table('jobs')->update(['attempts' => 1, 'reserved_at' => now()->getTimestamp()]);
        $record->update(['status' => JobStatusEnum::RUNNING, 'started_at' => now()]);
    }
}
