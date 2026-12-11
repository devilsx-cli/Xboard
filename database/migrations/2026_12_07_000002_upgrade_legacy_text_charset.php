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

        // Do not convert entire tables. In particular, v2_user has identity and
        // authentication fields with their own collation and unique indexes.
        foreach ([
            'v2_notice' => ['title', 'content', 'tags'],
            'v2_ticket' => ['subject'],
            'v2_ticket_message' => ['message'],
            'v2_mail_templates' => ['subject', 'content'],
            'v2_user' => ['remarks'],
        ] as $table => $fields) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            $name = DB::connection()->getQueryGrammar()->wrapTable($table);
            $changes = [];
            foreach (DB::select("SHOW FULL COLUMNS FROM {$name}") as $column) {
                $field = $column->Field;
                if (!in_array($field, $fields, true)
                    || !preg_match('/^utf8(?:mb3)?_/', (string) $column->Collation)) {
                    continue;
                }
                if (!preg_match('/^(?:varchar\(\d+\)|(?:tiny|medium|long)?text)$/i', $column->Type)
                    || $column->Extra !== '') {
                    throw new RuntimeException("请先核对自定义字段 {$table}.{$field} 的类型及属性");
                }

                $pdo = DB::getPdo();
                $definition = "MODIFY COLUMN `{$field}` {$column->Type} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci";
                $definition .= $column->Null === 'YES' ? ' NULL' : ' NOT NULL';
                if ($column->Default !== null) {
                    $definition .= ' DEFAULT ' . $pdo->quote($column->Default);
                }
                if ($column->Comment !== '') {
                    $definition .= ' COMMENT ' . $pdo->quote($column->Comment);
                }
                $changes[] = $definition;
            }
            if ($changes) {
                DB::statement("ALTER TABLE {$name} " . implode(', ', $changes));
            }
        }
    }

    public function down(): void
    {
        // Retain utf8mb4. Downgrading could corrupt four-byte characters saved since upgrade.
    }
};
