<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// "Less without rice" is ONE amount in System Configuration (setting `ala_carte.rice_price`), and a dish only
// carries a mark, `dishes.without_rice`, that the item sync keeps from the item list (a dish can be had
// without rice while an active "X Without Rice" item exists). This replaces the per-dish amount of
// 2026_12_09_100000:
//  - a dish that had an amount is marked, and the most common amount becomes the setting (unless one is set);
//  - a dish whose "X Without Rice" row is in the table (even removed: that migration removed them) is marked.
// The next sync recalculates the mark from the item list.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dishes', function (Blueprint $table) {
            $table->boolean('without_rice')->default(false)->after('price');
        });

        DB::table('dishes')->where('without_rice_less', '>', 0)->update(['without_rice' => true]);

        $common = DB::table('dishes')->where('without_rice_less', '>', 0)
            ->select('without_rice_less', DB::raw('count(*) as dishes'))
            ->groupBy('without_rice_less')->orderByDesc('dishes')->orderBy('without_rice_less')->value('without_rice_less');

        if ($common !== null && (float) DB::table('settings')->where('key', 'ala_carte.rice_price')->value('value') <= 0) {
            DB::table('settings')->updateOrInsert(
                ['key' => 'ala_carte.rice_price'],
                ['value' => number_format((float) $common, 2, '.', ''), 'created_at' => now(), 'updated_at' => now()],
            );
        }

        $names = DB::table('dishes')->whereNull('deleted_at')->pluck('dish_id', 'dish_name')
            ->mapWithKeys(fn ($id, $name) => [mb_strtolower(trim((string) $name)) => (int) $id]);
        $marked = [];

        foreach (DB::table('dishes')->pluck('dish_name') as $name) {
            if (preg_match('/^(.+?)\s+without rice$/', mb_strtolower(trim((string) $name)), $found) && isset($names[$found[1]])) {
                $marked[] = $names[$found[1]];
            }
        }

        foreach (array_chunk($marked, 500) as $chunk) {
            DB::table('dishes')->whereIn('dish_id', $chunk)->update(['without_rice' => true]);
        }

        Schema::table('dishes', function (Blueprint $table) {
            $table->dropColumn('without_rice_less');
        });
    }

    // The marks go back as nothing: the amount of each dish is not recovered.
    public function down(): void
    {
        Schema::table('dishes', function (Blueprint $table) {
            $table->decimal('without_rice_less', 10, 2)->nullable()->after('price');
            $table->dropColumn('without_rice');
        });
    }
};
