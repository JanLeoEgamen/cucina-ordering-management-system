<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

// "Ready-To-Eat Meals" became "Ready-To-Eat Meal Sessions". Same moves as the migration before it
// (already applied, so left as it was): tables, columns, permissions, settings keys and stored links.
return new class extends Migration
{
    private const TABLES = [
        'ready_to_eat_meals' => 'ready_to_eat_meal_sessions',
        'ready_to_eat_meal_dishes' => 'ready_to_eat_meal_session_dishes',
    ];

    // table (new name) => [old column => new column]
    private const COLUMNS = [
        'ready_to_eat_meal_sessions' => ['ready_to_eat_meal_id' => 'ready_to_eat_meal_session_id'],
        'ready_to_eat_meal_session_dishes' => [
            'ready_to_eat_meal_dish_id' => 'ready_to_eat_meal_session_dish_id',
            'ready_to_eat_meal_id' => 'ready_to_eat_meal_session_id',
        ],
        'orders' => ['ready_to_eat_meal_id' => 'ready_to_eat_meal_session_id'],
        'order_items' => ['ready_to_eat_meal_dish_id' => 'ready_to_eat_meal_session_dish_id'],
    ];

    private const OLD_INDEX = 'ready_to_eat_meal_dishes_ready_to_eat_meal_id_dish_id_unique';

    private const NEW_INDEX = 'rtem_session_dishes_session_dish_unique';

    private const PERMISSIONS = [
        'view ready-to-eat-meals' => 'view ready-to-eat-meal-sessions',
        'create ready-to-eat-meals' => 'create ready-to-eat-meal-sessions',
        'edit ready-to-eat-meals' => 'edit ready-to-eat-meal-sessions',
        'delete ready-to-eat-meals' => 'delete ready-to-eat-meal-sessions',
        'end ready-to-eat-meals' => 'end ready-to-eat-meal-sessions',
    ];

    private const SETTINGS = [
        'ready_to_eat_meal.default_start_time' => 'ready_to_eat_meal_session.default_start_time',
        'ready_to_eat_meal.default_end_time' => 'ready_to_eat_meal_session.default_end_time',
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
        $this->renameData(self::PERMISSIONS, self::SETTINGS, '/ready-to-eat-meals', '/ready-to-eat-meal-sessions');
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

        $this->renameData(array_flip(self::PERMISSIONS), array_flip(self::SETTINGS), '/ready-to-eat-meal-sessions', '/ready-to-eat-meals');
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
        $table = 'ready_to_eat_meal_session_dishes';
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
