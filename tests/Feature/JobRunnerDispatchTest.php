<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use JSDevArt\LaravelManagedJobs\Models\ManagedJob;
use JSDevArt\LaravelManagedJobs\Support\JobRunner;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\ArrayPayload;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\CompletingJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\TestOwner;
use JSDevArt\LaravelManagedJobs\Tests\QueueTestCase;
use RuntimeException;

class JobRunnerDispatchTest extends QueueTestCase
{
    public function test_nothing_is_queued_when_the_dispatching_transaction_rolls_back(): void
    {
        Queue::fake();

        $this->assertThrows(
            fn () => DB::transaction(function (): void {
                $this->dispatchManaged(CompletingJob::class);

                throw new RuntimeException('Roll back the caller transaction');
            }),
            RuntimeException::class,
        );

        Queue::assertNothingPushed();
        $this->assertSame(0, ManagedJob::query()->count());
    }

    public function test_it_queues_the_job_once_the_dispatching_transaction_commits(): void
    {
        DB::transaction(function (): void {
            $this->dispatchManaged(CompletingJob::class);

            $this->assertSame(0, DB::table('jobs')->count());
        });

        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_it_rejects_a_class_that_does_not_extend_base_job(): void
    {
        $this->assertThrows(
            fn () => JobRunner::dispatch(TestOwner::class, new ArrayPayload, TestOwner::create()),
            InvalidArgumentException::class,
            TestOwner::class,
        );

        $this->assertSame(0, ManagedJob::query()->count());
        $this->assertSame(0, DB::table('jobs')->count());
    }
}
