<?php

namespace JSDevArt\LaravelManagedJobs\Enums;

enum JobRequeueReason: string
{
    case EXCEPTION = 'exception';
    case MIDDLEWARE = 'middleware';
}
