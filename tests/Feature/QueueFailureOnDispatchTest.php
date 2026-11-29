<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use JSDevArt\LaravelManagedJobs\Enums\JobStatusEnum;
use JSDevArt\LaravelManagedJobs\Events\JobCompleted;
use JSDevArt\LaravelManagedJobs\Events\JobFailed;
use JSDevArt\LaravelManagedJobs\Events\JobStarted;
use JSDevArt\LaravelManagedJobs\Models\ManagedJob;
use JSDevArt\LaravelManagedJobs\Support\JobRunner;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\ArrayPayload;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\CompletingJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\FailingJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\UniqueCompletingJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\UntilProcessingCompletingJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Queue\UnacknowledgedQueue;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Queue\UnreachableQueue;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\TestOwner;
use JSDevArt\LaravelManagedJobs\Tests\QueueTestCase;
use RuntimeException;

class QueueFailureOnDispatchTest extends QueueTestCase
{
    private const REFUSED = 'Connection refused by the queue server';

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('queue.connections.unreachable', ['driver' => 'unreachable']);
        $app['config']->set('queue.connections.unacknowledged', ['driver' => 'unacknowledged']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerQueueDriver('unreachable', UnreachableQueue::class);
        $this->registerQueueDriver('unacknowledged', UnacknowledgedQueue::class);
    }

    public function test_a_job_that_could_not_be_queued_fails_its_record_and_rethrows(): void
    {
        $record = $this->dispatchFailingToQueue(CompletingJob::class);

        $this->assertNotQueued($record);
    }

    public function test_a_unique_job_that_could_not_be_queued_fails_its_record_and_the_next_dispatch_is_queued(): void
    {
        $record = $this->dispatchFailingToQueue(UniqueCompletingJob::class);

        $this->assertNotQueued($record);
        $this->assertNextDispatchIsQueued(UniqueCompletingJob::class, $record);
    }

    public function test_a_unique_until_processing_job_that_could_not_be_queued_fails_its_record_and_the_next_dispatch_is_queued(): void
    {
        $record = $this->dispatchFailingToQueue(UntilProcessingCompletingJob::class);

        $this->assertNotQueued($record);
        $this->assertNextDispatchIsQueued(UntilProcessingCompletingJob::class, $record);
    }

    public function test_a_queue_error_before_accepting_the_job_leaves_the_unique_key_free(): void
    {
        $record = $this->dispatchFailingToQueue(UniqueCompletingJob::class);

        $this->assertNotQueued($record);
        $dispatchLock = Cache::lock('managed-jobs:dispatch:' . UniqueCompletingJob::class . ':' . $record->unique_key);
        $this->assertTrue($dispatchLock->get());
        $dispatchLock->release();
        $this->assertNextDispatchIsQueued(UniqueCompletingJob::class, $record);
    }

    public function test_a_job_accepted_by_a_queue_that_then_errors_fails_its_record_and_still_runs_normally(): void
    {
        $record = $this->dispatchFailingToQueue(CompletingJob::class, 'unacknowledged', 'The queue server closed the connection before replying');

        $this->assertSame(JobStatusEnum::FAILED, $record->status);
        $this->assertSame(1, DB::table('jobs')->count());

        $this->runWorker();

        $ran = $record->fresh();
        $this->assertSame(JobStatusEnum::COMPLETED, $ran->status);
        $this->assertNotNull($ran->started_at);
        $this->assertSame(JobStatusEnum::RUNNING, $this->fired(JobStarted::class)[0]['status']);
        $this->assertCount(1, $this->fired(JobCompleted::class));
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_when_saving_the_failed_status_also_fails_the_queue_error_is_thrown_and_the_record_stays_pending(): void
    {
        Exceptions::fake();
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER reject_failed_status BEFORE UPDATE OF status ON managed_jobs
            WHEN NEW.status = 'failed'
            BEGIN
                SELECT RAISE(ABORT, 'Database went away');
            END
            SQL);

        $this->assertThrows(
            fn () => JobRunner::dispatch(UniqueCompletingJob::class, new ArrayPayload(['key' => 'report-1']), connection: 'unreachable'),
            RuntimeException::class,
            self::REFUSED,
        );

        $this->assertSame(JobStatusEnum::PENDING, ManagedJob::query()->sole()->status);
        $this->assertSame(0, DB::table('jobs')->count());
        Exceptions::assertReported(fn (QueryException $e): bool => str_contains($e->getMessage(), 'Database went away'));
    }

    public function test_a_new_dispatch_after_a_record_that_could_not_be_queued_creates_and_queues_another_record(): void
    {
        foreach ([CompletingJob::class, UniqueCompletingJob::class, UntilProcessingCompletingJob::class] as $job) {
            $failed = $this->dispatchFailingToQueue($job);

            $this->assertNextDispatchIsQueued($job, $failed);
        }

        $this->assertSame(3, ManagedJob::query()->where('status', JobStatusEnum::FAILED)->count());
        $this->assertSame(3, ManagedJob::query()->where('status', JobStatusEnum::PENDING)->count());
    }

    public function test_a_job_that_fails_while_running_on_the_sync_connection_keeps_its_own_failure_reason(): void
    {
        $this->assertThrows(
            fn () => JobRunner::dispatch(FailingJob::class, new ArrayPayload, TestOwner::create(), connection: 'sync'),
            RuntimeException::class,
            'Synthetic failure',
        );

        $record = ManagedJob::query()->sole();
        $this->assertSame(JobStatusEnum::FAILED, $record->status);
        $this->assertSame('Synthetic failure', $record->failed_reason);
        $this->assertCount(1, $this->fired(JobFailed::class));
    }

    private function dispatchFailingToQueue(string $job, string $connection = 'unreachable', string $message = self::REFUSED): ManagedJob
    {
        $this->assertThrows(
            fn () => JobRunner::dispatch($job, new ArrayPayload(['key' => 'report-1']), TestOwner::create(), connection: $connection),
            RuntimeException::class,
            $message,
        );

        return ManagedJob::query()->where('type', $job)->latest('job_id')->firstOrFail();
    }

    private function assertNotQueued(ManagedJob $record): void
    {
        $this->assertSame(JobStatusEnum::FAILED, $record->status);
        $this->assertSame('The job could not be queued: ' . self::REFUSED, $record->failed_reason);
        $this->assertNotNull($record->finished_at);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    private function assertNextDispatchIsQueued(string $job, ManagedJob $failed): void
    {
        $queuedBefore = DB::table('jobs')->count();

        $next = JobRunner::dispatch($job, new ArrayPayload(['key' => 'report-1']), TestOwner::create());

        $this->assertFalse($next->is($failed));
        $this->assertSame(JobStatusEnum::PENDING, $next->fresh()->status);
        $this->assertSame(JobStatusEnum::FAILED, $failed->fresh()->status);
        $this->assertSame($queuedBefore + 1, DB::table('jobs')->count());
    }

    private function registerQueueDriver(string $driver, string $queueClass): void
    {
        $this->app['queue']->addConnector($driver, fn (): ConnectorInterface => new class($queueClass) implements ConnectorInterface
        {
            public function __construct(private string $queueClass) {}

            public function connect(array $config)
            {
                return new ($this->queueClass)(DB::connection('testing'), 'jobs', 'default');
            }
        });
    }
}
