<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Forward-only rename of the former "targets" model to "org_users".
 *
 * The migrations that created "targets" already ran on production, so they are not edited. This
 * migration moves tables, columns, foreign keys and index names to the names a fresh install gets.
 * Rows are kept as they are.
 */
return new class extends Migration
{
    /** @var array<string, string> Table names before => after. */
    private const TABLES = [
        'targets' => 'org_users',
        'group_target' => 'group_org_user',
        'target_import_mappings' => 'org_user_import_mappings',
        'target_import_sessions' => 'org_user_import_sessions',
    ];

    /**
     * Column renames keyed by the table name before the table rename.
     *
     * @var array<string, array<string, string>>
     */
    private const COLUMNS = [
        'targets' => ['employee_number' => 'org_user_number', 'manager_target_id' => 'manager_org_user_id'],
        'group_target' => ['target_id' => 'org_user_id'],
        'campaign_recipients' => ['target_id' => 'org_user_id'],
        'enrollments' => ['target_id' => 'org_user_id'],
        'quiz_attempts' => ['target_id' => 'org_user_id'],
        'training_attestations' => ['target_id' => 'org_user_id'],
        'checklist_instances' => ['target_id' => 'org_user_id'],
        'training_assignments' => [
            'target_id' => 'org_user_id',
            'target_name' => 'org_user_name',
            'target_email' => 'org_user_email',
        ],
        'sd_tickets' => ['requester_target_id' => 'requester_org_user_id'],
    ];

    public function up(): void
    {
        $this->renameSchema(self::TABLES, self::COLUMNS, 'target', 'org_user');
    }

    public function down(): void
    {
        $tables = array_flip(self::TABLES);

        $columns = [];
        foreach (self::COLUMNS as $table => $renames) {
            $columns[self::TABLES[$table] ?? $table] = array_flip($renames);
        }

        $this->renameSchema($tables, $columns, 'org_user', 'target');
    }

    /**
     * @param  array<string, string>  $tables  Table names before => after.
     * @param  array<string, array<string, string>>  $columns  Keyed by the table name before the table rename.
     */
    private function renameSchema(array $tables, array $columns, string $fromToken, string $toToken): void
    {
        foreach ($columns as $table => $renames) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($renames as $from => $to) {
                if (Schema::hasColumn($table, $from) && ! Schema::hasColumn($table, $to)) {
                    Schema::table($table, function (Blueprint $blueprint) use ($from, $to): void {
                        $blueprint->renameColumn($from, $to);
                    });
                }
            }
        }

        foreach ($tables as $from => $to) {
            if (Schema::hasTable($from) && ! Schema::hasTable($to)) {
                Schema::rename($from, $to);
            }
        }

        $affected = array_unique([
            ...array_map(fn (string $table): string => $tables[$table] ?? $table, array_keys($columns)),
            ...array_values($tables),
        ]);

        foreach ($affected as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $this->replaceForeignKeys($table, $fromToken);
            $this->replaceIndexes($table, $fromToken, $toToken);
        }
    }

    /**
     * Recreates foreign keys whose names carry the old token, so they get the default name for their column.
     */
    private function replaceForeignKeys(string $table, string $fromToken): void
    {
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            if (! str_contains($foreignKey['name'], $fromToken)) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($foreignKey): void {
                $blueprint->dropForeign($foreignKey['name']);
            });

            Schema::table($table, function (Blueprint $blueprint) use ($foreignKey): void {
                $blueprint->foreign($foreignKey['columns'])
                    ->references($foreignKey['foreign_columns'])
                    ->on($foreignKey['foreign_table'])
                    ->onUpdate($foreignKey['on_update'])
                    ->onDelete($foreignKey['on_delete']);
            });
        }
    }

    /**
     * Renames indexes whose names carry the old token, so later Laravel index helpers find them.
     */
    private function replaceIndexes(string $table, string $fromToken, string $toToken): void
    {
        $indexes = Schema::getIndexes($table);
        $existingNames = array_column($indexes, 'name');

        foreach ($indexes as $index) {
            if ($index['primary'] || ! str_contains($index['name'], $fromToken)) {
                continue;
            }

            $newName = str_replace($fromToken, $toToken, $index['name']);
            if (in_array($newName, $existingNames, true)) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($index, $newName): void {
                $blueprint->renameIndex($index['name'], $newName);
            });
        }
    }
};
