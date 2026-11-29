<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;

class UniqueRetriedFailingJob extends RetriedFailingJob implements ShouldBeUnique
{
}
