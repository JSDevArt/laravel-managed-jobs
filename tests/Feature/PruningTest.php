<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use JSDevArt\LaravelManagedJobs\Enums\JobStatusEnum;
use JSDevArt\LaravelManagedJobs\Models\ManagedJob;
use JSDevArt\LaravelManagedJobs\Models\ManagedJobFile;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\TestOwner;
use JSDevArt\LaravelManagedJobs\Tests\QueueTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class PruningTest extends QueueTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['managed-jobs.storage.disk' => 'exports']);
        Storage::fake('exports');
        $this->travelTo(Carbon::parse('2026-03-10 12:00:00'));
    }

    public static function finalStatuses(): array
    {
        return [
            'completed' => [JobStatusEnum::COMPLETED],
            'failed'    => [JobStatusEnum::FAILED],
            'stopped'   => [JobStatusEnum::STOPPED],
        ];
    }

    public static function unfinishedStatuses(): array
    {
        return [
            'pending' => [JobStatusEnum::PENDING],
            'running' => [JobStatusEnum::RUNNING],
        ];
    }

    #[DataProvider('finalStatuses')]
    public function test_prune_deletes_final_records_finished_more_than_the_configured_days_ago(JobStatusEnum $status): void
    {
        $this->enablePruning(30);
        $old          = $this->record($status, now()->subDays(30)->subSecond());
        $exactly30    = $this->record($status, now()->subDays(30));
        $twentyNine   = $this->record($status, now()->subDays(29));

        $this->prune();

        $this->assertNull(ManagedJob::withTrashed()->find($old->getKey()));
        $this->assertNotNull(ManagedJob::find($exactly30->getKey()));
        $this->assertNotNull(ManagedJob::find($twentyNine->getKey()));
    }

    #[DataProvider('unfinishedStatuses')]
    public function test_prune_keeps_pending_and_running_records_of_any_age(JobStatusEnum $status): void
    {
        $this->enablePruning(30);
        $ancient = $this->record($status, null, now()->subYears(2));
        $retried = $this->record($status, now()->subDays(90), now()->subDays(91));

        $this->prune();

        $this->assertNotNull(ManagedJob::find($ancient->getKey()));
        $this->assertNotNull(ManagedJob::find($retried->getKey()));
    }

    public function test_prune_also_deletes_soft_deleted_records_that_qualify(): void
    {
        $this->enablePruning(30);
        $old = $this->record(JobStatusEnum::COMPLETED, now()->subDays(31));
        $old->delete();

        $this->prune();

        $this->assertNull(ManagedJob::withTrashed()->find($old->getKey()));
    }

    public function test_pruning_a_record_deletes_its_file_records_and_stored_files(): void
    {
        $this->enablePruning(30);
        $old  = $this->record(JobStatusEnum::COMPLETED, now()->subDays(31));
        $kept = $this->record(JobStatusEnum::COMPLETED, now()->subDays(1));
        $report  = $this->storedFile($old, 'old/report.csv');
        $expired = $this->storedFile($old, 'old/expired.csv');
        $expired->delete();
        $keptFile = $this->storedFile($kept, 'kept/report.csv');

        $this->prune();

        $this->assertNull(ManagedJobFile::withTrashed()->find($report->getKey()));
        $this->assertNull(ManagedJobFile::withTrashed()->find($expired->getKey()));
        Storage::disk('exports')->assertMissing('old/report.csv');
        Storage::disk('exports')->assertMissing('old/expired.csv');
        $this->assertNotNull(ManagedJobFile::find($keptFile->getKey()));
        Storage::disk('exports')->assertExists('kept/report.csv');
    }

    public function test_pruning_a_record_whose_stored_file_is_already_gone_succeeds(): void
    {
        $this->enablePruning(30);
        $old  = $this->record(JobStatusEnum::FAILED, now()->subDays(31));
        $file = $this->storedFile($old, 'old/gone.csv');
        Storage::disk('exports')->delete('old/gone.csv');

        $this->prune();

        $this->assertNull(ManagedJob::withTrashed()->find($old->getKey()));
        $this->assertNull(ManagedJobFile::withTrashed()->find($file->getKey()));
    }

    public function test_prune_deletes_nothing_when_pruning_is_disabled_by_default(): void
    {
        $old  = $this->record(JobStatusEnum::COMPLETED, now()->subYears(2));
        $file = $this->storedFile($old, 'old/report.csv');

        $this->prune();

        $this->assertFalse(config('managed-jobs.pruning.enabled'));
        $this->assertNotNull(ManagedJob::find($old->getKey()));
        $this->assertNotNull(ManagedJobFile::find($file->getKey()));
        Storage::disk('exports')->assertExists('old/report.csv');
    }

    public function test_running_prune_again_only_deletes_what_newly_qualifies(): void
    {
        $this->enablePruning(30);
        $old    = $this->record(JobStatusEnum::COMPLETED, now()->subDays(31));
        $recent = $this->record(JobStatusEnum::COMPLETED, now()->subDays(10));
        $this->prune();

        $this->prune();
        $this->assertNotNull(ManagedJob::find($recent->getKey()));

        $this->enablePruning(7);
        $this->prune();

        $this->assertNull(ManagedJob::withTrashed()->find($old->getKey()));
        $this->assertNull(ManagedJob::withTrashed()->find($recent->getKey()));
    }

    private function enablePruning(int $days): void
    {
        config([
            'managed-jobs.pruning.enabled' => true,
            'managed-jobs.pruning.days'    => $days,
        ]);
    }

    private function prune(): void
    {
        $this->artisan('model:prune', ['--model' => [ManagedJob::class]])->assertSuccessful();
    }

    private function record(JobStatusEnum $status, ?Carbon $finishedAt, ?Carbon $startedAt = null): ManagedJob
    {
        $owner = TestOwner::create();

        return ManagedJob::create([
            'type'        => 'synthetic',
            'status'      => $status,
            'payload'     => [],
            'owner_type'  => $owner->getMorphClass(),
            'owner_id'    => $owner->getKey(),
            'started_at'  => $startedAt ?? $finishedAt,
            'finished_at' => $finishedAt,
        ]);
    }

    private function storedFile(ManagedJob $record, string $path): ManagedJobFile
    {
        Storage::disk('exports')->put($path, 'synthetic,data');

        return ManagedJobFile::create([
            'job_id'     => $record->getKey(),
            'filename'   => basename($path),
            'path'       => $path,
            'mime_type'  => 'text/csv',
            'size_bytes' => 14,
            'expires_at' => now()->addDays(3),
        ]);
    }
}
