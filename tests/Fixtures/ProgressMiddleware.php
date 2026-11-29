<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures;

use Closure;

class ProgressMiddleware
{
    public function handle(object $job, Closure $next): mixed
    {
        $job->updateProgress(10, 'through middleware');

        return $next($job);
    }
}
