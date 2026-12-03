<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

// On a database that already has roles the new permission goes to Super Admin only: an
// administrator hands it out.
return new class extends Migration
{
    private const PERMISSION = 'send announcements';

    public function up(): void
    {
        if (! DB::table('roles')->exists()) {
            return;
        }

        $now = now();

        DB::table('permissions')->insertOrIgnore(['name' => self::PERMISSION, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);

        $id = DB::table('permissions')->where('guard_name', 'web')->where('name', self::PERMISSION)->value('id');

        foreach (DB::table('roles')->where('name', 'Super Admin')->where('guard_name', 'web')->pluck('id') as $roleId) {
            DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $id, 'role_id' => $roleId]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->where('guard_name', 'web')->where('name', self::PERMISSION)->pluck('id');

        DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
