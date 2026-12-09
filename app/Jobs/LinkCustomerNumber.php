<?php

namespace App\Jobs;

use App\Support\CustomerSync;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

// Gives ONE new (or renamed) account its customer number from the company customer list, the
// same match the Users sync makes for everyone (CustomerSync::linkUser). Not retried: the
// nightly users:sync is the retry.
class LinkCustomerNumber implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    // The customer database is another server: a slow answer must not hold the worker for ever.
    public int $timeout = 60;

    public function __construct(public int $userId)
    {
    }

    public function handle(): void
    {
        // Never throws: with QUEUE_CONNECTION=sync this runs inside the sign-up request.
        try {
            CustomerSync::linkUser($this->userId);
        } catch (Throwable $exception) {
            Log::warning('Customer number could not be matched', ['user_id' => $this->userId, 'error' => $exception->getMessage()]);
        }
    }
}
