<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\Company;
use App\Models\Role;
use App\Support\OrderNotifier;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

// Staff write a message that everyone, or the people of chosen roles / companies, get as a
// notification, now or at a set time. The page also lists what was sent and what is waiting.
class AnnouncementController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('permission:send announcements'),
        ];
    }

    public function index()
    {
        $announcements = Announcement::page();
        $roles = self::roleOptions();
        $companies = Company::allOptions();

        $names = [
            Announcement::ROLES => array_column($roles, 'name', 'id'),
            Announcement::COMPANIES => array_column($companies, 'name', 'id'),
        ];

        foreach ($announcements as $announcement) {
            $chosen = array_intersect_key($names[$announcement->audience] ?? [], array_flip(Announcement::audienceIds($announcement)));
            $announcement->audience_label = match ($announcement->audience) {
                Announcement::ROLES => __('Roles: :names', ['names' => implode(', ', $chosen) ?: '—']),
                Announcement::COMPANIES => __('Companies: :names', ['names' => implode(', ', $chosen) ?: '—']),
                default => __('Everyone'),
            };
        }

        return view('announcements.index', compact('announcements', 'roles', 'companies'));
    }

    public function store(Request $request)
    {
        // A textarea posts line breaks as CRLF but counts each as one character.
        $request->merge(['message' => str_replace("\r\n", "\n", (string) $request->input('message'))]);

        // The title / message limits are the widths of user_notifications.title / body.
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'message' => ['required', 'string', 'max:500'],
            'audience' => ['required', Rule::in(Announcement::AUDIENCES)],
            'role_ids' => ['exclude_unless:audience,roles', 'required', 'array'],
            'role_ids.*' => [Rule::in(array_column(self::roleOptions(), 'id'))],
            'company_ids' => ['exclude_unless:audience,companies', 'required', 'array'],
            'company_ids.*' => [Rule::in(array_column(Company::allOptions(), 'id'))],
            'when' => ['required', Rule::in(['now', 'later'])],
            // Ignored for "now": the hidden fields may still hold a date picked before switching.
            'send_date' => ['exclude_unless:when,later', 'required', 'date_format:Y-m-d'],
            'send_time' => ['exclude_unless:when,later', 'required', 'date_format:H:i'],
        ], [], ['role_ids' => __('roles'), 'company_ids' => __('companies'), 'send_date' => __('send date'), 'send_time' => __('send time')]);

        $scheduled = $data['when'] === 'later';
        $sendAt = $scheduled ? Carbon::parse($data['send_date'] . ' ' . $data['send_time']) : now();

        if ($scheduled && ! $sendAt->isFuture()) {
            throw ValidationException::withMessages(['send_time' => __('Choose a time in the future.')]);
        }

        $id = Announcement::createAnnouncement(
            $data['title'],
            $data['message'],
            $data['audience'],
            $data['role_ids'] ?? $data['company_ids'] ?? [],
            $sendAt,
            (int) auth()->id(),
        );

        try {
            OrderNotifier::announcement($id, $sendAt);
        } catch (\Throwable $exception) {
            // Nothing would ever send it: do not leave it listed as waiting.
            Announcement::cancel($id);

            throw $exception;
        }

        return redirect()->route('announcements.index')->with('success', $scheduled
            ? __('Your announcement is scheduled for :when.', ['when' => $sendAt->format('M j, Y g:i A')])
            : __('Your announcement is being sent.'));
    }

    // Cancel one that is still waiting. One already sent cannot be taken back.
    public function destroy($id)
    {
        abort_unless(Announcement::findById((int) $id), 404);

        if (! Announcement::cancel((int) $id)) {
            $message = __('This announcement was already sent.');

            return redirect()->route('announcements.index')->withErrors(['announcement' => $message])->with('error', $message);
        }

        return redirect()->route('announcements.index')->with('success', __('Scheduled announcement cancelled.'));
    }

    // Every role as id + name, for the picker and the history.
    protected static function roleOptions(): array
    {
        return Role::getAll()->map(fn (object $role) => ['id' => (int) $role->id, 'name' => $role->name])->values()->all();
    }
}
