<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

// Trolley Cart Sessions are sessions of a second type in the same tables, so stock, orders and
// payments work for both. `checkout_group` links the two orders one checkout creates when a cart
// holds both kinds. On a database that already has roles the new permissions go to Super Admin
// only: an administrator hands them out.
return new class extends Migration
{
    private const PERMISSIONS = [
        'view trolley-cart-sessions', 'create trolley-cart-sessions', 'edit trolley-cart-sessions',
        'delete trolley-cart-sessions', 'end trolley-cart-sessions',
    ];

    public function up(): void
    {
        Schema::table('ready_to_eat_meal_sessions', function (Blueprint $table) {
            $table->string('session_type', 20)->default('ready_to_eat');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->string('checkout_group', 36)->nullable();
        });

        if (! DB::table('roles')->exists()) {
            return;
        }

        $now = now();

        DB::table('permissions')->insertOrIgnore(array_map(fn (string $name) => [
            'name' => $name,
            'guard_name' => 'web',
            'created_at' => $now,
            'updated_at' => $now,
        ], self::PERMISSIONS));

        $ids = DB::table('permissions')->where('guard_name', 'web')->whereIn('name', self::PERMISSIONS)->pluck('id');
        $superAdmins = DB::table('roles')->where('name', 'Super Admin')->where('guard_name', 'web')->pluck('id');

        foreach ($superAdmins as $roleId) {
            DB::table('role_has_permissions')->insertOrIgnore($ids->map(fn ($id) => ['permission_id' => $id, 'role_id' => $roleId])->all());
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->where('guard_name', 'web')->whereIn('name', self::PERMISSIONS)->pluck('id');

        if ($ids->isNotEmpty()) {
            DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
            DB::table('permissions')->whereIn('id', $ids)->delete();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }

        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('checkout_group'));
        Schema::table('ready_to_eat_meal_sessions', fn (Blueprint $table) => $table->dropColumn('session_type'));
    }
};
