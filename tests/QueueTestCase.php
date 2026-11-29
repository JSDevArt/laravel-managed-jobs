<?php

namespace JSDevArt\LaravelManagedJobs\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use JSDevArt\LaravelManagedJobs\Events\JobCompleted;
use JSDevArt\LaravelManagedJobs\Events\JobFailed;
use JSDevArt\LaravelManagedJobs\Events\JobProgressUpdated;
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
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('test_owners', function (Blueprint $table) {
            $table->id();
            $table->timestamps();
        });

        Event::listen(
            [JobStarted::class, JobProgressUpdated::class, JobCompleted::class, JobFailed::class],
            function (object $event): void {
                $this->firedEvents[$event::class][] = $event->jobRecord->only([
                    'status', 'progress_percentage', 'progress_message',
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
            '--stop-when-empty' => true,
            '--sleep'           => 0,
            '--timeout'         => 0,
        ])->assertSuccessful();
    }

    protected function fired(string $event): array
    {
        return $this->firedEvents[$event] ?? [];
    }
}
