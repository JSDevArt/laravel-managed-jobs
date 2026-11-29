<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

class TestOwner extends Model
{
    protected $table = 'test_owners';

    protected $guarded = [];
}
