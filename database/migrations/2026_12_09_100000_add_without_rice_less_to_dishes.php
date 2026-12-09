<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// A plate without rice is no longer a setting plus a tick: the dish itself says how much a plate costs LESS
// without its rice (dishes.without_rice_less, empty = it cannot be had without rice). The item list's own
// "X Without Rice" items are not dishes, so the ones already synced are removed (the sync leaves them out).
//  - The old tick + the one rice price become that amount on every dish that had the tick.
//  - A "X Without Rice" dish that was priced below a priced "X" gives that difference when nothing is set yet.
//  - The old settings and the ticks are dropped.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dishes', function (Blueprint $table) {
            $table->decimal('without_rice_less', 10, 2)->nullable()->after('price');
        });

        $rice = (float) DB::table('settings')->where('key', 'ala_carte.rice_price')->value('value');

        if ($rice > 0) {
            DB::table('dishes')->where('includes_rice', true)->where('price', '>', $rice)->update(['without_rice_less' => $rice]);
        }

        $dishes = DB::table('dishes')->whereNull('deleted_at')->orderBy('dish_id')->get(['dish_id', 'dish_name', 'price', 'item_code']);
        $byName = $dishes->mapWithKeys(fn ($dish) => [mb_strtolower(trim((string) $dish->dish_name)) => $dish]);
        $remove = [];

        foreach ($dishes as $plain) {
            if (! preg_match('/^(.+?)\s+without rice$/', mb_strtolower(trim((string) $plain->dish_name)), $found)) {
                continue;
            }

            $dish = $byName[$found[1]] ?? null;

            if ($dish && (float) $plain->price > 0 && (float) $dish->price > (float) $plain->price) {
                DB::table('dishes')->where('dish_id', $dish->dish_id)->whereNull('without_rice_less')
                    ->update(['without_rice_less' => round((float) $dish->price - (float) $plain->price, 2)]);
            }

            if ($plain->item_code !== null) {
                $remove[] = $plain->dish_id;
            }
        }

        foreach (array_chunk($remove, 500) as $chunk) {
            DB::table('dishes')->whereIn('dish_id', $chunk)->update(['deleted_at' => now(), 'updated_at' => now()]);
        }

        DB::table('settings')->whereIn('key', ['ala_carte.mode', 'ala_carte.rice_price'])->delete();

        Schema::table('dishes', function (Blueprint $table) {
            $table->dropColumn('includes_rice');
        });

        Schema::table('dish_requests', function (Blueprint $table) {
            $table->dropColumn('includes_rice');
        });
    }

    // The removed dishes, the settings and the old ticks are not brought back: only the columns.
    public function down(): void
    {
        Schema::table('dish_requests', function (Blueprint $table) {
            $table->boolean('includes_rice')->default(false);
        });

        Schema::table('dishes', function (Blueprint $table) {
            $table->boolean('includes_rice')->default(false);
            $table->dropColumn('without_rice_less');
        });
    }
};
