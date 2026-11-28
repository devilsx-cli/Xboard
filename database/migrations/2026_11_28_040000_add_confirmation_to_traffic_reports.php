<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_traffic_report', function (Blueprint $table) {
            $table->unsignedBigInteger('confirmed_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('v2_traffic_report', function (Blueprint $table) {
            $table->dropIndex(['confirmed_at']);
            $table->dropColumn('confirmed_at');
        });
    }
};
