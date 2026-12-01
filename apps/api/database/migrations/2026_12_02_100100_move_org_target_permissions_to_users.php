<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Organization target permissions are now user permissions.
 *
 * Every role and direct grant that held a target permission is moved to the matching user permission,
 * so no organization loses access, and the old permission rows are removed. Literal names are used on
 * purpose so later catalog changes cannot alter this migration.
 */
return new class extends Migration
{
    /** @var array<string, string> Old permission name => new permission name. */
    private const RENAMES = [
        'org.targets.view' => 'org.users.view',
        'org.targets.manage' => 'org.users.manage',
    ];

    private const GUARD = 'web';

    public function up(): void
    {
        $tables = config('permission.table_names');
        $now = now();

        foreach (self::RENAMES as $from => $to) {
            $fromId = DB::table($tables['permissions'])->where('name', $from)->where('guard_name', self::GUARD)->value('id');
            if ($fromId === null) {
                continue;
            }

            $toId = DB::table($tables['permissions'])->where('name', $to)->where('guard_name', self::GUARD)->value('id');
            if ($toId === null) {
                $toId = DB::table($tables['permissions'])->insertGetId([
                    'name' => $to,
                    'guard_name' => self::GUARD,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $this->movePermission($tables, (int) $fromId, (int) $toId);
            DB::table($tables['permissions'])->where('id', $fromId)->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Intentionally empty: grants may have been edited since the rename.
    }

    /**
     * @param  array<string, string>  $tables
     */
    private function movePermission(array $tables, int $fromId, int $toId): void
    {
        $roleIds = DB::table($tables['role_has_permissions'])->where('permission_id', $fromId)->pluck('role_id');
        foreach ($roleIds->chunk(500) as $chunk) {
            DB::table($tables['role_has_permissions'])->insertOrIgnore(
                $chunk->map(fn (mixed $roleId): array => ['permission_id' => $toId, 'role_id' => $roleId])->values()->all(),
            );
        }
        DB::table($tables['role_has_permissions'])->where('permission_id', $fromId)->delete();

        $grants = DB::table($tables['model_has_permissions'])->where('permission_id', $fromId)->get();
        foreach ($grants->chunk(500) as $chunk) {
            DB::table($tables['model_has_permissions'])->insertOrIgnore(
                $chunk->map(fn (object $grant): array => [...(array) $grant, 'permission_id' => $toId])->values()->all(),
            );
        }
        DB::table($tables['model_has_permissions'])->where('permission_id', $fromId)->delete();
    }
};
