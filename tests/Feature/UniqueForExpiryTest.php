<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use JSDevArt\LaravelManagedJobs\Enums\JobStatusEnum;
use JSDevArt\LaravelManagedJobs\Models\ManagedJob;
use JSDevArt\LaravelManagedJobs\Support\JobRunner;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\ArrayPayload;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\UniqueCompletingJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\UniqueForAnHourJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\UntilProcessingForAnHourJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\TestOwner;
use JSDevArt\LaravelManagedJobs\Tests\QueueTestCase;

class UniqueForExpiryTest extends QueueTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-03-10 12:00:00'));
    }

    public function test_a_pending_record_older_than_unique_for_does_not_block_a_new_dispatch(): void
    {
        $this->assertExpiredRecordDoesNotBlock(UniqueForAnHourJob::class, JobStatusEnum::PENDING);
    }

    public function test_a_running_record_older_than_unique_for_does_not_block_a_new_dispatch(): void
    {
        $this->assertExpiredRecordDoesNotBlock(UniqueForAnHourJob::class, JobStatusEnum::RUNNING);
    }

    public function test_a_pending_record_exactly_unique_for_old_still_blocks_a_new_dispatch(): void
    {
        $this->assertRecordStillBlocks(UniqueForAnHourJob::class, JobStatusEnum::PENDING, 3600);
    }

    public function test_a_running_record_exactly_unique_for_old_still_blocks_a_new_dispatch(): void
    {
        $this->assertRecordStillBlocks(UniqueForAnHourJob::class, JobStatusEnum::RUNNING, 3600);
    }

    public function test_a_live_record_never_expires_when_the_job_defines_no_unique_for(): void
    {
        $this->assertRecordStillBlocks(UniqueCompletingJob::class, JobStatusEnum::PENDING, 30 * 24 * 3600);
    }

    public function test_a_soft_deleted_pending_record_older_than_unique_for_does_not_block_a_new_dispatch(): void
    {
        $this->assertExpiredRecordDoesNotBlock(UniqueForAnHourJob::class, JobStatusEnum::PENDING, softDeleted: true);
    }

    public function test_a_soft_deleted_pending_record_within_unique_for_still_blocks_a_new_dispatch(): void
    {
        $this->assertRecordStillBlocks(UniqueForAnHourJob::class, JobStatusEnum::PENDING, 3600, softDeleted: true);
    }

    public function test_a_pending_until_processing_record_older_than_unique_for_does_not_block_a_new_dispatch(): void
    {
        $this->assertExpiredRecordDoesNotBlock(UntilProcessingForAnHourJob::class, JobStatusEnum::PENDING);
    }

    public function test_a_pending_until_processing_record_exactly_unique_for_old_still_blocks_a_new_dispatch(): void
    {
        $this->assertRecordStillBlocks(UntilProcessingForAnHourJob::class, JobStatusEnum::PENDING, 3600);
    }

    private function assertExpiredRecordDoesNotBlock(string $job, JobStatusEnum $status, bool $softDeleted = false): void
    {
        $first  = $this->createLiveRecord($job, $status, $softDeleted);
        $before = $first->getAttributes();

        $this->travel(3601)->seconds();
        $second = $this->dispatchUnique($job);

        $this->assertFalse($second->is($first));
        $this->assertSame(JobStatusEnum::PENDING, $second->fresh()->status);
        $this->assertSame($before, ManagedJob::withTrashed()->find($first->getKey())->getAttributes());
        $this->assertSame(2, ManagedJob::withTrashed()->count());
        $this->assertSame(2, DB::table('jobs')->count());
    }

    private function assertRecordStillBlocks(string $job, JobStatusEnum $status, int $age, bool $softDeleted = false): void
    {
        $first = $this->createLiveRecord($job, $status, $softDeleted);

        $this->travel($age)->seconds();
        $second = $this->dispatchUnique($job);

        $this->assertTrue($second->is($first));
        $this->assertSame(1, ManagedJob::withTrashed()->count());
        $this->assertSame(1, DB::table('jobs')->count());
    }

    private function createLiveRecord(string $job, JobStatusEnum $status, bool $softDeleted): ManagedJob
    {
        $record = $this->dispatchUnique($job);
        $record->update(['status' => $status]);

        if ($softDeleted) {
            $record->delete();
        }

        return ManagedJob::withTrashed()->findOrFail($record->getKey());
    }

    private function dispatchUnique(string $job): ManagedJob
    {
        return JobRunner::dispatch($job, new ArrayPayload(['key' => 'report-1']), TestOwner::create());
    }
}
