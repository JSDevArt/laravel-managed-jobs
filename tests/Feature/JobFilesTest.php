<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use JSDevArt\LaravelManagedJobs\Models\ManagedJobFile;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs\CompletingJob;
use JSDevArt\LaravelManagedJobs\Tests\QueueTestCase;

class JobFilesTest extends QueueTestCase
{
    private CompletingJob $job;

    protected function setUp(): void
    {
        parent::setUp();

        config(['managed-jobs.storage.disk' => 'exports']);
        Storage::fake('exports');
        $this->travelTo(Carbon::parse('2026-03-10 12:00:00'));

        $this->job = new CompletingJob($this->dispatchManaged(CompletingJob::class));
    }

    public function test_add_file_defaults_its_expiry_to_the_configured_number_of_days(): void
    {
        config(['managed-jobs.file_expiry_days' => 5]);

        $file = $this->job->addFile('exports/report.csv', 'report.csv', 'text/csv', 128);

        $file->refresh();
        $this->assertTrue($file->expires_at->equalTo(now()->addDays(5)));
        $this->assertSame($this->job->jobExecution->getKey(), $file->job_id);
        $this->assertSame('report.csv', $file->filename);
        $this->assertSame('text/csv', $file->mime_type);
        $this->assertSame(128, $file->size_bytes);
    }

    public function test_add_file_registers_a_new_record_on_every_call(): void
    {
        $this->job->addFile('exports/report.csv', 'report.csv', 'text/csv', 128);
        $this->job->addFile('exports/report.csv', 'report.csv', 'text/csv', 128);

        $this->assertSame(2, $this->job->jobExecution->files()->count());
    }

    public function test_expire_files_deletes_expired_files_and_keeps_current_ones(): void
    {
        $past    = $this->storedFile('past.csv', now()->subMinute());
        $dueNow  = $this->storedFile('due-now.csv', now());
        $current = $this->storedFile('current.csv', now()->addMinute());

        $this->artisan('managed-jobs:expire-files')->assertSuccessful();

        Storage::disk('exports')->assertMissing('past.csv');
        Storage::disk('exports')->assertMissing('due-now.csv');
        Storage::disk('exports')->assertExists('current.csv');

        $this->assertSoftDeleted($past);
        $this->assertSoftDeleted($dueNow);
        $this->assertNotSoftDeleted($current);
    }

    public function test_running_expire_files_again_leaves_already_deleted_records_untouched(): void
    {
        $expired = $this->storedFile('past.csv', now()->subMinute());
        $this->artisan('managed-jobs:expire-files')->assertSuccessful();
        $deletedAt = ManagedJobFile::withTrashed()->find($expired->getKey())->deleted_at;

        $this->travel(1)->hours();
        $this->artisan('managed-jobs:expire-files')
            ->doesntExpectOutputToContain('Expired')
            ->assertSuccessful();

        $after = ManagedJobFile::withTrashed()->find($expired->getKey());
        $this->assertTrue($after->deleted_at->equalTo($deletedAt));
    }

    private function storedFile(string $path, Carbon $expiresAt): ManagedJobFile
    {
        Storage::disk('exports')->put($path, 'synthetic,data');

        return $this->job->addFile($path, $path, 'text/csv', 14, $expiresAt);
    }
}
