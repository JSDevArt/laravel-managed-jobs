<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use JSDevArt\LaravelManagedJobs\Enums\JobStatusEnum;
use JSDevArt\LaravelManagedJobs\Events\JobStarted;
use JSDevArt\LaravelManagedJobs\Models\ManagedJob;
use JSDevArt\LaravelManagedJobs\Support\JobRunner;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\ArrayPayload;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\SelfRequeuingBatchJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\UntilProcessingCompletingJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\TestOwner;
use JSDevArt\LaravelManagedJobs\Tests\QueueTestCase;

class UniqueUntilProcessingDispatchTest extends QueueTestCase
{
    public function test_a_second_dispatch_while_the_first_is_pending_returns_the_first_record_without_queueing(): void
    {
        $first  = $this->dispatchUntilProcessing('report-1');
        $second = $this->dispatchUntilProcessing('report-1');

        $this->assertTrue($second->is($first));
        $this->assertSame(JobStatusEnum::PENDING, $first->fresh()->status);
        $this->assertSame(1, ManagedJob::query()->count());
        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_a_second_dispatch_while_the_first_is_running_creates_and_queues_a_new_record(): void
    {
        $first = $this->dispatchUntilProcessing('report-1');
        $seen  = [];
        Event::listen(JobStarted::class, function (JobStarted $event) use ($first, &$seen): void {
            if ($event->jobRecord->is($first)) {
                $seen[] = $this->dispatchUntilProcessing('report-1');
            }
        });

        $this->runWorker();

        $this->assertCount(1, $seen);
        $this->assertFalse($seen[0]->is($first));
        $this->assertSame(JobStatusEnum::PENDING, $seen[0]->status);
        $this->assertSame(2, ManagedJob::query()->count());
        $this->assertCount(2, $this->fired(JobStarted::class));
        $this->assertSame(JobStatusEnum::COMPLETED, $first->fresh()->status);
        $this->assertSame(JobStatusEnum::COMPLETED, $seen[0]->fresh()->status);
    }

    public function test_a_job_that_dispatches_itself_while_running_queues_its_next_run(): void
    {
        $first = JobRunner::dispatch(SelfRequeuingBatchJob::class, new ArrayPayload([
            'key'               => 'import-1',
            'remaining_batches' => 2,
        ]));

        $this->runWorker();

        $runs = ManagedJob::query()->oldest('job_id')->get();
        $this->assertTrue($runs->first()->is($first));
        $this->assertSame([2, 1, 0], $runs->pluck('payload.remaining_batches')->all());
        $this->assertSame(
            [JobStatusEnum::COMPLETED, JobStatusEnum::COMPLETED, JobStatusEnum::COMPLETED],
            $runs->pluck('status')->all(),
        );
        $this->assertSame(0, DB::table('jobs')->count());
    }

    private function dispatchUntilProcessing(string $key): ManagedJob
    {
        return JobRunner::dispatch(UntilProcessingCompletingJob::class, new ArrayPayload(['key' => $key]), TestOwner::create());
    }
}
