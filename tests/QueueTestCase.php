<?php

namespace JSDevArt\LaravelManagedJobs\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use JSDevArt\LaravelManagedJobs\Events\JobCompleted;
use JSDevArt\LaravelManagedJobs\Events\JobFailed;
use JSDevArt\LaravelManagedJobs\Events\JobProgressUpdated;
use JSDevArt\LaravelManagedJobs\Events\JobRequeued;
use JSDevArt\LaravelManagedJobs\Events\JobStarted;
use JSDevArt\LaravelManagedJobs\Models\ManagedJob;
use JSDevArt\LaravelManagedJobs\Support\JobRunner;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\ArrayPayload;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\TestOwner;
use Orchestra\Testbench\Concerns\WithLaravelMigrations;

abstract class QueueTestCase extends TestCase
{
    use RefreshDatabase;
    use WithLaravelMigrations;

    private array $firedEvents = [];

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('queue.default', 'database');
        $app['config']->set('queue.connections.database.connection', 'testing');
        $app['config']->set('queue.failed.database', 'testing');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('managed-jobs.queue.name', 'managed');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('test_owners', function (Blueprint $table) {
            $table->id();
            $table->timestamps();
        });

        Event::listen(
            [JobStarted::class, JobProgressUpdated::class, JobCompleted::class, JobFailed::class, JobRequeued::class],
            function (object $event): void {
                $this->firedEvents[$event::class][] = $event->jobRecord->only([
                    'status', 'attempts', 'progress_percentage', 'progress_message',
                ]);
            },
        );
    }

    protected function dispatchManaged(string $job): ManagedJob
    {
        return JobRunner::dispatch($job, new ArrayPayload, TestOwner::create());
    }

    protected function runWorker(): void
    {
        $this->artisan('queue:work', [
            'connection'        => 'database',
            '--queue'           => 'managed,default',
            '--stop-when-empty' => true,
            '--sleep'           => 0,
            '--timeout'         => 0,
        ])->assertSuccessful();
    }

    protected function runWorkerOnce(): void
    {
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue'    => 'managed',
            '--once'     => true,
            '--sleep'    => 0,
            '--timeout'  => 0,
        ])->assertSuccessful();
    }

    protected function queuedManagedJobs(): int
    {
        return DB::table('jobs')->where('queue', 'managed')->count();
    }

    protected function fired(string $event): array
    {
        return $this->firedEvents[$event] ?? [];
    }
}
