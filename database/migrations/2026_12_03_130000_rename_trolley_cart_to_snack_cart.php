<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

// "Trolley Cart" is now "Snack Cart": moves what 2026_12_03_120000 and the app stored under the
// old name (session type, permissions and who holds them, the location setting, bell links).
return new class extends Migration
{
    public function up(): void
    {
        $this->rename('trolley', 'snack');
    }

    public function down(): void
    {
        $this->rename('snack', 'trolley');
    }

    private function rename(string $from, string $to): void
    {
        DB::table('ready_to_eat_meal_sessions')->where('session_type', $from . '_cart')->update(['session_type' => $to . '_cart']);

        foreach (['view', 'create', 'edit', 'delete', 'end'] as $action) {
            $old = "{$action} {$from}-cart-sessions";
            $new = "{$action} {$to}-cart-sessions";

            if (! DB::table('permissions')->where('name', $old)->exists()) {
                continue;
            }

            // The seeder may have run before this migration: the row being renamed keeps the grants.
            DB::table('permissions')->where('name', $new)->delete();
            DB::table('permissions')->where('name', $old)->update(['name' => $new]);
        }

        if (DB::table('settings')->where('key', $from . '_cart.location')->exists()) {
            DB::table('settings')->where('key', $to . '_cart.location')->delete();
            DB::table('settings')->where('key', $from . '_cart.location')->update(['key' => $to . '_cart.location']);
        }

        DB::table('user_notifications')->where('url', 'like', "%/{$from}-cart-sessions/%")
            ->update(['url' => DB::raw("REPLACE(url, '/{$from}-cart-sessions/', '/{$to}-cart-sessions/')")]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
