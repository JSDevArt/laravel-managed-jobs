<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Feature;

use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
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
use RuntimeException;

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
        $first = $this->dispatchUnique(UniqueCompletingJob::class, 'report-1');
        $seen  = [];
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
        (new UniqueLock(app(CacheRepository::class)))->release(new UniqueCompletingJob($first));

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

    public function test_a_soft_deleted_record_that_is_still_pending_blocks_a_new_dispatch(): void
    {
        $first = $this->dispatchUnique(UniqueCompletingJob::class, 'report-1');
        $first->delete();

        $second = $this->dispatchUnique(UniqueCompletingJob::class, 'report-1');

        $this->assertTrue($second->is($first));
        $this->assertSame(1, ManagedJob::withTrashed()->count());
        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_a_unique_id_longer_than_the_column_is_stored_as_a_fixed_length_key(): void
    {
        $first  = $this->dispatchUnique(UniqueCompletingJob::class, str_repeat('x', 300));
        $second = $this->dispatchUnique(UniqueCompletingJob::class, str_repeat('x', 300));
        $other  = $this->dispatchUnique(UniqueCompletingJob::class, str_repeat('x', 299));

        $this->assertSame(32, strlen($first->fresh()->unique_key));
        $this->assertTrue($second->is($first));
        $this->assertFalse($other->is($first));
    }

    public function test_the_dispatch_lock_is_held_until_the_callers_transaction_commits(): void
    {
        DB::transaction(function (): void {
            $this->dispatchUnique(UniqueCompletingJob::class, 'report-1');

            $this->assertFalse($this->dispatchLock('report-1')->get());
            $this->assertSame(0, DB::table('jobs')->count());
        });

        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertTrue($this->dispatchLock('report-1')->get());
    }

    public function test_the_dispatch_lock_is_released_when_the_existing_record_is_returned(): void
    {
        $this->dispatchUnique(UniqueCompletingJob::class, 'report-1');
        $this->dispatchUnique(UniqueCompletingJob::class, 'report-1');

        $this->assertTrue($this->dispatchLock('report-1')->get());
    }

    public function test_nothing_is_created_or_queued_when_the_callers_transaction_rolls_back(): void
    {
        $this->assertThrows(
            fn () => DB::transaction(function (): void {
                $this->dispatchUnique(UniqueCompletingJob::class, 'report-1');

                throw new RuntimeException('Roll back the caller transaction');
            }),
            RuntimeException::class,
        );

        $this->assertSame(0, ManagedJob::query()->count());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_a_dispatch_waits_while_another_dispatch_of_the_same_job_is_in_flight(): void
    {
        $inFlight = $this->dispatchLock('report-1', 1);
        $this->assertTrue($inFlight->get());
        $startedAt = microtime(true);

        $record = $this->dispatchUnique(UniqueCompletingJob::class, 'report-1');

        $this->assertGreaterThanOrEqual(0.9, microtime(true) - $startedAt);
        $this->assertSame(JobStatusEnum::PENDING, $record->fresh()->status);
        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_an_unsaved_owner_is_rejected_without_creating_a_record(): void
    {
        $this->assertThrows(
            fn () => JobRunner::dispatch(UniqueCompletingJob::class, new ArrayPayload(['key' => 'report-1']), new TestOwner),
            InvalidArgumentException::class,
            'must be saved',
        );

        $this->assertSame(0, ManagedJob::query()->count());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    private function dispatchLock(string $key, int $seconds = 0): Lock
    {
        return Cache::lock('managed-jobs:dispatch:' . UniqueCompletingJob::class . ':' . hash('xxh128', $key), $seconds);
    }

    private function dispatchUnique(string $job, string $key = ''): ManagedJob
    {
        return JobRunner::dispatch($job, new ArrayPayload(['key' => $key]), TestOwner::create());
    }
}
