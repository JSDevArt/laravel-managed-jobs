<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures\Queue;

use Illuminate\Queue\DatabaseQueue;
use RuntimeException;

class UnacknowledgedQueue extends DatabaseQueue
{
    public function push($job, $data = '', $queue = null)
    {
        parent::push($job, $data, $queue);

        throw new RuntimeException('The queue server closed the connection before replying');
    }
}
