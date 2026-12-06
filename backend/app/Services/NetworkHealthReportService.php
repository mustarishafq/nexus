<?php

namespace App\Services;

use App\Models\Department;
use App\Models\NetworkHealthAlert;
use App\Models\NetworkHealthLog;
use App\Models\User;
use App\Support\PermissionCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Read-only staff network speed tests and alerts for the MCP tools, with the
 * network page's rules: network.view_all sees everyone, network.view sees
 * only their own tests. IP addresses are never returned.
 */
class NetworkHealthReportService
{
    public const MAX_RANGE_DAYS = 92;

    public function canViewAll(User $viewer): bool
    {
        return PermissionService::can($viewer, PermissionCatalog::NETWORK_VIEW_ALL);
    }

    public function canAccess(User $viewer): bool
    {
        return $this->canViewAll($viewer) || PermissionService::can($viewer, PermissionCatalog::NETWORK_VIEW);
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function resolveRange(?string $from, ?string $to): array
    {
        $tz = (string) config('app.timezone');
        $today = CarbonImmutable::now($tz)->startOfDay();

        try {
            $end = $to ? CarbonImmutable::parse($to, $tz)->startOfDay() : $today;
            $start = $from ? CarbonImmutable::parse($from, $tz)->startOfDay() : $end->subDays(6);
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
    public function report(
        User $viewer,
        CarbonImmutable $start,
        CarbonImmutable $end,
        ?User $person = null,
        ?Department $department = null,
    ): array {
        if (! $this->canAccess($viewer)) {
            throw new InvalidArgumentException('You do not have access to the network health page.');
        }

        $viewAll = $this->canViewAll($viewer);

        if (! $viewAll && $person && $person->id !== $viewer->id) {
            throw new InvalidArgumentException('You can only view your own network tests.');
        }

        $scope = function (Builder $query) use ($viewAll, $viewer, $person, $department): Builder {
            if (! $viewAll) {
                return $query->where('user_id', $viewer->id);
            }

            if ($person) {
                $query->where('user_id', $person->id);
            }

            if ($department) {
                $query->whereHas('user', fn ($q) => $q->where('department_id', $department->id));
            }

            return $query;
        };

        $logs = $scope(NetworkHealthLog::query()->whereBetween('tested_at', [$start, $end->endOfDay()]));
        $tz = (string) config('app.timezone');

        $summary = (clone $logs)
            ->selectRaw('COUNT(*) as tests')
            ->selectRaw('COUNT(DISTINCT user_id) as users')
            ->selectRaw('AVG(latency_ms) as latency')
            ->selectRaw('AVG(download_mbps) as download')
            ->selectRaw('AVG(upload_mbps) as upload')
            ->first();

        $dayExpr = DB::connection()->getDriverName() === 'sqlite' ? 'date(tested_at)' : 'DATE(tested_at)';
        $daily = (clone $logs)
            ->selectRaw("{$dayExpr} as day")
            ->selectRaw('COUNT(*) as tests')
            ->selectRaw('AVG(latency_ms) as latency')
            ->selectRaw('AVG(download_mbps) as download')
            ->selectRaw('AVG(upload_mbps) as upload')
            ->groupBy('day')
            ->orderBy('day')
            ->get()
            ->map(fn ($row) => [
                'date' => (string) $row->day,
                'tests' => (int) $row->tests,
                'avg_latency_ms' => $this->round($row->latency, 1),
                'avg_download_mbps' => $this->round($row->download, 2),
                'avg_upload_mbps' => $this->round($row->upload, 2),
            ])
            ->all();

        $payload = [
            'scope' => $viewAll ? 'all' : 'self',
            'date_from' => $start->toDateString(),
            'date_to' => $end->toDateString(),
            'timezone' => $tz,
            'person' => $person?->displayName(),
            'department' => $department?->name,
            'summary' => [
                'tests' => (int) ($summary->tests ?? 0),
                'users_tested' => (int) ($summary->users ?? 0),
                'avg_latency_ms' => $this->round($summary->latency ?? null, 1),
                'avg_download_mbps' => $this->round($summary->download ?? null, 2),
                'avg_upload_mbps' => $this->round($summary->upload ?? null, 2),
            ],
            'daily' => $daily,
        ];

        if ($viewAll && ! $person) {
            $payload['slowest_latency'] = $this->rankUsers(clone $logs, 'latency_ms', 'desc', 'avg_latency_ms', 1);
            $payload['lowest_download'] = $this->rankUsers(clone $logs, 'download_mbps', 'asc', 'avg_download_mbps', 2);
            $payload['by_device'] = (clone $logs)
                ->select('operating_system', 'browser')
                ->selectRaw('COUNT(*) as tests')
                ->selectRaw('AVG(latency_ms) as latency')
                ->selectRaw('AVG(download_mbps) as download')
                ->groupBy('operating_system', 'browser')
                ->orderByDesc('tests')
                ->limit(10)
                ->get()
                ->map(fn ($row) => [
                    'operating_system' => $row->operating_system,
                    'browser' => $row->browser,
                    'tests' => (int) $row->tests,
                    'avg_latency_ms' => $this->round($row->latency, 1),
                    'avg_download_mbps' => $this->round($row->download, 2),
                ])
                ->all();
        }

        $payload['active_alerts'] = $scope(NetworkHealthAlert::query())
            ->with('user:id,name,full_name')
            ->where('status', 'active')
            ->orderByDesc('created_at')
            ->limit(50)
            ->get()
            ->map(fn (NetworkHealthAlert $alert) => [
                'id' => $alert->id,
                'user' => $alert->user?->displayName(),
                'type' => $alert->alert_type,
                'value' => $alert->metric_value !== null ? (float) $alert->metric_value : null,
                'threshold' => $alert->threshold_value !== null ? (float) $alert->threshold_value : null,
                'raised_at' => $alert->created_at?->copy()->timezone($tz)->toIso8601String(),
            ])
            ->all();

        $payload['latest_tests'] = (clone $logs)
            ->with('user:id,name,full_name')
            ->orderByDesc('tested_at')
            ->limit(20)
            ->get()
            ->map(fn (NetworkHealthLog $log) => [
                'user' => $log->user?->displayName(),
                'tested_at' => $log->tested_at?->copy()->timezone($tz)->toIso8601String(),
                'latency_ms' => $log->latency_ms,
                'download_mbps' => $log->download_mbps !== null ? (float) $log->download_mbps : null,
                'upload_mbps' => $log->upload_mbps !== null ? (float) $log->upload_mbps : null,
                'device_type' => $log->device_type,
                'operating_system' => $log->operating_system,
                'browser' => $log->browser,
            ])
            ->all();

        return $payload;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function rankUsers(Builder $logs, string $column, string $direction, string $key, int $precision): array
    {
        $rows = $logs
            ->select('user_id')
            ->selectRaw("AVG({$column}) as metric")
            ->selectRaw('COUNT(*) as tests')
            ->whereNotNull($column)
            ->groupBy('user_id')
            ->orderBy('metric', $direction)
            ->limit(10)
            ->get();

        $users = User::query()->whereIn('id', $rows->pluck('user_id'))->get(['id', 'name', 'full_name'])->keyBy('id');

        return $rows->map(fn ($row) => [
            'user' => $users->get($row->user_id)?->displayName(),
            $key => $this->round($row->metric, $precision),
            'tests' => (int) $row->tests,
        ])->values()->all();
    }

    private function round(mixed $value, int $precision): ?float
    {
        return $value === null ? null : round((float) $value, $precision);
    }
}
