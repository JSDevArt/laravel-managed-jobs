<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;

class UniqueStoppableLoopJob extends StoppableLoopJob implements ShouldBeUnique
{
}
