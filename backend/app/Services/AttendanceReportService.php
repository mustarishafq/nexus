<?php

namespace App\Services;

use App\Models\AttendanceRecord;
use App\Models\Department;
use App\Models\DepartmentAttendanceSetting;
use App\Models\User;
use App\Support\AttendanceClockRulesSettings;
use App\Support\AttendanceShiftResolver;
use App\Support\PermissionCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Read-only attendance reports for the MCP tools: who clocked in, who was
 * late or left early, and who has not clocked in. Users with
 * attendance.view_all see everyone; other users see only themselves.
 */
class AttendanceReportService
{
    public const MAX_RANGE_DAYS = 31;

    public function __construct(private ResourceTimeOffClient $timeOff) {}

    public function canViewAll(User $viewer): bool
    {
        return PermissionService::can($viewer, PermissionCatalog::ATTENDANCE_VIEW_ALL);
    }

    public function timezone(): string
    {
        return (string) config('app.timezone');
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function resolveRange(?string $from, ?string $to): array
    {
        $tz = $this->timezone();
        $today = CarbonImmutable::now($tz)->startOfDay();

        try {
            $start = $from ? CarbonImmutable::parse($from, $tz)->startOfDay() : $today;
            $end = $to ? CarbonImmutable::parse($to, $tz)->startOfDay() : ($from ? $start : $today);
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

    public function findDepartment(string $value): Department
    {
        $value = trim($value);

        $department = ctype_digit($value)
            ? Department::query()->find((int) $value)
            : Department::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($value)])->first();

        if (! $department) {
            $names = Department::query()->orderBy('name')->pluck('name')->implode(', ');

            throw new InvalidArgumentException("Department \"{$value}\" was not found. Departments: {$names}.");
        }

        return $department;
    }

    public function findUser(string $value): User
    {
        $value = trim($value);

        $query = User::query()->where('is_approved', true);

        $user = ctype_digit($value)
            ? (clone $query)->find((int) $value)
            : ((clone $query)->whereRaw('LOWER(email) = ?', [mb_strtolower($value)])->first()
                ?? (clone $query)->where(function ($q) use ($value) {
                    $q->whereRaw('LOWER(full_name) = ?', [mb_strtolower($value)])
                        ->orWhereRaw('LOWER(name) = ?', [mb_strtolower($value)]);
                })->first());

        if (! $user) {
            throw new InvalidArgumentException("User \"{$value}\" was not found. Use a user id, email or full name.");
        }

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(
        User $viewer,
        CarbonImmutable $start,
        CarbonImmutable $end,
        ?Department $department = null,
    ): array {
        $tz = $this->timezone();
        $today = CarbonImmutable::now($tz)->startOfDay();
        $settings = $this->enabledSettings();
        $users = $this->usersInScope($viewer, $settings, $department);

        $records = AttendanceRecord::query()
            ->whereIn('user_id', $users->pluck('id'))
            ->whereBetween('captured_at', [$start, $end->endOfDay()])
            ->orderBy('captured_at')
            ->get()
            ->groupBy('user_id');

        $dates = [];
        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            $dates[] = $day;
        }

        $onLeave = [];
        foreach ($dates as $day) {
            if ($day->lte($today)) {
                $onLeave[$day->toDateString()] = $this->timeOff->onLeaveNexusUserIds(
                    $day->toDateString(),
                    $users->pluck('id')->map(fn ($id) => (string) $id)->all(),
                );
            }
        }

        $singleDay = count($dates) === 1;
        $people = [];

        foreach ($users as $user) {
            $setting = $settings->get($user->department_id);
            $shifts = $setting ? AttendanceShiftResolver::shiftsForUser($user, $setting) : [];
            $userRecords = $records->get($user->id, collect());
            $byDate = $userRecords->groupBy(
                fn (AttendanceRecord $record) => $record->captured_at->copy()->timezone($tz)->toDateString()
            );

            $clockIns = $userRecords->where('type', 'clock_in');
            $lateIns = $clockIns->filter(fn (AttendanceRecord $r) => ! empty($r->metadata['policy']['is_late']));
            $earlyOuts = $userRecords
                ->where('type', 'clock_out')
                ->filter(fn (AttendanceRecord $r) => ! empty($r->metadata['policy']['is_early_leave']));

            $scheduled = [];
            $present = [];
            $leave = [];
            $missing = [];

            foreach ($dates as $day) {
                $key = $day->toDateString();
                $hasClockIn = $byDate->get($key, collect())->contains('type', 'clock_in');

                if ($hasClockIn) {
                    $present[] = $key;
                }

                if ($day->gt($today) || ! $this->hasShiftOn($shifts, $day)) {
                    continue;
                }

                $scheduled[] = $key;

                if (isset($onLeave[$key][(string) $user->id])) {
                    $leave[] = $key;
                } elseif (! $hasClockIn) {
                    $missing[] = $key;
                }
            }

            $person = [
                'user_id' => $user->id,
                'name' => $user->full_name ?: $user->name,
                'email' => $user->email,
                'department' => $user->department?->name,
                'scheduled_days' => count($scheduled),
                'days_present' => count($present),
                'days_on_leave' => count($leave),
                'days_without_clock_in' => count($missing),
                'late_count' => $lateIns->count(),
                'late_minutes_total' => (int) $lateIns->sum(fn (AttendanceRecord $r) => (int) ($r->metadata['policy']['late_minutes'] ?? 0)),
                'early_leave_count' => $earlyOuts->count(),
            ];

            if ($singleDay) {
                $firstIn = $clockIns->first();
                $lastOut = $userRecords->where('type', 'clock_out')->last();
                $person['status'] = match (true) {
                    $leave !== [] => 'on_leave',
                    $firstIn !== null && $lateIns->isNotEmpty() => 'late',
                    $firstIn !== null => 'present',
                    $scheduled !== [] => 'not_clocked_in',
                    default => 'not_scheduled',
                };
                $person['shift_start'] = $this->shiftStartOn($shifts, $dates[0]);
                $person['clock_in_at'] = $firstIn?->captured_at->copy()->timezone($tz)->toIso8601String();
                $person['clock_out_at'] = $lastOut?->captured_at->copy()->timezone($tz)->toIso8601String();
                $person['late_minutes'] = (int) ($firstIn?->metadata['policy']['late_minutes'] ?? 0);
                $person['late_reason'] = $firstIn?->metadata['policy']['late_clock_in_reason'] ?? null;
                $person['early_leave_reason'] = $earlyOuts->first()?->metadata['policy']['early_clock_out_reason'] ?? null;
            } else {
                $person['dates_without_clock_in'] = $missing;
                $person['dates_on_leave'] = $leave;
            }

            $people[] = $person;
        }

        $people = collect($people);

        $payload = [
            'date_from' => $start->toDateString(),
            'date_to' => $end->toDateString(),
            'timezone' => $tz,
            'scope' => $this->canViewAll($viewer) ? 'all' : 'self',
            'department' => $department?->name,
            'leave_note' => 'Leave comes from Nexus Insan time-offs; if Insan cannot be reached, nobody is shown as on leave.',
            'totals' => [
                'employees' => $people->count(),
                'late_clock_ins' => $people->sum('late_count'),
                'early_leaves' => $people->sum('early_leave_count'),
                'days_without_clock_in' => $people->sum('days_without_clock_in'),
            ],
        ];

        if ($singleDay) {
            $payload['totals'] += [
                'present' => $people->whereIn('status', ['present', 'late'])->count(),
                'late' => $people->where('status', 'late')->count(),
                'on_leave' => $people->where('status', 'on_leave')->count(),
                'not_clocked_in' => $people->where('status', 'not_clocked_in')->count(),
                'not_scheduled' => $people->where('status', 'not_scheduled')->count(),
            ];
            $payload['people'] = $people
                ->sortBy(fn (array $p) => [array_search($p['status'], ['not_clocked_in', 'late', 'on_leave', 'present', 'not_scheduled'], true), $p['name']])
                ->values()
                ->all();
        } else {
            $payload['people'] = $people
                ->sortBy([['days_without_clock_in', 'desc'], ['late_count', 'desc'], ['name', 'asc']])
                ->values()
                ->all();
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    public function records(
        User $viewer,
        CarbonImmutable $start,
        CarbonImmutable $end,
        ?User $person = null,
        ?Department $department = null,
        ?string $type = null,
        int $limit = 50,
        int $offset = 0,
    ): array {
        $tz = $this->timezone();

        $query = AttendanceRecord::query()
            ->with('user:id,full_name,name,email,department_id', 'user.department:id,name')
            ->whereBetween('captured_at', [$start, $end->endOfDay()])
            ->orderByDesc('captured_at');

        if (! $this->canViewAll($viewer)) {
            $query->where('user_id', $viewer->id);
        } elseif ($person) {
            $query->where('user_id', $person->id);
        }

        if ($department) {
            $query->whereHas('user', fn ($q) => $q->where('department_id', $department->id));
        }

        if ($type) {
            $query->where('type', $type);
        }

        $total = (clone $query)->count();
        $rows = $query->offset($offset)->limit($limit)->get();

        return [
            'date_from' => $start->toDateString(),
            'date_to' => $end->toDateString(),
            'timezone' => $tz,
            'scope' => $this->canViewAll($viewer) ? 'all' : 'self',
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'has_more' => $offset + $rows->count() < $total,
            'records' => $rows->map(function (AttendanceRecord $record) use ($tz) {
                $policy = $record->metadata['policy'] ?? [];

                return [
                    'id' => $record->id,
                    'user' => [
                        'id' => $record->user?->id,
                        'name' => $record->user?->full_name ?: $record->user?->name,
                        'email' => $record->user?->email,
                        'department' => $record->user?->department?->name,
                    ],
                    'type' => $record->type,
                    'captured_at' => $record->captured_at->copy()->timezone($tz)->toIso8601String(),
                    'location_label' => $record->location_label,
                    'source' => $record->source ?: 'brain',
                    'shift_name' => $policy['shift_name'] ?? null,
                    'is_late' => (bool) ($policy['is_late'] ?? false),
                    'late_minutes' => (int) ($policy['late_minutes'] ?? 0),
                    'late_reason' => $policy['late_clock_in_reason'] ?? null,
                    'is_early_leave' => (bool) ($policy['is_early_leave'] ?? false),
                    'early_leave_minutes' => (int) ($policy['early_leave_minutes'] ?? 0),
                    'early_leave_reason' => $policy['early_clock_out_reason'] ?? null,
                    'insan_sync_status' => $record->metadata['insan_sync']['status'] ?? null,
                ];
            })->values()->all(),
        ];
    }

    /**
     * @return Collection<int, DepartmentAttendanceSetting>
     */
    private function enabledSettings(): Collection
    {
        return DepartmentAttendanceSetting::query()
            ->where('enabled', true)
            ->get()
            ->map(fn (DepartmentAttendanceSetting $setting) => AttendanceClockRulesSettings::applyTo($setting))
            ->filter()
            ->keyBy('department_id');
    }

    /**
     * @param  Collection<int, DepartmentAttendanceSetting>  $settings
     * @return Collection<int, User>
     */
    private function usersInScope(User $viewer, Collection $settings, ?Department $department): Collection
    {
        if (! $this->canViewAll($viewer)) {
            return User::query()->with('department:id,name')->whereKey($viewer->id)->get();
        }

        return User::query()
            ->with('department:id,name')
            ->where('is_approved', true)
            ->whereIn('department_id', $department ? [$department->id] : $settings->keys())
            ->orderBy('full_name')
            ->get();
    }

    /**
     * @param  list<array<string, mixed>>  $shifts
     */
    private function hasShiftOn(array $shifts, CarbonImmutable $day): bool
    {
        return $this->shiftStartOn($shifts, $day) !== null;
    }

    /**
     * @param  list<array<string, mixed>>  $shifts
     */
    private function shiftStartOn(array $shifts, CarbonImmutable $day): ?string
    {
        $starts = collect($shifts)
            ->filter(function (array $shift) use ($day) {
                $days = array_map('intval', $shift['days_of_week'] ?? []);

                return $days === [] || in_array($day->isoWeekday(), $days, true);
            })
            ->map(fn (array $shift) => (string) ($shift['start_time'] ?? ''))
            ->filter()
            ->sort()
            ->values();

        return $starts->first();
    }
}
