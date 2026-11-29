<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures;

use JSDevArt\LaravelManagedJobs\Contracts\JobPayload;

class ArrayPayload implements JobPayload
{
    public function __construct(private array $data = []) {}

    public function toArray(): array
    {
        return $this->data;
    }
}
