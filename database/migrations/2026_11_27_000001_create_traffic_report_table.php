<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_traffic_report', function (Blueprint $table) {
            $table->unsignedInteger('node_id');
            $table->uuid('report_id');
            $table->primary(['node_id', 'report_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_traffic_report');
    }
};
