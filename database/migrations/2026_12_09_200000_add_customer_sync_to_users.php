<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

// Users -> Sync (App\Support\CustomerSync): an account's number and name in the company customer
// list. On a database that already has roles the new permission goes to Super Admin only.
return new class extends Migration
{
    private const PERMISSION = 'sync users';

    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Not unique: a deleted account keeps its number.
            $table->string('customer_number', 50)->nullable()->after('employee_id');
            $table->string('bos_customer_name')->nullable()->after('customer_number');
        });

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

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['customer_number', 'bos_customer_name']);
        });
    }
};
