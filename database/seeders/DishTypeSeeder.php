<?php

namespace Database\Seeders;

use App\Models\DishType;
use Illuminate\Database\Seeder;

// The dish types synced dishes are filed under, from database/seeders/data/dish_types.csv.
// Running it again keeps the rows it already made: a type is looked up by its name.
// (There is no dish seeder: dishes come from Dish Masterlist -> Sync.)
class DishTypeSeeder extends Seeder
{
    public function run(): void
    {
        $handle = fopen(database_path('seeders/data/dish_types.csv'), 'r');
        fgetcsv($handle); // the headings

        while (($row = fgetcsv($handle)) !== false) {
            if (trim((string) ($row[0] ?? '')) === '') {
                continue;
            }

            DishType::firstOrCreate(
                ['type_name' => trim($row[0])],
                ['description' => trim((string) ($row[1] ?? '')) ?: null, 'is_active' => true]
            );
        }

        fclose($handle);
    }
}
