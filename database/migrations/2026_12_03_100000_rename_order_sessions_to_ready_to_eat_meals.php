<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

// "Order sessions" became "Ready-To-Eat Meals". The applied migrations stay as they were; this one
// moves the data: tables, columns, the permission names (so every role keeps what it had), the
// settings keys and the links inside notifications already sent. The audit trail is history: untouched.
return new class extends Migration
{
    private const TABLES = [
        'order_sessions' => 'ready_to_eat_meals',
        'session_dishes' => 'ready_to_eat_meal_dishes',
    ];

    // table (new name) => [old column => new column]
    private const COLUMNS = [
        'ready_to_eat_meals' => ['session_id' => 'ready_to_eat_meal_id'],
        'ready_to_eat_meal_dishes' => [
            'session_dish_id' => 'ready_to_eat_meal_dish_id',
            'session_id' => 'ready_to_eat_meal_id',
        ],
        'orders' => ['session_id' => 'ready_to_eat_meal_id'],
        'order_items' => ['session_dish_id' => 'ready_to_eat_meal_dish_id'],
    ];

    private const OLD_INDEX = 'session_dishes_session_id_dish_id_unique';

    private const NEW_INDEX = 'ready_to_eat_meal_dishes_ready_to_eat_meal_id_dish_id_unique';

    private const PERMISSIONS = [
        'view order-sessions' => 'view ready-to-eat-meals',
        'create order-sessions' => 'create ready-to-eat-meals',
        'edit order-sessions' => 'edit ready-to-eat-meals',
        'delete order-sessions' => 'delete ready-to-eat-meals',
        'end order-sessions' => 'end ready-to-eat-meals',
    ];

    private const SETTINGS = [
        'order_session.default_start_time' => 'ready_to_eat_meal.default_start_time',
        'order_session.default_end_time' => 'ready_to_eat_meal.default_end_time',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $from => $to) {
            Schema::rename($from, $to);
        }

        foreach (self::COLUMNS as $table => $pairs) {
            $this->renameColumns($table, $pairs);
        }

        $this->renameUnique(self::OLD_INDEX, self::NEW_INDEX);
        $this->renameData(self::PERMISSIONS, self::SETTINGS, '/order-sessions', '/ready-to-eat-meals');
    }

    public function down(): void
    {
        $this->renameUnique(self::NEW_INDEX, self::OLD_INDEX);

        foreach (self::COLUMNS as $table => $pairs) {
            $this->renameColumns($table, array_flip($pairs));
        }

        foreach (self::TABLES as $from => $to) {
            Schema::rename($to, $from);
        }

        $this->renameData(array_flip(self::PERMISSIONS), array_flip(self::SETTINGS), '/ready-to-eat-meals', '/order-sessions');
    }

    private function renameColumns(string $table, array $pairs): void
    {
        foreach ($pairs as $from => $to) {
            Schema::table($table, fn (Blueprint $t) => $t->renameColumn($from, $to));
        }
    }

    // `RENAME INDEX` does not exist on older MariaDB. The new index goes FIRST: a foreign key
    // relies on the old one and MySQL refuses to drop it until another covers the column.
    private function renameUnique(string $from, string $to): void
    {
        $table = 'ready_to_eat_meal_dishes';
        $index = collect(Schema::getIndexes($table))->firstWhere('name', $from);

        if ($index !== null) {
            Schema::table($table, function (Blueprint $t) use ($from, $to, $index) {
                $t->unique($index['columns'], $to);
                $t->dropUnique($from);
            });
        }
    }

    private function renameData(array $permissions, array $settings, string $fromPath, string $toPath): void
    {
        foreach ($permissions as $from => $to) {
            DB::table('permissions')->where('name', $from)->update(['name' => $to]);
        }

        foreach ($settings as $from => $to) {
            DB::table('settings')->where('key', $from)->update(['key' => $to]);
        }

        // REPLACE() is the same in SQLite and MySQL.
        DB::table('user_notifications')->where('url', 'like', '%' . $fromPath . '%')
            ->update(['url' => DB::raw("REPLACE(url, '" . $fromPath . "', '" . $toPath . "')")]);

        // The roles' permissions are cached by name: forget them.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
