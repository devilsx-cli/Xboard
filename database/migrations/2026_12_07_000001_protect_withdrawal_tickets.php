<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Historical titles are translated and editable. Unknown origin stays manual.
        if (!Schema::hasColumn('v2_ticket', 'ticket_source')) {
            Schema::table('v2_ticket', fn (Blueprint $t) => $t->string('ticket_source', 24)->nullable());
        }
        if (!Schema::hasIndex('v2_ticket', 'ticket_auto_close_idx')) {
            Schema::table('v2_ticket', fn (Blueprint $t) =>
                $t->index(['ticket_source', 'status', 'updated_at', 'id'], 'ticket_auto_close_idx'));
        }
    }

    public function down(): void
    {
        Schema::table('v2_ticket', fn (Blueprint $t) => $t->dropIndex('ticket_auto_close_idx'));
        Schema::table('v2_ticket', fn (Blueprint $t) => $t->dropColumn('ticket_source'));
    }
};
