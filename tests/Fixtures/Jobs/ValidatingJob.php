<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Fixtures\Jobs;

use JSDevArt\LaravelManagedJobs\Jobs\BaseJob;

class ValidatingJob extends BaseJob
{
    public int $tries = 5;

    public function handle(): void
    {
        $invoiceId = $this->jobExecution->payload['invoice_id'] ?? null;

        if ($invoiceId === null) {
            $this->fail('The payload has no invoice_id.');

            return;
        }

        $this->updateProgress(100, "Invoice {$invoiceId} sent");
    }
}
