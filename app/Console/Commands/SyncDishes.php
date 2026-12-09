<?php

namespace App\Console\Commands;

use App\Support\ItemSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

// The nightly Dish Masterlist sync (the Sync button without the preview). What it did is logged:
// the audit trail only sees people.
class SyncDishes extends Command
{
    protected $signature = 'dishes:sync';

    protected $description = 'Sync the Dish Masterlist with the company item list';

    public function handle(): int
    {
        if (! config('database.connections.items.database')) {
            $this->warn('The item database is not set up (ITEMS_DB_* in .env); nothing to sync.');

            return self::SUCCESS;
        }

        // A database that cannot be read throws, and the scheduler logs it.
        $items = ItemSync::items();

        // Dishes with no item are removed, so an empty answer would empty the masterlist.
        if ($items === []) {
            Log::warning('Dish sync: the item list came back empty, so nothing was changed.');
            $this->error('The item list came back empty, so nothing was changed.');

            return self::FAILURE;
        }

        $summary = ItemSync::summary(ItemSync::run($items, true), true);

        Log::info('Dish sync: ' . $summary);
        $this->info($summary);

        return self::SUCCESS;
    }
}
