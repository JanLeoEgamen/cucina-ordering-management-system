<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

// The dashboard's session calendar: every role that may open a sessions page gets it.
// A fresh database has no roles yet: nothing happens and the seeder does the rest.
return new class extends Migration
{
    private const NEW = 'view dashboard-calendar';

    private const HAD_IT = ['view ready-to-eat-meal-sessions', 'view snack-cart-sessions'];

    public function up(): void
    {
        $sources = DB::table('permissions')->whereIn('name', self::HAD_IT)->where('guard_name', 'web')->pluck('id');
        $roleIds = DB::table('role_has_permissions')->whereIn('permission_id', $sources)->distinct()->pluck('role_id');

        if ($roleIds->isEmpty()) {
            return;
        }

        $now = now();

        DB::table('permissions')->insertOrIgnore([
            'name' => self::NEW,
            'guard_name' => 'web',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $permissionId = DB::table('permissions')->where('name', self::NEW)->where('guard_name', 'web')->value('id');

        DB::table('role_has_permissions')->insertOrIgnore(
            $roleIds->map(fn ($roleId) => ['permission_id' => $permissionId, 'role_id' => $roleId])->all()
        );

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $permissionId = DB::table('permissions')->where('name', self::NEW)->where('guard_name', 'web')->value('id');

        if (! $permissionId) {
            return;
        }

        DB::table('role_has_permissions')->where('permission_id', $permissionId)->delete();
        DB::table('permissions')->where('id', $permissionId)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
