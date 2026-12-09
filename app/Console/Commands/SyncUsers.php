<?php

namespace App\Console\Commands;

use App\Support\CustomerSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

// The nightly Users sync (the Sync button without the preview). What it did is logged: the audit
// trail only sees people.
class SyncUsers extends Command
{
    protected $signature = 'users:sync';

    protected $description = 'Give users their customer number from the company customer list';

    public function handle(): int
    {
        if (! config('database.connections.items.database')) {
            $this->warn('The customer database is not set up (ITEMS_DB_* in .env); nothing to sync.');

            return self::SUCCESS;
        }

        // A database that cannot be read throws, and the scheduler logs it.
        $customers = CustomerSync::customers();

        // Accounts with no match are cleared, so an empty answer would clear everyone.
        if ($customers === []) {
            Log::warning('User sync: the customer list came back empty, so nothing was changed.');
            $this->error('The customer list came back empty, so nothing was changed.');

            return self::FAILURE;
        }

        $summary = CustomerSync::summary(CustomerSync::run($customers, true), true);

        Log::info('User sync: ' . $summary);
        $this->info($summary);

        return self::SUCCESS;
    }
}
