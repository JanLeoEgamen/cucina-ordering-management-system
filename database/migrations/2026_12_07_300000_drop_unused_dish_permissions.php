<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

// Dishes are no longer created or deleted by hand: without this a kept database would still offer
// both checkboxes on the Roles page. (The role links go with them, by cascade.)
return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->whereIn('name', ['create dishes', 'delete dishes'])->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Nothing checks them any more, so there is nothing to bring back.
    }
};
