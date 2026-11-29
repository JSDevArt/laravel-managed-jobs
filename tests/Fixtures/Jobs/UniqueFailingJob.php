<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;

class UniqueFailingJob extends FailingJob implements ShouldBeUnique
{
}
