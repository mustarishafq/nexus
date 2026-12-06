<?php

namespace App\Services;

use App\Models\CalendarEvent;
use App\Models\CalendarEventAttendance;
use App\Models\User;
use App\Support\CalendarEventAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Read-only calendar events and event check-ins for the MCP tools, with the
 * calendar screen's visibility rules (CalendarEventAccess).
 */
class CalendarReportService
{
    public const MAX_RANGE_DAYS = 92;

    public const MAX_LIMIT = 100;

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function resolveRange(?string $from, ?string $to): array
    {
        $tz = (string) config('app.timezone');

        try {
            $start = $from ? CarbonImmutable::parse($from, $tz)->startOfDay() : CarbonImmutable::now($tz)->startOfDay();
            $end = $to ? CarbonImmutable::parse($to, $tz)->startOfDay() : $start->addDays(6);
        } catch (\Throwable) {
            throw new InvalidArgumentException('Dates must be in YYYY-MM-DD format.');
        }

        if ($end->lt($start)) {
            throw new InvalidArgumentException('date_to must be on or after date_from.');
        }

        if ($start->diffInDays($end) + 1 > self::MAX_RANGE_DAYS) {
            throw new InvalidArgumentException('The date range can be at most '.self::MAX_RANGE_DAYS.' days.');
        }

        return [$start, $end];
    }

    /**
     * @return array<string, mixed>
     */
    public function events(
        User $viewer,
        CarbonImmutable $start,
        CarbonImmutable $end,
        ?string $term = null,
        int $limit = 50,
        int $offset = 0,
    ): array {
        $query = CalendarEventAccess::visibleQuery($viewer)
            ->with('attendees')
            ->withCount('checkIns')
            ->where('end_at', '>=', $start)
            ->where('start_at', '<=', $end->endOfDay());

        $term = trim((string) $term);
        if ($term !== '') {
            $like = '%'.mb_strtolower($term).'%';
            $query->where(function ($q) use ($like) {
                $q->whereRaw('LOWER(title) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(description) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(location) LIKE ?', [$like]);
            });
        }

        $total = (clone $query)->count();
        $events = $query->orderBy('start_at')->orderBy('id')->offset($offset)->limit($limit)->get();

        $email = strtolower(trim((string) $viewer->email));
        $checkedIn = CalendarEventAttendance::query()
            ->whereIn('calendar_event_id', $events->pluck('id'))
            ->where(fn ($q) => $q->where('user_id', $viewer->id)->orWhereRaw('LOWER(email) = ?', [$email]))
            ->pluck('checked_in_at', 'calendar_event_id');

        return [
            'date_from' => $start->toDateString(),
            'date_to' => $end->toDateString(),
            'timezone' => (string) config('app.timezone'),
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'has_more' => $offset + $events->count() < $total,
            'events' => $events->map(function (CalendarEvent $event) use ($viewer, $checkedIn) {
                $canManage = CalendarEventAccess::canManage($viewer, $event);
                $invited = $event->attendeeEmailList();

                return array_merge($this->summary($event), [
                    'description' => Str::limit((string) $event->description, 1000),
                    'invited_count' => count($invited),
                    'invited' => array_slice($invited, 0, 50),
                    'check_in_enabled' => $event->check_in_token !== null,
                    'check_in_count' => $canManage ? (int) $event->check_ins_count : null,
                    'you_can_see_attendance' => $canManage,
                    'you_checked_in_at' => $checkedIn->has($event->id)
                        ? CarbonImmutable::parse($checkedIn->get($event->id))->toIso8601String()
                        : null,
                ]);
            })->values()->all(),
        ];
    }

    public function findEvent(User $viewer, int $eventId): CalendarEvent
    {
        $event = CalendarEvent::query()->with('attendees')->find($eventId);

        if (! $event || ! CalendarEventAccess::canView($viewer, $event)) {
            throw new InvalidArgumentException("Event {$eventId} was not found, or you cannot see it.");
        }

        return $event;
    }

    /**
     * Invited people against check-ins: who came, who was invited but did not
     * check in, and who checked in without an invitation.
     *
     * @return array<string, mixed>
     */
    public function attendance(User $viewer, CalendarEvent $event): array
    {
        if (! CalendarEventAccess::canManage($viewer, $event)) {
            throw new InvalidArgumentException('Only the organiser or someone who manages all calendar events can see who attended.');
        }

        $checkIns = $event->checkIns()
            ->with('user:id,name,full_name,email')
            ->orderBy('checked_in_at')
            ->get();

        $invited = collect($event->attendeeEmailList())
            ->map(fn ($e) => strtolower(trim((string) $e)))
            ->filter()
            ->unique()
            ->values();

        $checkedInEmails = $checkIns
            ->map(fn (CalendarEventAttendance $a) => strtolower(trim((string) ($a->user?->email ?: $a->email))))
            ->filter()
            ->unique();

        $names = User::query()
            ->whereIn(DB::raw('LOWER(email)'), $invited)
            ->get(['id', 'name', 'full_name', 'email'])
            ->keyBy(fn (User $u) => strtolower($u->email));

        $missing = $invited->reject(fn ($e) => $checkedInEmails->contains($e))->values();
        $walkIns = $checkedInEmails->reject(fn ($e) => $invited->contains($e))->values();

        return [
            'event' => $this->summary($event),
            'totals' => [
                'invited' => $invited->count(),
                'checked_in' => $checkIns->count(),
                'staff_checked_in' => $checkIns->whereNotNull('user_id')->count(),
                'public_checked_in' => $checkIns->whereNull('user_id')->count(),
                'invited_not_checked_in' => $missing->count(),
                'checked_in_without_invitation' => $walkIns->count(),
            ],
            'checked_in' => $checkIns->map(fn (CalendarEventAttendance $a) => [
                'name' => $a->user ? ($a->user->full_name ?: $a->user->name) : $a->display_name,
                'email' => $a->user?->email ?: $a->email,
                'is_staff' => $a->user_id !== null,
                'source' => $a->source,
                'checked_in_at' => $a->checked_in_at?->toIso8601String(),
                'form_answers' => is_array($a->form_answers) ? $a->form_answers : [],
            ])->values()->all(),
            'invited_not_checked_in' => $missing->map(fn ($e) => [
                'email' => $e,
                'name' => $names->has($e) ? ($names[$e]->full_name ?: $names[$e]->name) : null,
            ])->all(),
            'checked_in_without_invitation' => $walkIns->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(CalendarEvent $event): array
    {
        $tz = (string) config('app.timezone');

        return [
            'id' => $event->id,
            'title' => $event->title,
            'location' => $event->location,
            'start_at' => $event->start_at?->copy()->timezone($tz)->toIso8601String(),
            'end_at' => $event->end_at?->copy()->timezone($tz)->toIso8601String(),
            'is_all_day' => (bool) $event->is_all_day,
            'organizer' => $event->created_by,
            'recurring' => $event->series_id !== null,
            'recurrence_frequency' => $event->recurrence_frequency,
            'source_system' => $event->source_system_id,
        ];
    }
}
