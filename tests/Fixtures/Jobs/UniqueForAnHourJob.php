<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs;

class UniqueForAnHourJob extends UniqueCompletingJob
{
    public int $uniqueFor = 3600;
}
