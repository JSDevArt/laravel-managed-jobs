<?php

namespace JSDevArt\LaravelManagedJobs\Console\Commands;

use Illuminate\Console\Command;
use JSDevArt\LaravelManagedJobs\Models\ManagedJobFile;

class ExpireJobFilesCommand extends Command
{
    protected $signature = 'managed-jobs:expire-files';

    protected $description = 'Delete physical files that have expired (expires_at <= now) and soft-delete their managed_job_files records.';

    public function handle(): int
    {
        $expired = ManagedJobFile::query()
            ->where('expires_at', '<=', now())
            ->get();

        $count = 0;

        foreach ($expired as $file) {
            /** @var ManagedJobFile $file */
            $file->deleteStoredFile();
            $file->delete();
            $count++;
        }

        if ($count > 0) {
            $this->info("Expired and soft-deleted {$count} job file(s).");
        }

        return self::SUCCESS;
    }
}
