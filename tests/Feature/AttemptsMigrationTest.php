<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Feature;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JSDevArt\LaravelManagedJobs\Tests\TestCase;

class AttemptsMigrationTest extends TestCase
{
    public function test_it_adds_attempts_to_existing_records_and_can_be_rolled_back(): void
    {
        $this->migration('2024_01_01_000001_create_managed_jobs_table.php')->up();
        $this->seedRecords();

        $migration = $this->migration('2026_11_29_000002_add_attempts_to_managed_jobs_table.php');
        $migration->up();

        $this->assertSame(
            ['completed' => 0, 'failed' => 0, 'stopped' => 0],
            DB::table('managed_jobs')->orderBy('job_id')->pluck('attempts', 'status')->map(fn ($value): int => (int) $value)->all(),
        );

        $migration->up();
        $this->assertSame(3, DB::table('managed_jobs')->count());

        $migration->down();
        $this->assertFalse(Schema::hasColumn('managed_jobs', 'attempts'));
        $this->assertSame(3, DB::table('managed_jobs')->count());
    }

    public function test_it_respects_the_configured_table_prefix(): void
    {
        config()->set('managed-jobs.table_prefix', 'bg_');
        Schema::create('bg_managed_jobs', function (Blueprint $table) {
            $table->id('job_id');
            $table->string('status');
        });
        DB::table('bg_managed_jobs')->insert(['status' => 'completed']);

        $migration = $this->migration('2026_11_29_000002_add_attempts_to_managed_jobs_table.php');
        $migration->up();

        $this->assertSame(0, (int) DB::table('bg_managed_jobs')->value('attempts'));
        $this->assertFalse(Schema::hasTable('managed_jobs'));

        $migration->down();
        $this->assertFalse(Schema::hasColumn('bg_managed_jobs', 'attempts'));
    }

    private function migration(string $file): Migration
    {
        return require __DIR__ . '/../../database/migrations/' . $file;
    }

    private function seedRecords(): void
    {
        foreach (['completed', 'failed', 'stopped'] as $status) {
            DB::table('managed_jobs')->insert([
                'type'       => 'App\\Jobs\\ReportJob',
                'status'     => $status,
                'payload'    => '{}',
                'owner_type' => 'user',
                'owner_id'   => '7',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
