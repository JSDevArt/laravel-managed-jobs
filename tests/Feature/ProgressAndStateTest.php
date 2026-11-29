<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Feature;

use JSDevArt\LaravelManagedJobs\Events\JobProgressUpdated;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\CompletingJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\OutOfRangeProgressJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\ResumableJob;
use JSDevArt\LaravelManagedJobs\Tests\QueueTestCase;

class ProgressAndStateTest extends QueueTestCase
{
    public function test_update_progress_clamps_to_the_0_100_range_and_fires_an_event_each_time(): void
    {
        $record = $this->dispatchManaged(OutOfRangeProgressJob::class);

        $this->runWorker();

        $updates = $this->fired(JobProgressUpdated::class);
        $this->assertSame([100, 0], array_column($updates, 'progress_percentage'));
        $this->assertSame(['above range', 'below range'], array_column($updates, 'progress_message'));

        $record->refresh();
        $this->assertSame(0, $record->progress_percentage);
        $this->assertSame('below range', $record->progress_message);
    }

    public function test_the_checkpoint_saved_by_a_failed_attempt_is_read_by_the_next_attempt(): void
    {
        $record = $this->dispatchManaged(ResumableJob::class);

        $this->runWorker();

        $record->refresh();
        $this->assertSame(['cursor' => 3], $record->state);
        $this->assertSame('resumed at 3', $record->progress_message);
    }

    public function test_update_progress_replaces_the_previous_value(): void
    {
        $job = new CompletingJob($this->dispatchManaged(CompletingJob::class));

        $job->updateProgress(30, 'first');
        $job->updateProgress(70, 'second');

        $record = $job->jobExecution->fresh();
        $this->assertSame(70, $record->progress_percentage);
        $this->assertSame('second', $record->progress_message);
        $this->assertCount(2, $this->fired(JobProgressUpdated::class));
    }

    public function test_save_state_replaces_the_previous_checkpoint(): void
    {
        $job = new CompletingJob($this->dispatchManaged(CompletingJob::class));

        $job->saveState(['cursor' => 1, 'batch' => 'a']);
        $job->saveState(['cursor' => 2]);

        $this->assertSame(['cursor' => 2], $job->jobExecution->fresh()->state);
        $this->assertSame(['cursor' => 2], $job->getState());
    }
}
