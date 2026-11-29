<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn($this->table(), 'attempts')) {
            return;
        }

        Schema::table($this->table(), function (Blueprint $table) {
            $table->unsignedInteger('attempts')->default(0)->after('status');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn($this->table(), 'attempts')) {
            return;
        }

        Schema::table($this->table(), function (Blueprint $table) {
            $table->dropColumn('attempts');
        });
    }

    private function table(): string
    {
        return config('managed-jobs.table_prefix', '') . 'managed_jobs';
    }
};
