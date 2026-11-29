<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Feature;

use Illuminate\Contracts\Broadcasting\Factory as BroadcastFactory;
use JSDevArt\LaravelManagedJobs\Enums\JobRequeueReason;
use JSDevArt\LaravelManagedJobs\Enums\JobStatusEnum;
use JSDevArt\LaravelManagedJobs\Events\JobCompleted;
use JSDevArt\LaravelManagedJobs\Events\JobFailed;
use JSDevArt\LaravelManagedJobs\Events\JobProgressUpdated;
use JSDevArt\LaravelManagedJobs\Events\JobRequeued;
use JSDevArt\LaravelManagedJobs\Events\JobStarted;
use JSDevArt\LaravelManagedJobs\Events\JobStopped;
use JSDevArt\LaravelManagedJobs\Models\ManagedJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\RecordingBroadcaster;
use JSDevArt\LaravelManagedJobs\Tests\TestCase;

class JobRequeuedBroadcastTest extends TestCase
{
    private RecordingBroadcaster $broadcaster;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('queue.default', 'sync');
        $app['config']->set('broadcasting.default', 'recording');
        $app['config']->set('broadcasting.connections.recording', ['driver' => 'recording']);
        $app['config']->set('managed-jobs.broadcasting.enabled', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $broadcaster = $this->broadcaster = new RecordingBroadcaster;
        $this->app->make(BroadcastFactory::class)->extend('recording', static fn (): RecordingBroadcaster => $broadcaster);
    }

    public function test_job_requeued_broadcasts_on_the_same_channels_as_the_other_lifecycle_events(): void
    {
        $record = (new ManagedJob)->forceFill([
            'job_id'     => 42,
            'type'       => 'App\\Jobs\\ReportJob',
            'status'     => JobStatusEnum::PENDING,
            'attempts'   => 1,
            'owner_type' => 'user',
            'owner_id'   => 7,
        ]);

        event(new JobStarted($record));
        event(new JobProgressUpdated($record));
        event(new JobCompleted($record));
        event(new JobStopped($record));
        event(new JobFailed($record));
        event(new JobRequeued($record, JobRequeueReason::EXCEPTION));

        $broadcasts = $this->broadcaster->broadcasts;

        $this->assertSame(
            ['job.started', 'job.progress', 'job.completed', 'job.stopped', 'job.failed', 'job.requeued'],
            array_keys($broadcasts),
        );
        $this->assertSame(['jobs.user.7'], $broadcasts['job.requeued']['channels']);

        foreach ($broadcasts as $broadcast) {
            $this->assertSame($broadcasts['job.requeued']['channels'], $broadcast['channels']);
        }

        $this->assertSame(
            ['job_id' => 42, 'status' => 'pending', 'attempts' => 1, 'reason' => 'exception'],
            array_intersect_key($broadcasts['job.requeued']['payload'], array_flip(['job_id', 'status', 'attempts', 'reason'])),
        );
    }
}
