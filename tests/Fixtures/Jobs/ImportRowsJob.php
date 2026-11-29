<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs;

use JSDevArt\LaravelManagedJobs\Jobs\BaseJob;

class ImportRowsJob extends BaseJob
{
    public int $tries = 2;

    public function handle(): void
    {
        $rows = $this->jobExecution->payload['rows'];
        $next = $this->getState()['next'] ?? 0;

        foreach (array_slice($rows, $next, preserve_keys: true) as $index => $row) {
            $this->importRow($row);
            $this->saveState(['next' => $index + 1]);
            $this->updateProgress(intdiv(($index + 1) * 100, count($rows)), "Imported {$row}");
        }
    }

    protected function importRow(string $row): void {}
}
