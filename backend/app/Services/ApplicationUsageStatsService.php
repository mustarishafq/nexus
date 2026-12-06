<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Application;
use App\Models\User;
use App\Support\ApplicationEligibleUsers;
use App\Support\PermissionCatalog;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Weekly and monthly active users (WAU/MAU) of the Nexus applications,
 * counted from SSO launches and views in the activity log.
 */
class ApplicationUsageStatsService
{
    /**
     * Applications whose usage this user may see: every application for
     * managers, otherwise the ones they created.
     *
     * @return Collection<int, Application>
     */
    public function visibleApplications(User $user): Collection
    {
        $query = Application::query()->orderBy('sort_order');

        if (! PermissionService::can($user, PermissionCatalog::APPLICATIONS_MANAGE)) {
            $query->where('created_by_user_id', $user->id);
        }

        return $query->get();
    }

    /**
     * Usage across all the given applications, or for one of them.
     *
     * @param  Collection<int, Application>  $applications
     * @return array<string, mixed>
     */
    public function build(Collection $applications, ?Application $application = null): array
    {
        $weekStart = now()->subDays(7);
        $monthStart = now()->subDays(30);

        if ($application) {
            return $this->buildUsageStatsPayload(
                $applications,
                [$application->slug],
                ApplicationEligibleUsers::forApplication($application),
                $weekStart,
                $monthStart,
                'application',
                [
                    'application_id' => $application->id,
                    'slug' => $application->slug,
                    'name' => $application->name,
                ],
            );
        }

        return $this->buildUsageStatsPayload(
            $applications,
            $applications->pluck('slug')->all(),
            ApplicationEligibleUsers::forApplications($applications),
            $weekStart,
            $monthStart,
            'overall',
            null,
        );
    }

    /**
     * @param  array<int, string>  $slugs
     * @param  array<string, mixed>|null  $application
     */
    private function buildUsageStatsPayload(
        Collection $applications,
        array $slugs,
        Collection $eligibleUsers,
        Carbon $weekStart,
        Carbon $monthStart,
        string $scope,
        ?array $application,
    ): array {
        $wauUsers = $this->activeUsersForSlugs($slugs, $weekStart);
        $mauUsers = $this->activeUsersForSlugs($slugs, $monthStart);
        $inactiveWauUsers = $this->inactiveUsersForSlugs($slugs, $eligibleUsers, $wauUsers);
        $inactiveMauUsers = $this->inactiveUsersForSlugs($slugs, $eligibleUsers, $mauUsers);

        $payload = [
            'scope' => $scope,
            'application' => $application,
            'applications_tracked' => $applications->count(),
            'wau' => count($wauUsers),
            'mau' => count($mauUsers),
            'wau_inactive' => count($inactiveWauUsers),
            'mau_inactive' => count($inactiveMauUsers),
            'eligible_users' => $eligibleUsers->count(),
            'users' => [
                'wau' => $wauUsers,
                'mau' => $mauUsers,
                'inactive_wau' => $inactiveWauUsers,
                'inactive_mau' => $inactiveMauUsers,
            ],
            'period' => [
                'wau_days' => 7,
                'mau_days' => 30,
            ],
            'trend' => [
                'days' => 30,
                'daily' => $this->dailyTrendForSlugs($slugs, 30),
            ],
        ];

        if ($scope === 'overall') {
            $payload['applications'] = $applications->map(fn (Application $app) => [
                'application_id' => $app->id,
                'slug' => $app->slug,
                'name' => $app->name,
            ])->values();
            $payload['by_application'] = $this->applicationBreakdown(
                $applications,
                $weekStart,
                $monthStart,
            );
        }

        return $payload;
    }

    /**
     * @param  array<int, string>  $slugs
     * @return array<int, array{date: string, active_users: int, launches: int}>
     */
    private function dailyTrendForSlugs(array $slugs, int $days = 30): array
    {
        if ($slugs === []) {
            return [];
        }

        $start = now()->subDays($days - 1)->startOfDay();

        $rows = ActivityLog::query()
            ->selectRaw('date(created_at) as day')
            ->selectRaw('COUNT(DISTINCT user_id) as active_users')
            ->selectRaw('COUNT(*) as launches')
            ->whereIn('system_id', $slugs)
            ->whereIn('action', ['login', 'view'])
            ->whereNotNull('user_id')
            ->where('created_at', '>=', $start)
            ->groupBy('day')
            ->orderBy('day')
            ->get()
            ->keyBy(fn ($row) => Carbon::parse($row->day)->toDateString());

        $daily = [];

        for ($i = 0; $i < $days; $i++) {
            $dayKey = $start->copy()->addDays($i)->toDateString();
            $row = $rows->get($dayKey);

            $daily[] = [
                'date' => $dayKey,
                'active_users' => $row ? (int) $row->active_users : 0,
                'launches' => $row ? (int) $row->launches : 0,
            ];
        }

        return $daily;
    }

    /**
     * @return array<int, array{application_id: int, name: string, wau: int, mau: int}>
     */
    private function applicationBreakdown(
        Collection $applications,
        Carbon $weekStart,
        Carbon $monthStart,
    ): array {
        $slugs = $applications->pluck('slug')->all();

        if ($slugs === []) {
            return [];
        }

        $wauCounts = $this->distinctActiveUsersBySlug($slugs, $weekStart);
        $mauCounts = $this->distinctActiveUsersBySlug($slugs, $monthStart);

        return $applications
            ->map(fn (Application $app) => [
                'application_id' => $app->id,
                'name' => $app->name,
                'wau' => (int) ($wauCounts[$app->slug] ?? 0),
                'mau' => (int) ($mauCounts[$app->slug] ?? 0),
            ])
            ->sortByDesc('wau')
            ->values()
            ->all();
    }

    /**
     * @param  array<int, string>  $slugs
     * @return array<string, int>
     */
    private function distinctActiveUsersBySlug(array $slugs, Carbon $since): array
    {
        return ActivityLog::query()
            ->select('system_id')
            ->selectRaw('COUNT(DISTINCT user_id) as active_users')
            ->whereIn('system_id', $slugs)
            ->whereIn('action', ['login', 'view'])
            ->whereNotNull('user_id')
            ->where('created_at', '>=', $since)
            ->groupBy('system_id')
            ->pluck('active_users', 'system_id')
            ->map(fn ($count) => (int) $count)
            ->all();
    }

    /**
     * @param  array<int, string>  $slugs
     * @return array<int, array<string, mixed>>
     */
    private function activeUsersForSlugs(array $slugs, Carbon $since): array
    {
        if ($slugs === []) {
            return [];
        }

        $rows = ActivityLog::query()
            ->select('user_id')
            ->selectRaw('MAX(user_name) as user_name')
            ->selectRaw('MAX(created_at) as last_active_at')
            ->selectRaw('MIN(created_at) as first_active_at')
            ->selectRaw('COUNT(*) as launch_count')
            ->selectRaw('COUNT(DISTINCT system_id) as apps_used')
            ->whereIn('system_id', $slugs)
            ->whereIn('action', ['login', 'view'])
            ->whereNotNull('user_id')
            ->where('created_at', '>=', $since)
            ->groupBy('user_id')
            ->orderByDesc('launch_count')
            ->get();

        $userIds = $rows->pluck('user_id')
            ->filter(fn ($id) => is_numeric($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $users = User::query()
            ->whereIn('id', $userIds)
            ->get(['id', 'full_name', 'name', 'email', 'profile_picture'])
            ->keyBy('id');

        return $rows->map(function ($row) use ($users) {
            $profile = $users->get((int) $row->user_id);

            return [
                'user_id' => $row->user_id,
                'full_name' => $profile?->full_name ?: $profile?->name ?: $row->user_name,
                'email' => $profile?->email,
                'profile_picture' => $profile?->profile_picture,
                'last_active_at' => Carbon::parse($row->last_active_at)->toISOString(),
                'first_active_at' => Carbon::parse($row->first_active_at)->toISOString(),
                'launch_count' => (int) $row->launch_count,
                'apps_used' => (int) $row->apps_used,
            ];
        })->values()->all();
    }

    /**
     * @param  array<int, string>  $slugs
     * @param  array<int, array<string, mixed>>  $activeUsers
     * @return array<int, array<string, mixed>>
     */
    private function inactiveUsersForSlugs(array $slugs, Collection $eligibleUsers, array $activeUsers): array
    {
        if ($slugs === [] || $eligibleUsers->isEmpty()) {
            return [];
        }

        $activeIds = collect($activeUsers)
            ->pluck('user_id')
            ->map(fn ($id) => (string) $id)
            ->flip();

        $inactiveUsers = $eligibleUsers->filter(
            fn (User $user) => ! $activeIds->has((string) $user->id)
        );

        if ($inactiveUsers->isEmpty()) {
            return [];
        }

        $inactiveIds = $inactiveUsers
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->values()
            ->all();

        $historical = ActivityLog::query()
            ->select('user_id')
            ->selectRaw('MAX(created_at) as last_active_at')
            ->selectRaw('MIN(created_at) as first_active_at')
            ->selectRaw('COUNT(*) as total_launch_count')
            ->whereIn('system_id', $slugs)
            ->whereIn('action', ['login', 'view'])
            ->whereNotNull('user_id')
            ->whereIn('user_id', $inactiveIds)
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        return $inactiveUsers
            ->map(function (User $user) use ($historical) {
                $history = $historical->get((string) $user->id);

                return [
                    'user_id' => (string) $user->id,
                    'full_name' => $user->full_name ?: $user->name,
                    'email' => $user->email,
                    'profile_picture' => $user->profile_picture,
                    'launch_count' => 0,
                    'never_launched' => $history === null,
                    'last_active_at' => $history
                        ? Carbon::parse($history->last_active_at)->toISOString()
                        : null,
                    'first_active_at' => $history
                        ? Carbon::parse($history->first_active_at)->toISOString()
                        : null,
                    'total_launch_count' => $history ? (int) $history->total_launch_count : 0,
                ];
            })
            ->sort(function (array $a, array $b) {
                if ($a['never_launched'] !== $b['never_launched']) {
                    return $a['never_launched'] ? -1 : 1;
                }

                if (! $a['never_launched'] && ! $b['never_launched']) {
                    $dateCompare = strcmp($a['last_active_at'] ?? '', $b['last_active_at'] ?? '');
                    if ($dateCompare !== 0) {
                        return $dateCompare;
                    }
                }

                if ($a['total_launch_count'] !== $b['total_launch_count']) {
                    return $a['total_launch_count'] <=> $b['total_launch_count'];
                }

                return strcasecmp($a['full_name'] ?? '', $b['full_name'] ?? '');
            })
            ->values()
            ->all();
    }
}
