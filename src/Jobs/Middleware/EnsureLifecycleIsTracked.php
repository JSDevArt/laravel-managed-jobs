<?php

namespace JSDevArt\LaravelManagedJobs\Jobs\Middleware;

use Closure;
use JSDevArt\LaravelManagedJobs\Jobs\BaseJob;
use JSDevArt\LaravelManagedJobs\Support\DeliveryTracker;
use LogicException;

/**
 * Runs after the job's middleware() list. If the lifecycle tracking did not
 * run for this delivery, the class overrode middleware() without the
 * package's middleware: fail the job for good instead of running it untracked.
 */
class EnsureLifecycleIsTracked
{
    public function handle(BaseJob $job, Closure $next): mixed
    {
        if ($job->job === null || app(DeliveryTracker::class)->isTracked($job->job)) {
            return $next($job);
        }

        $job->fail(new LogicException(sprintf(
            '[%s] overrides middleware() without the managed job lifecycle middleware. '
            . 'Declare its middleware in jobMiddleware() instead of overriding middleware().',
            $job::class,
        )));

        return null;
    }
}
