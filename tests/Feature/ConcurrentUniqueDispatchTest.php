<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JSDevArt\LaravelManagedJobs\Enums\JobStatusEnum;
use JSDevArt\LaravelManagedJobs\Models\ManagedJob;
use JSDevArt\LaravelManagedJobs\Support\JobRunner;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\ArrayPayload;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\UniqueCompletingJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\UntilProcessingCompletingJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\TestOwner;
use JSDevArt\LaravelManagedJobs\Tests\TestCase;

class ConcurrentUniqueDispatchTest extends TestCase
{
    private const PROCESSES = 4;

    private string $directory;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $this->directory = sys_get_temp_dir() . '/managed-jobs-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        touch($this->directory . '/database.sqlite');

        $app['config']->set('database.connections.testing.database', $this->directory . '/database.sqlite');
        $app['config']->set('database.connections.testing.busy_timeout', 10000);
        $app['config']->set('cache.default', 'file');
        $app['config']->set('cache.stores.file', ['driver' => 'file', 'path' => $this->directory . '/cache']);
        $app['config']->set('queue.default', 'database');
        $app['config']->set('queue.connections.database.connection', 'testing');
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('Requires the pcntl and posix extensions.');
        }

        $this->loadLaravelMigrations();
        $this->artisan('migrate')->assertSuccessful();

        Schema::create('test_owners', function (Blueprint $table) {
            $table->id();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        (new Filesystem)->deleteDirectory($this->directory);
    }

    public function test_concurrent_dispatches_of_the_same_unique_job_create_one_record_and_queue_one_job(): void
    {
        $ownerId = TestOwner::create()->getKey();
        $startAt = microtime(true) + 1;
        DB::disconnect();

        $children = array_map(fn (): int => $this->fork(UniqueCompletingJob::class, $startAt, $ownerId), range(1, self::PROCESSES));
        array_walk($children, fn (int $pid) => pcntl_waitpid($pid, $status));

        $returned = array_map('file_get_contents', glob($this->directory . '/returned-*'));
        $this->assertCount(self::PROCESSES, $returned);
        $this->assertCount(1, array_unique($returned));
        $this->assertSame(1, ManagedJob::query()->count());
        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_concurrent_dispatches_of_an_until_processing_job_with_a_pending_record_leave_one_pending_record(): void
    {
        $ownerId = TestOwner::create()->getKey();
        $pending = JobRunner::dispatch(UntilProcessingCompletingJob::class, new ArrayPayload(['key' => 'report-1']));
        $startAt = microtime(true) + 1;
        DB::disconnect();

        $children = array_map(fn (): int => $this->fork(UntilProcessingCompletingJob::class, $startAt, $ownerId), range(1, 2));
        array_walk($children, fn (int $pid) => pcntl_waitpid($pid, $status));

        $returned = array_map('file_get_contents', glob($this->directory . '/returned-*'));
        $this->assertSame([(string) $pending->getKey(), (string) $pending->getKey()], $returned);
        $this->assertSame(JobStatusEnum::PENDING, ManagedJob::query()->sole()->status);
        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_concurrent_dispatches_of_an_until_processing_job_with_a_running_record_create_one_pending_record(): void
    {
        $ownerId = TestOwner::create()->getKey();
        $running = JobRunner::dispatch(UntilProcessingCompletingJob::class, new ArrayPayload(['key' => 'report-1']));
        $running->update(['status' => JobStatusEnum::RUNNING]);
        $startAt = microtime(true) + 1;
        DB::disconnect();

        $children = array_map(fn (): int => $this->fork(UntilProcessingCompletingJob::class, $startAt, $ownerId), range(1, self::PROCESSES));
        array_walk($children, fn (int $pid) => pcntl_waitpid($pid, $status));

        $returned = array_map('file_get_contents', glob($this->directory . '/returned-*'));
        $this->assertCount(self::PROCESSES, $returned);
        $this->assertCount(1, array_unique($returned));
        $this->assertNotSame((string) $running->getKey(), $returned[0]);
        $this->assertSame(JobStatusEnum::PENDING, ManagedJob::query()->findOrFail($returned[0])->status);
        $this->assertSame(JobStatusEnum::RUNNING, $running->fresh()->status);
        $this->assertSame(2, ManagedJob::query()->count());
        $this->assertSame(2, DB::table('jobs')->count());
    }

    private function fork(string $job, float $startAt, int $ownerId): int
    {
        $pid = pcntl_fork();

        if ($pid !== 0) {
            return $pid;
        }

        try {
            DB::purge();
            usleep((int) max(0, ($startAt - microtime(true)) * 1_000_000));

            $record = JobRunner::dispatch(
                $job,
                new ArrayPayload(['key' => 'report-1']),
                TestOwner::query()->findOrFail($ownerId),
            );

            file_put_contents($this->directory . '/returned-' . getmypid(), (string) $record->getKey());
        } finally {
            posix_kill(getmypid(), SIGKILL);
        }
    }
}
