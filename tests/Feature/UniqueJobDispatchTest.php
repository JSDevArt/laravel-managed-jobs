<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Feature;

use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use JSDevArt\LaravelManagedJobs\Enums\JobStatusEnum;
use JSDevArt\LaravelManagedJobs\Events\JobProgressUpdated;
use JSDevArt\LaravelManagedJobs\Events\JobStarted;
use JSDevArt\LaravelManagedJobs\Models\ManagedJob;
use JSDevArt\LaravelManagedJobs\Support\JobRunner;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\ArrayPayload;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\UniqueCompletingJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\UniqueFailingJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\UniqueStoppableLoopJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\TestOwner;
use JSDevArt\LaravelManagedJobs\Tests\QueueTestCase;

class UniqueJobDispatchTest extends QueueTestCase
{
    public function test_a_second_dispatch_while_the_first_is_pending_returns_the_first_record_without_queueing(): void
    {
        $first  = $this->dispatchUnique(UniqueCompletingJob::class, 'report-1');
        $second = $this->dispatchUnique(UniqueCompletingJob::class, 'report-1');

        $this->assertTrue($second->is($first));
        $this->assertSame(1, ManagedJob::query()->count());
        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_a_second_dispatch_while_the_first_is_running_returns_the_first_record(): void
    {
        $first   = $this->dispatchUnique(UniqueCompletingJob::class, 'report-1');
        $seen    = [];
        Event::listen(JobStarted::class, function () use (&$seen): void {
            $seen[] = $this->dispatchUnique(UniqueCompletingJob::class, 'report-1');
        });

        $this->runWorker();

        $this->assertCount(1, $seen);
        $this->assertTrue($seen[0]->is($first));
        $this->assertSame(JobStatusEnum::RUNNING, $seen[0]->status);
        $this->assertSame(1, ManagedJob::query()->count());
        $this->assertCount(1, $this->fired(JobStarted::class));
        $this->assertSame(JobStatusEnum::COMPLETED, $first->fresh()->status);
    }

    public function test_after_the_first_completes_a_new_dispatch_creates_a_record_that_runs(): void
    {
        $first = $this->dispatchUnique(UniqueCompletingJob::class, 'report-1');
        $this->runWorker();

        $second = $this->dispatchUnique(UniqueCompletingJob::class, 'report-1');
        $this->runWorker();

        $this->assertSame(JobStatusEnum::COMPLETED, $first->fresh()->status);
        $this->assertFalse($second->is($first));
        $this->assertSame(JobStatusEnum::COMPLETED, $second->fresh()->status);
    }

    public function test_after_the_first_fails_a_new_dispatch_creates_a_record_that_runs(): void
    {
        $first = $this->dispatchUnique(UniqueFailingJob::class);
        $this->runWorker();

        $second = $this->dispatchUnique(UniqueFailingJob::class);
        $this->runWorker();

        $this->assertSame(JobStatusEnum::FAILED, $first->fresh()->status);
        $this->assertFalse($second->is($first));
        $this->assertNotNull($second->fresh()->started_at);
        $this->assertSame(JobStatusEnum::FAILED, $second->fresh()->status);
    }

    public function test_after_the_first_is_stopped_a_new_dispatch_creates_a_record_that_runs(): void
    {
        $first = $this->dispatchUnique(UniqueStoppableLoopJob::class);
        Event::listen(JobProgressUpdated::class, function (JobProgressUpdated $event) use ($first): void {
            if ($event->jobRecord->is($first) && $event->jobRecord->progress_percentage === 40) {
                ManagedJob::query()->whereKey($first->getKey())->update(['status' => JobStatusEnum::STOPPED]);
            }
        });
        $this->runWorker();

        $second = $this->dispatchUnique(UniqueStoppableLoopJob::class);
        $this->runWorker();

        $this->assertSame(JobStatusEnum::STOPPED, $first->fresh()->status);
        $this->assertFalse($second->is($first));
        $this->assertSame(JobStatusEnum::COMPLETED, $second->fresh()->status);
        $this->assertSame(100, $second->fresh()->progress_percentage);
    }

    public function test_a_record_stopped_while_laravel_still_holds_the_lock_does_not_block_a_new_dispatch(): void
    {
        $first = $this->dispatchUnique(UniqueCompletingJob::class, 'report-1');
        DB::table('jobs')->delete();
        $first->update(['status' => JobStatusEnum::STOPPED]);

        $second = $this->dispatchUnique(UniqueCompletingJob::class, 'report-1');
        $this->runWorker();

        $this->assertFalse($second->is($first));
        $this->assertSame(JobStatusEnum::COMPLETED, $second->fresh()->status);
    }

    public function test_unique_jobs_with_different_keys_create_separate_records(): void
    {
        $first  = $this->dispatchUnique(UniqueCompletingJob::class, 'report-1');
        $second = $this->dispatchUnique(UniqueCompletingJob::class, 'report-2');

        $this->assertFalse($second->is($first));
        $this->assertSame(2, ManagedJob::query()->count());
        $this->assertSame(2, DB::table('jobs')->count());
    }

    public function test_a_running_record_whose_lock_was_released_still_blocks_a_new_dispatch(): void
    {
        $first = $this->dispatchUnique(UniqueCompletingJob::class, 'report-1');
        $first->update(['status' => JobStatusEnum::RUNNING]);
        (new UniqueLock(app(Cache::class)))->release(new UniqueCompletingJob($first));

        $second = $this->dispatchUnique(UniqueCompletingJob::class, 'report-1');

        $this->assertTrue($second->is($first));
        $this->assertSame(1, ManagedJob::query()->count());
        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_a_second_dispatch_with_another_owner_or_payload_leaves_the_first_record_unchanged(): void
    {
        $owner = TestOwner::create();
        $first = JobRunner::dispatch(UniqueCompletingJob::class, new ArrayPayload(['key' => 'report-1', 'rows' => 10]), $owner);

        $returned = [
            JobRunner::dispatch(UniqueCompletingJob::class, new ArrayPayload(['key' => 'report-1', 'rows' => 99]), TestOwner::create(), TestOwner::create()),
            JobRunner::dispatch(UniqueCompletingJob::class, new ArrayPayload(['key' => 'report-1'])),
        ];

        foreach ($returned as $record) {
            $this->assertTrue($record->is($first));
        }

        $stored = $first->fresh();
        $this->assertSame(1, ManagedJob::query()->count());
        $this->assertTrue($stored->owner->is($owner));
        $this->assertSame(['key' => 'report-1', 'rows' => 10], $stored->payload);
        $this->assertNull($stored->triggered_by_id);
    }

    private function dispatchUnique(string $job, string $key = ''): ManagedJob
    {
        return JobRunner::dispatch($job, new ArrayPayload(['key' => $key]), TestOwner::create());
    }
}
