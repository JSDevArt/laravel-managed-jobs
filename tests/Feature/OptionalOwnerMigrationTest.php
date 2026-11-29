<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JSDevArt\LaravelManagedJobs\Tests\TestCase;
use RuntimeException;

class OptionalOwnerMigrationTest extends TestCase
{
    private const MIGRATIONS = __DIR__ . '/../../database/migrations/';

    private const OPTIONAL_OWNER = self::MIGRATIONS . '2026_11_29_000001_make_managed_jobs_owner_optional_and_add_unique_key.php';

    protected function setUp(): void
    {
        parent::setUp();

        $this->migrate('migrate', [
            self::MIGRATIONS . '2024_01_01_000001_create_managed_jobs_table.php',
            self::MIGRATIONS . '2024_01_01_000002_create_managed_job_files_table.php',
        ]);

        $this->seedPreviousVersionRecords();
    }

    public function test_it_keeps_every_existing_record_and_allows_ownerless_jobs(): void
    {
        $jobs  = $this->rows('managed_jobs');
        $files = $this->rows('managed_job_files');
        $this->assertFalse(Schema::hasColumn('managed_jobs', 'unique_key'));

        $this->migrate('migrate', [self::OPTIONAL_OWNER]);

        $this->assertSame($jobs, $this->rowsWithout('managed_jobs', 'unique_key'));
        $this->assertSame($files, $this->rows('managed_job_files'));
        $this->assertTrue($this->column('owner_type')['nullable']);
        $this->assertTrue($this->column('owner_id')['nullable']);
        $this->assertTrue($this->column('unique_key')['nullable']);
        $this->assertContains('managed_jobs_owner_type_owner_id_index', $this->indexes());
        $this->assertContains('managed_jobs_type_unique_key_index', $this->indexes());
    }

    public function test_it_rolls_back_to_the_previous_schema_without_losing_records(): void
    {
        $jobs  = $this->rows('managed_jobs');
        $files = $this->rows('managed_job_files');
        $this->migrate('migrate', [self::OPTIONAL_OWNER]);

        $this->migrate('migrate:rollback', [self::OPTIONAL_OWNER]);

        $this->assertSame($jobs, $this->rows('managed_jobs'));
        $this->assertSame($files, $this->rows('managed_job_files'));
        $this->assertFalse(Schema::hasColumn('managed_jobs', 'unique_key'));
        $this->assertFalse($this->column('owner_type')['nullable']);
        $this->assertFalse($this->column('owner_id')['nullable']);
        $this->assertContains('managed_jobs_owner_type_owner_id_index', $this->indexes());
    }

    public function test_rolling_back_with_ownerless_records_fails_clearly_and_changes_nothing(): void
    {
        $this->migrate('migrate', [self::OPTIONAL_OWNER]);
        DB::table('managed_jobs')->insert($this->jobRow(['owner_type' => null, 'owner_id' => null]));
        $jobs  = $this->rows('managed_jobs');
        $files = $this->rows('managed_job_files');

        $this->assertThrows(
            fn () => $this->migrate('migrate:rollback', [self::OPTIONAL_OWNER]),
            RuntimeException::class,
            '1 managed job(s) have no owner',
        );

        $this->assertSame($jobs, $this->rows('managed_jobs'));
        $this->assertSame($files, $this->rows('managed_job_files'));
        $this->assertTrue(Schema::hasColumn('managed_jobs', 'unique_key'));
        $this->assertTrue($this->column('owner_type')['nullable']);
    }

    private function migrate(string $command, array $paths): void
    {
        Artisan::call($command, ['--path' => $paths, '--realpath' => true]);
    }

    private function seedPreviousVersionRecords(): void
    {
        DB::table('managed_jobs')->insert([
            $this->jobRow(['owner_type' => 'user', 'owner_id' => '7', 'status' => 'completed']),
            $this->jobRow(['owner_type' => 'tenant', 'owner_id' => '01JD0000000000000000000000', 'triggered_by_type' => 'user', 'triggered_by_id' => '1']),
        ]);

        DB::table('managed_job_files')->insert([
            'job_id'     => DB::table('managed_jobs')->min('job_id'),
            'filename'   => 'report.csv',
            'path'       => 'exports/report.csv',
            'mime_type'  => 'text/csv',
            'size_bytes' => 14,
            'expires_at' => '2026-12-01 00:00:00',
        ]);
    }

    private function jobRow(array $overrides): array
    {
        return array_merge([
            'type'       => 'App\\Jobs\\ExportReport',
            'status'     => 'pending',
            'payload'    => '{"rows":10}',
            'owner_type' => 'user',
            'owner_id'   => '1',
            'triggered_by_type' => null,
            'triggered_by_id'   => null,
            'created_at' => '2026-11-01 10:00:00',
            'updated_at' => '2026-11-01 10:00:00',
        ], $overrides);
    }

    private function rows(string $table): array
    {
        return DB::table($table)->orderBy(DB::raw(1))->get()->map(fn (object $row): array => (array) $row)->all();
    }

    private function rowsWithout(string $table, string $column): array
    {
        return array_map(fn (array $row): array => array_diff_key($row, [$column => true]), $this->rows($table));
    }

    private function column(string $name): array
    {
        return collect(Schema::getColumns('managed_jobs'))->firstWhere('name', $name);
    }

    private function indexes(): array
    {
        return array_column(Schema::getIndexes('managed_jobs'), 'name');
    }
}
