<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table($this->table(), function (Blueprint $table) {
            $table->string('owner_type')->nullable()->change();
            $table->string('owner_id')->nullable()->change();
            $table->string('unique_key')->nullable()->after('type');
            $table->index(['type', 'unique_key']);
        });
    }

    public function down(): void
    {
        $ownerless = DB::table($this->table())
            ->whereNull('owner_type')
            ->orWhereNull('owner_id')
            ->count();

        if ($ownerless > 0) {
            throw new RuntimeException(
                "Cannot roll back: {$ownerless} managed job(s) have no owner and the previous schema requires one. "
                . 'Assign an owner to those records or delete them, then roll back again.'
            );
        }

        Schema::table($this->table(), function (Blueprint $table) {
            $table->dropIndex(['type', 'unique_key']);
            $table->dropColumn('unique_key');
            $table->string('owner_type')->nullable(false)->change();
            $table->string('owner_id')->nullable(false)->change();
        });
    }

    private function table(): string
    {
        return config('managed-jobs.table_prefix', '') . 'managed_jobs';
    }
};
