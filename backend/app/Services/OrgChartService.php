<?php

namespace App\Services;

use App\Models\User;
use App\Support\UserProfileSerializer;
use Illuminate\Support\Collection;

/**
 * Reporting lines (manager -> direct reports) of approved users, for the
 * whole company or one department with the managers above it.
 */
class OrgChartService
{
    /**
     * @return array<int, array{user: array<string, mixed>, reports: array<int, mixed>}>
     */
    public function tree(?int $departmentId = null, ?callable $node = null): array
    {
        $node ??= fn (User $user) => UserProfileSerializer::orgChartNode($user);
        $users = $this->onlyReportingLines($this->users($departmentId));

        $nodesById = $users->keyBy('id');
        $childrenByManager = [];

        foreach ($users as $user) {
            $managerId = $user->manager_id;
            if ($managerId !== null && ! $nodesById->has($managerId)) {
                $managerId = null;
            }

            $childrenByManager[$managerId ?? 0][] = $user->id;
        }

        $buildBranch = function (?int $managerKey) use (&$buildBranch, $childrenByManager, $nodesById, $node): array {
            return collect($childrenByManager[$managerKey ?? 0] ?? [])
                ->map(function (int $userId) use (&$buildBranch, $nodesById, $node) {
                    $user = $nodesById->get($userId);

                    return $user ? [
                        'user' => $node($user),
                        'reports' => $buildBranch($user->id),
                    ] : null;
                })
                ->filter()
                ->values()
                ->all();
        };

        return $buildBranch(null);
    }

    /**
     * @return Collection<int, User>
     */
    public function users(?int $departmentId)
    {
        if ($departmentId === null) {
            return User::query()
                ->with('department')
                ->where('is_approved', true)
                ->orderBy('full_name')
                ->limit(500)
                ->get();
        }

        $seedIds = User::query()
            ->where('is_approved', true)
            ->where('department_id', $departmentId)
            ->pluck('id');

        if ($seedIds->isEmpty()) {
            return collect();
        }

        $relatedIds = $seedIds->unique()->values();

        $seedUsers = User::query()
            ->whereIn('id', $seedIds)
            ->get(['id', 'department_id', 'manager_id']);

        $managerIds = $seedUsers->pluck('manager_id')->filter()->unique()->values();
        $managersById = $managerIds->isEmpty()
            ? collect()
            : User::query()
                ->whereIn('id', $managerIds)
                ->where('is_approved', true)
                ->get(['id', 'department_id', 'manager_id'])
                ->keyBy('id');

        foreach ($seedUsers as $seedUser) {
            $current = $seedUser;

            while ($current->manager_id) {
                if ($relatedIds->contains($current->manager_id)) {
                    break;
                }

                $manager = $managersById->get($current->manager_id);

                if (! $manager) {
                    $manager = User::query()
                        ->where('id', $current->manager_id)
                        ->where('is_approved', true)
                        ->first(['id', 'department_id', 'manager_id']);

                    if ($manager) {
                        $managersById->put($manager->id, $manager);
                    }
                }

                if (! $manager) {
                    break;
                }

                $relatedIds->push($manager->id);

                if ($manager->department_id === $departmentId) {
                    $current = $manager;

                    continue;
                }

                break;
            }
        }

        $relatedIds = $relatedIds->unique()->values();

        $frontier = $seedIds;
        while ($frontier->isNotEmpty()) {
            $reportIds = User::query()
                ->where('is_approved', true)
                ->whereIn('manager_id', $frontier)
                ->pluck('id')
                ->unique()
                ->filter(fn (int $id) => ! $relatedIds->contains($id))
                ->values();

            if ($reportIds->isEmpty()) {
                break;
            }

            $relatedIds = $relatedIds->merge($reportIds)->unique()->values();
            $frontier = $reportIds;
        }

        return User::query()
            ->with('department')
            ->where('is_approved', true)
            ->whereIn('id', $relatedIds)
            ->orderBy('full_name')
            ->get();
    }

    /**
     * Keep only users that belong to a reporting line:
     * assigned to a manager, or leading at least one direct report.
     *
     * @param  Collection<int, User>  $users
     * @return Collection<int, User>
     */
    public function onlyReportingLines($users)
    {
        if ($users->isEmpty()) {
            return $users;
        }

        $userIds = $users->pluck('id');

        $leaderIds = User::query()
            ->where('is_approved', true)
            ->whereIn('manager_id', $userIds)
            ->pluck('manager_id')
            ->unique();

        return $users
            ->filter(fn (User $user) => $user->manager_id !== null || $leaderIds->contains($user->id))
            ->values();
    }
}
