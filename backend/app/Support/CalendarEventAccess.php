<?php

namespace App\Support;

use App\Models\CalendarEvent;
use App\Models\User;
use App\Services\PermissionService;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who may see or manage a calendar event. calendar.view_all sees every event
 * and calendar.manage manages every event; otherwise people see the events
 * they organise, are invited to or checked in to, and manage the ones they
 * organise.
 */
class CalendarEventAccess
{
    /**
     * @return Builder<CalendarEvent>
     */
    public static function visibleQuery(User $user): Builder
    {
        if (PermissionService::can($user, PermissionCatalog::CALENDAR_VIEW_ALL)) {
            return CalendarEvent::query();
        }

        $email = strtolower(trim((string) $user->email));
        $userId = $user->id;

        return CalendarEvent::query()->with('attendees')->where(function ($query) use ($email, $userId) {
            $query
                ->whereRaw('LOWER(created_by) = ?', [$email])
                ->orWhereHas('attendees', fn ($attendeeQuery) => $attendeeQuery->where('email', $email))
                ->orWhereHas('checkIns', function ($checkInQuery) use ($email, $userId) {
                    $checkInQuery->where(function ($inner) use ($email, $userId) {
                        $inner->where('user_id', $userId);

                        if ($email !== '') {
                            $inner->orWhere('email', $email);
                        }
                    });
                });
        });
    }

    public static function canView(User $user, CalendarEvent $calendarEvent): bool
    {
        if (PermissionService::can($user, PermissionCatalog::CALENDAR_VIEW_ALL)) {
            return true;
        }

        $email = strtolower(trim((string) $user->email));

        if ($email !== '' && strtolower(trim((string) $calendarEvent->created_by)) === $email) {
            return true;
        }

        $calendarEvent->loadMissing('attendees');
        $attendees = collect($calendarEvent->attendeeEmailList())
            ->map(fn ($value) => strtolower(trim((string) $value)))
            ->filter()
            ->all();

        if (in_array($email, $attendees, true)) {
            return true;
        }

        return $calendarEvent->checkIns()
            ->where(function ($query) use ($user, $email) {
                $query->where('user_id', $user->id);

                if ($email !== '') {
                    $query->orWhere('email', $email);
                }
            })
            ->exists();
    }

    public static function canManage(User $user, CalendarEvent $calendarEvent): bool
    {
        if (PermissionService::can($user, PermissionCatalog::CALENDAR_MANAGE)) {
            return true;
        }

        $email = strtolower(trim((string) $user->email));
        $ownerEmail = strtolower(trim((string) $calendarEvent->created_by));

        return $email !== '' && $ownerEmail !== '' && $email === $ownerEmail;
    }
}
