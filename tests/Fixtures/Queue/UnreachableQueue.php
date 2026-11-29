<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures\Queue;

use Illuminate\Queue\DatabaseQueue;
use RuntimeException;

class UnreachableQueue extends DatabaseQueue
{
    public function push($job, $data = '', $queue = null)
    {
        throw new RuntimeException('Connection refused by the queue server');
    }
}
