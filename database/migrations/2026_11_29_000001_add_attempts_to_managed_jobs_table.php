<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('managed_jobs', 'attempts')) {
            return;
        }

        Schema::table('managed_jobs', function (Blueprint $table) {
            $table->unsignedInteger('attempts')->default(0)->after('status');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('managed_jobs', 'attempts')) {
            return;
        }

        Schema::table('managed_jobs', function (Blueprint $table) {
            $table->dropColumn('attempts');
        });
    }
};
