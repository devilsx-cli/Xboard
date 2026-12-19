<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach (['v2_stat_user', 'v2_stat_server'] as $table) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            $name = DB::connection()->getQueryGrammar()->wrapTable($table);
            $id = DB::selectOne("SHOW FULL COLUMNS FROM {$name} WHERE Field = 'id'");
            // Only widen the standard auto-increment PK. Keep custom keys and
            // installations already widened by an operator intact.
            if (!$id || $id->Key !== 'PRI' || $id->Extra !== 'auto_increment'
                || !preg_match('/^int(?:\\(\\d+\\))?(?: unsigned)?$/i', $id->Type)) {
                continue;
            }

            $comment = DB::getPdo()->quote($id->Comment);
            DB::statement("ALTER TABLE {$name} MODIFY COLUMN `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT {$comment}");
        }
    }

    public function down(): void
    {
        // Older application versions accept BIGINT. Narrowing could truncate live IDs.
    }
};
