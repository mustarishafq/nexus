<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Department;
use App\Models\User;
use App\Support\PermissionCatalog;
use App\Support\ProfileCompleteness;

/**
 * Read-only employee directory for the MCP tools. Every signed-in user sees
 * the work fields the directory shows; people.view_sensitive adds HR basics.
 * Identity numbers (IC, EPF, SOCSO, tax), health and family details are never
 * returned here.
 */
class EmployeeDirectoryService
{
    public const MAX_LIMIT = 100;

    public function __construct(private OrgChartService $orgChart) {}

    public function canViewSensitive(User $viewer): bool
    {
        return PermissionService::can($viewer, PermissionCatalog::PEOPLE_VIEW_SENSITIVE);
    }

    /**
     * @return array<string, mixed>
     */
    public function search(
        User $viewer,
        ?string $term = null,
        ?Department $department = null,
        ?Company $company = null,
        ?User $manager = null,
        int $limit = 50,
        int $offset = 0,
    ): array {
        $query = User::query()
            ->with(['department:id,name', 'company:id,name', 'manager:id,name,full_name,job_title'])
            ->where('is_approved', true);

        if ($term !== null && trim($term) !== '') {
            $query->matchingSearch($term);
        }

        if ($department) {
            $query->where('department_id', $department->id);
        }

        if ($company) {
            $query->where('company_id', $company->id);
        }

        if ($manager) {
            $query->where('manager_id', $manager->id);
        }

        $total = (clone $query)->count();
        $users = $query->orderBy('full_name')->orderBy('name')->offset($offset)->limit($limit)->get();
        $sensitive = $this->canViewSensitive($viewer);

        return [
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'has_more' => $offset + $users->count() < $total,
            'includes_hr_fields' => $sensitive,
            'employees' => $users->map(fn (User $user) => $this->employee($user, $sensitive))->values()->all(),
        ];
    }

    /**
     * One employee, with the managers above them and their direct reports.
     *
     * @return array<string, mixed>
     */
    public function profile(User $viewer, User $user): array
    {
        $user->loadMissing(['department:id,name', 'company:id,name', 'manager:id,name,full_name,job_title', 'userSkills']);
        $sensitive = $this->canViewSensitive($viewer);

        $payload = $this->employee($user, $sensitive);
        $payload['bio'] = $user->bio;
        $payload['ask_me_about'] = $user->ask_me_about;
        $payload['skills'] = $user->userSkills->pluck('name')->filter()->values()->all();

        if ($sensitive) {
            $payload['profile_completeness'] = ProfileCompleteness::forUser($user);
        }

        $chain = [];
        $seen = [$user->id => true];
        $current = $user;

        while ($current->manager_id && ! isset($seen[$current->manager_id]) && count($chain) < 15) {
            $manager = User::query()
                ->with('department:id,name')
                ->where('is_approved', true)
                ->find($current->manager_id);

            if (! $manager) {
                break;
            }

            $seen[$manager->id] = true;
            $chain[] = $this->brief($manager);
            $current = $manager;
        }

        $payload['management_chain'] = $chain;
        $payload['direct_reports'] = User::query()
            ->with('department:id,name')
            ->where('is_approved', true)
            ->where('manager_id', $user->id)
            ->orderBy('full_name')
            ->get()
            ->map(fn (User $report) => $this->brief($report))
            ->values()
            ->all();

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    public function orgChart(?Department $department = null): array
    {
        return [
            'department' => $department?->name,
            'note' => 'Only people in a reporting line (with a manager or with direct reports) appear.',
            'tree' => $this->orgChart->tree(
                $department?->id,
                fn (User $user) => $this->brief($user),
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function departments(): array
    {
        $approved = fn ($query) => $query->where('is_approved', true);

        return [
            'departments' => Department::query()
                ->withCount(['users as headcount' => $approved])
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Department $d) => ['id' => $d->id, 'name' => $d->name, 'headcount' => (int) $d->headcount])
                ->values()
                ->all(),
            'companies' => Company::query()
                ->withCount(['users as headcount' => $approved])
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Company $c) => ['id' => $c->id, 'name' => $c->name, 'headcount' => (int) $c->headcount])
                ->values()
                ->all(),
            'employees_without_department' => User::query()->where('is_approved', true)->whereNull('department_id')->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function employee(User $user, bool $sensitive): array
    {
        $payload = [
            'id' => $user->id,
            'name' => $user->displayName(),
            'email' => $user->email,
            'job_title' => $user->job_title,
            'level_position' => $user->level_position,
            'department' => $user->department?->name,
            'company' => $user->company?->name,
            'manager' => $user->manager ? [
                'id' => $user->manager->id,
                'name' => $user->manager->displayName(),
                'job_title' => $user->manager->job_title,
            ] : null,
            'location' => $user->location,
            'work_phone' => $user->work_phone,
            'joined_at' => $user->joined_at?->toDateString(),
            'last_login_at' => $user->last_login_at?->toIso8601String(),
        ];

        if ($user->personal_phone_visible || $sensitive) {
            $payload['personal_phone'] = $user->personal_phone;
        }

        if ($sensitive) {
            $payload += [
                'full_name' => $user->full_name,
                'employee_id' => $user->employee_id,
                'employment_type' => $user->employment_type,
                'gender' => $user->gender,
                'date_of_birth' => $user->date_of_birth?->toDateString(),
                'nationality' => $user->nationality,
                'marital_status' => $user->marital_status,
                'emergency_contact_name' => $user->emergency_contact_name,
                'emergency_contact_phone' => $user->emergency_contact_phone,
            ];
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function brief(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->displayName(),
            'job_title' => $user->job_title,
            'level_position' => $user->level_position,
            'department' => $user->department?->name,
        ];
    }
}
