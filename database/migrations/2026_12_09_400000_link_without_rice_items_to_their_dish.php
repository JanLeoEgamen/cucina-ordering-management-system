<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// The item list's "X Without Rice" items are kept as rows of `dishes` again (the item code is a record that
// matters), hidden from every screen and linked to the dish X: `dishes.without_rice_of` on the without-rice
// row. A dish "can be had without rice" while an active such row points at it, so the `without_rice` mark of
// 2026_12_09_300000 is no longer needed. The next sync stores the rows and links them; this links the ones
// already in the table.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dishes', function (Blueprint $table) {
            $table->unsignedBigInteger('without_rice_of')->nullable()->after('price')->index();
        });

        $live = DB::table('dishes')->whereNull('deleted_at')->orderBy('dish_id')->get(['dish_id', 'dish_name']);
        $bases = [];

        foreach ($live as $dish) {
            if (! preg_match('/\swithout rice$/i', trim($dish->dish_name))) {
                $bases[mb_strtolower(trim($dish->dish_name))] ??= (int) $dish->dish_id;
            }
        }

        foreach ($live as $dish) {
            if (preg_match('/^(.+?)\s+without rice$/i', trim($dish->dish_name), $found) && isset($bases[mb_strtolower(trim($found[1]))])) {
                DB::table('dishes')->where('dish_id', $dish->dish_id)->update(['without_rice_of' => $bases[mb_strtolower(trim($found[1]))]]);
            }
        }

        Schema::table('dishes', function (Blueprint $table) {
            $table->dropColumn('without_rice');
        });
    }

    // The marks are not brought back (the next sync recalculates them), only the column.
    public function down(): void
    {
        Schema::table('dishes', function (Blueprint $table) {
            $table->boolean('without_rice')->default(false)->after('price');
            $table->dropIndex(['without_rice_of']);
            $table->dropColumn('without_rice_of');
        });
    }
};
