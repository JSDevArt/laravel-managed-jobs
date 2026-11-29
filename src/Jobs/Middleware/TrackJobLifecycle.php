<?php

namespace JSDevArt\LaravelManagedJobs\Jobs\Middleware;

use Closure;
use JSDevArt\LaravelManagedJobs\Enums\JobRequeueReason;
use JSDevArt\LaravelManagedJobs\Enums\JobStatusEnum;
use JSDevArt\LaravelManagedJobs\Events\JobCompleted;
use JSDevArt\LaravelManagedJobs\Events\JobStarted;
use JSDevArt\LaravelManagedJobs\Jobs\BaseJob;
use JSDevArt\LaravelManagedJobs\Support\DeliveryTracker;

/**
 * Automatic lifecycle tracking, outermost in every managed job's pipeline.
 *
 * On worker pickup     → status = RUNNING, started_at = now(), attempts = attempts(), fires JobStarted
 * On handle() exit     → status = COMPLETED, finished_at = now(), fires JobCompleted
 * Released by the job  → status = PENDING, fires JobRequeued (a middleware released it)
 * Already STOPPED      → finished_at = now(); on pickup handle() does not run at all
 */
class TrackJobLifecycle
{
    public function __construct(
        private readonly DeliveryTracker $deliveries,
    ) {}

    public function handle(BaseJob $job, Closure $next): mixed
    {
        if ($job->jobExecution->status === JobStatusEnum::STOPPED) {
            $this->closeStopped($job);

            return null;
        }

        $this->start($job);

        $result = $next($job);

        $this->finish($job);

        return $result;
    }

    private function start(BaseJob $job): void
    {
        $job->jobExecution->update([
            'status'     => JobStatusEnum::RUNNING,
            'started_at' => now(),
            'attempts'   => $job->attempts(),
        ]);

        if ($job->job !== null) {
            $this->deliveries->track($job->job, $job->jobExecution);
        }

        event(new JobStarted($job->jobExecution));
    }

    private function finish(BaseJob $job): void
    {
        if ($job->job?->isReleased()) {
            $this->deliveries->markWaiting($job->jobExecution, JobRequeueReason::MIDDLEWARE);

            return;
        }

        $job->jobExecution->refresh();

        if ($job->jobExecution->status === JobStatusEnum::STOPPED) {
            $this->closeStopped($job);

            return;
        }

        if ($job->jobExecution->status !== JobStatusEnum::RUNNING) {
            return;
        }

        $job->jobExecution->update([
            'status'      => JobStatusEnum::COMPLETED,
            'finished_at' => now(),
        ]);

        event(new JobCompleted($job->jobExecution));
    }

    private function closeStopped(BaseJob $job): void
    {
        $job->jobExecution->update(['finished_at' => $job->jobExecution->finished_at ?? now()]);
    }
}
