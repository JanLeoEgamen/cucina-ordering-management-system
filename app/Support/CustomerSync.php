<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

// Users -> Sync: an account gets the customer number of the company customer list (view
// `customers_dbase` of the `items` connection, read only) whose name is the account's first + last
// name, ignoring case and extra spaces. Nothing else about the account changes. The two columns
// mirror the match: an account whose name no longer matches loses them. With more than one account
// or customer under a name nobody is guessed: only a link already made is kept.
class CustomerSync
{
    public const VIEW = 'customers_dbase';

    public const WAREHOUSE = 'CKSLS601';

    // The customers to match: number => name.
    public static function customers(): array
    {
        $rows = DB::connection('items')->table(self::VIEW)
            ->where('so_warehouse_code', self::WAREHOUSE)
            ->orderBy('customer_number')
            ->get(['customer_number', 'bos_customer_name']);

        $customers = [];

        foreach ($rows as $row) {
            $number = trim((string) $row->customer_number);
            $name = mb_substr(self::squash((string) $row->bos_customer_name), 0, 255);

            if ($number !== '' && $name !== '' && mb_strlen($number) <= 50) {
                $customers[$number] = $name;
            }
        }

        return $customers;
    }

    // Bring the accounts in line with `$customers`. `$apply` false = only say what would happen.
    // Returns ['linked', 'updated' (counts), 'cleared', 'unsure' (names), 'matched', 'accounts'].
    public static function run(array $customers, bool $apply): array
    {
        $numbersByName = [];

        foreach ($customers as $number => $name) {
            $numbersByName[self::fold($name)][] = (string) $number;
        }

        return DB::transaction(function () use ($customers, $numbersByName, $apply) {
            $users = DB::table('users')->whereNull('deleted_at')->orderBy('id')->lockForUpdate()->get();
            $namesakes = $users->countBy(fn (object $user) => self::fold($user->first_name . ' ' . $user->last_name));

            $now = now();
            $writes = $cleared = $unsure = [];
            $linked = $updated = $matched = 0;

            foreach ($users as $user) {
                $fullName = self::squash($user->first_name . ' ' . $user->last_name);
                $key = mb_strtolower($fullName);
                $numbers = $numbersByName[$key] ?? [];
                $number = null;

                if (in_array((string) $user->customer_number, $numbers, true)) {
                    $number = (string) $user->customer_number;
                } elseif (count($numbers) === 1 && $namesakes[$key] === 1) {
                    $number = $numbers[0];
                } elseif ($numbers !== []) {
                    $unsure[] = $fullName;
                }

                $matched += $number === null ? 0 : 1;
                $name = $number === null ? null : $customers[$number];

                if ($user->customer_number === $number && $user->bos_customer_name === $name) {
                    continue;
                }

                if ($number === null) {
                    $cleared[] = $fullName;
                } elseif ($user->customer_number === null) {
                    $linked++;
                } else {
                    $updated++;
                }

                $writes[] = array_merge((array) $user, ['customer_number' => $number, 'bos_customer_name' => $name, 'updated_at' => $now]);
            }

            if ($apply) {
                // One statement per 100 accounts; only the three listed columns are written.
                foreach (array_chunk($writes, 100) as $chunk) {
                    DB::table('users')->upsert($chunk, ['id'], ['customer_number', 'bos_customer_name', 'updated_at']);
                }
            }

            return [
                'linked' => $linked,
                'updated' => $updated,
                'cleared' => $cleared,
                'unsure' => $unsure,
                'matched' => $matched,
                'accounts' => $users->count(),
            ];
        });
    }

    // The sentences the person reads before confirming (`$done` false) and after.
    public static function summary(array $result, bool $done): string
    {
        $users = fn (int $count) => $count . ($count === 1 ? ' user' : ' users');
        $some = fn (array $names) => implode(', ', array_slice($names, 0, 8)) . (count($names) > 8 ? ', ...' : '');
        $sentences = [];

        if ($result['linked']) {
            $sentences[] = $users($result['linked']) . ($done ? ' given their customer number.' : ' to get their customer number.');
        }

        if ($result['updated']) {
            $sentences[] = $users($result['updated']) . ($done ? ' updated.' : ' to update.');
        }

        if ($result['cleared']) {
            $sentences[] = $users(count($result['cleared'])) . ($done ? ' cleared' : ' to CLEAR') . ', name no longer matches (' . $some($result['cleared']) . ').';
        }

        if (! $result['linked'] && ! $result['updated'] && ! $result['cleared']) {
            $sentences[] = 'Nothing to change.';
        }

        if ($result['unsure']) {
            $sentences[] = $users(count($result['unsure'])) . ' skipped, more than one account or customer has the name (' . $some($result['unsure']) . ').';
        }

        $sentences[] = $result['matched'] . ' of ' . $users($result['accounts']) . ($done ? ' now match the customer list.' : ' will match the customer list.');

        return implode(' ', $sentences);
    }

    private static function squash(string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
    }

    private static function fold(string $name): string
    {
        return mb_strtolower(self::squash($name));
    }
}
