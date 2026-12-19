<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('v2_order', 'cycle_terms')) {
            Schema::table('v2_order', fn (Blueprint $table) => $table->json('cycle_terms')->nullable());
        }
        if (!Schema::hasColumn('v2_user', 'cycle_schedule')) {
            Schema::table('v2_user', fn (Blueprint $table) => $table->json('cycle_schedule')->nullable());
        }
    }

    public function down(): void
    {
        // Old releases ignore these nullable columns. Dropping them could erase
        // purchase schedules, pending choices or a previously applied hotfix.
    }
};
