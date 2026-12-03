<?php

namespace App\Models;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

// Announcements: a static query builder model like the other ones. A cancelled one is soft deleted.
class Announcement
{
    public const EVERYONE = 'all';

    public const ROLES = 'roles';

    public const COMPANIES = 'companies';

    public const AUDIENCES = [self::EVERYONE, self::ROLES, self::COMPANIES];

    protected const TABLE = 'announcements';

    // The history, newest first, with the sender's name.
    public static function page(int $perPage = 10): LengthAwarePaginator
    {
        return DB::table(self::TABLE)
            ->leftJoin('users', 'users.id', '=', self::TABLE . '.created_by')
            ->whereNull(self::TABLE . '.deleted_at')
            ->orderByDesc(self::TABLE . '.announcement_id')
            ->select([self::TABLE . '.*', DB::raw(User::fullNameSql('users') . ' as sender_name')])
            ->paginate($perPage);
    }

    public static function findById(int $announcementId): ?object
    {
        return DB::table(self::TABLE)->where('announcement_id', $announcementId)->whereNull('deleted_at')->first();
    }

    public static function createAnnouncement(string $title, string $message, string $audience, array $ids, Carbon $sendAt, int $createdBy): int
    {
        return (int) DB::table(self::TABLE)->insertGetId([
            'title' => $title,
            'message' => $message,
            'audience' => $audience,
            'audience_ids' => $audience === self::EVERYONE ? null : json_encode(array_map('intval', array_values($ids))),
            'send_at' => $sendAt,
            'created_by' => $createdBy,
            'created_at' => now(),
            'updated_at' => now(),
        ], 'announcement_id');
    }

    public static function audienceIds(object $announcement): array
    {
        return json_decode((string) $announcement->audience_ids, true) ?: [];
    }

    // Who gets it, judged when it is sent: never the sender, never a deleted account, and
    // nobody when the chosen roles / companies are empty.
    public static function recipients(object $announcement): LazyCollection
    {
        $ids = self::audienceIds($announcement);

        return User::query()
            ->where('id', '!=', (int) $announcement->created_by)
            ->when($announcement->audience === self::ROLES, fn ($query) => $query->whereHas('roles', fn ($roles) => $roles->whereIn('roles.id', $ids)))
            ->when($announcement->audience === self::COMPANIES, fn ($query) => $query->whereIn('company_id', $ids))
            ->select(['id', 'email'])
            ->cursor();
    }

    // Mark it sent. One conditional UPDATE: false when it was already sent, was cancelled or is
    // not due yet, so it can never go out twice or early (one minute of slack for the clock).
    public static function claim(int $announcementId): bool
    {
        return DB::table(self::TABLE)
            ->where('announcement_id', $announcementId)
            ->whereNull('sent_at')
            ->whereNull('deleted_at')
            ->where('send_at', '<=', now()->addMinute())
            ->update(['sent_at' => now(), 'updated_at' => now()]) === 1;
    }

    public static function setRecipientsCount(int $announcementId, int $count): void
    {
        DB::table(self::TABLE)->where('announcement_id', $announcementId)->update(['recipients_count' => $count]);
    }

    // Only one that has not been sent can be cancelled.
    public static function cancel(int $announcementId): bool
    {
        return DB::table(self::TABLE)
            ->where('announcement_id', $announcementId)
            ->whereNull('sent_at')
            ->whereNull('deleted_at')
            ->update(['deleted_at' => now()]) === 1;
    }
}
