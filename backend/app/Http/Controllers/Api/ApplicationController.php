<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\AppliesIndexQuery;
use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Application;
use App\Models\User;
use App\Services\ApplicationUsageStatsService;
use App\Services\PermissionService;
use App\Support\ApiTokenAuth;
use App\Support\ApplicationSsoCredentials;
use App\Support\CalendarEventMapping;
use App\Support\NotificationEventMapping;
use App\Support\PermissionCatalog;
use App\Support\SyncAssignmentRecords;
use App\Support\UserApplicationAccess;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

class ApplicationController extends Controller
{
    use AppliesIndexQuery;

    public function index(Request $request): JsonResponse
    {
        $user = ApiTokenAuth::userFromRequest($request);

        if (! $user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $query = $this->applyIndexQuery(
            $request,
            Application::query(),
            ['slug', 'status', 'is_enabled', 'auth_mode', 'visibility'],
            'sort_order'
        )->with(['creator', 'privateAccessEmails']);

        if ($user->role !== 'admin') {
            $allowedPublicSlugs = UserApplicationAccess::allowedPublicSlugs($user);

            $query->where(function ($systems) use ($user, $allowedPublicSlugs) {
                $systems->where(function ($publicSystems) use ($allowedPublicSlugs) {
                    $publicSystems->where('visibility', 'public');
                    if ($allowedPublicSlugs !== null) {
                        if (count($allowedPublicSlugs) === 0) {
                            $publicSystems->whereRaw('1 = 0');
                        } else {
                            $publicSystems->whereIn('slug', $allowedPublicSlugs);
                        }
                    }
                })->orWhere(function ($privateSystems) use ($user) {
                    $privateSystems
                        ->where('visibility', 'private')
                        ->where(function ($privateAccess) use ($user) {
                            $privateAccess
                                ->where('created_by_user_id', $user->id)
                                ->orWhereHas('privateAccessEmails', fn ($emailQuery) => $emailQuery->where('email', $user->email));
                        });
                });
            });
        }

        $items = $query->get();

        return response()->json($items);
    }

    public function store(Request $request): JsonResponse
    {
        $user = ApiTokenAuth::userFromRequest($request);

        if (! $user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', 'unique:applications,slug'],
            'description' => ['nullable', 'string'],
            'base_url' => ['nullable', 'string', 'max:2048'],
            'icon_url' => ['nullable', 'string', 'max:2048'],
            'status' => ['sometimes', Rule::in(['online', 'offline', 'maintenance', 'degraded'])],
            'environment' => ['sometimes', Rule::in(['production', 'staging', 'beta', 'alpha', 'development'])],
            'api_key' => ['nullable', 'string', 'max:255'],
            'mcp_catalog_path' => ['nullable', 'string', 'max:255'],
            'mcp_api_key' => ['nullable', 'string', 'max:255'],
            'mcp_auth_mode' => ['nullable', 'in:bearer,x-api-key'],
            'mcp_enabled' => ['sometimes', 'boolean'],
            'ai_enabled' => ['sometimes', 'boolean'],
            'auth_mode' => ['sometimes', Rule::in(['jwt', 'redirect'])],
            'open_mode' => ['sometimes', Rule::in(['embedded', 'new_tab', 'same_window'])],
            'visibility' => ['sometimes', Rule::in(['public', 'private'])],
            'private_allowed_user_emails' => ['nullable', 'array'],
            'private_allowed_user_emails.*' => ['email', 'max:255'],
            'is_enabled' => ['sometimes', 'boolean'],
            'last_heartbeat' => ['nullable', 'date'],
            'health_check_enabled' => ['sometimes', 'boolean'],
            'health_check_path' => ['nullable', 'string', 'max:255'],
            'health_check_mode' => ['nullable', 'in:json_ok,http_status'],
            'notification_config' => ['nullable', 'array'],
            'calendar_config' => ['nullable', 'array'],
            'color' => ['nullable', 'string', 'max:20'],
        ]);

        $validated['created_by_user_id'] = $user->id;
        if ($user->role !== 'admin') {
            $validated['visibility'] = 'private';
            $validated['auth_mode'] = 'redirect';
            $validated = Arr::except($validated, [
                'api_key',
                'mcp_catalog_path',
                'mcp_api_key',
                'mcp_auth_mode',
                'mcp_enabled',
                'ai_enabled',
                'health_check_enabled',
                'health_check_path',
                'health_check_mode',
                'notification_config',
                'calendar_config',
                'open_mode',
                'status',
                'environment',
            ]);
        }
        $privateEmails = $this->normalizePrivateEmails($validated['private_allowed_user_emails'] ?? null, $user->email);
        unset($validated['private_allowed_user_emails']);
        if (($validated['visibility'] ?? 'public') !== 'private') {
            $privateEmails = null;
        }

        $validated['sort_order'] = ((int) Application::query()->max('sort_order')) + 1;

        if (array_key_exists('notification_config', $validated)) {
            $validated['notification_config'] = NotificationEventMapping::normalizeForStorage($validated['notification_config']);
        }

        if (array_key_exists('calendar_config', $validated)) {
            $validated['calendar_config'] = CalendarEventMapping::normalizeForStorage($validated['calendar_config']);
        }

        $item = Application::create($validated);
        SyncAssignmentRecords::syncApplicationPrivateEmails($item, $privateEmails);

        return response()->json($item->load(['creator', 'privateAccessEmails']), 201);
    }

    public function show(Application $application): JsonResponse
    {
        $user = ApiTokenAuth::userFromRequest(request());

        if (! $user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        if (! $this->canViewSystem($user, $application)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        return response()->json($application->load(['creator', 'privateAccessEmails']));
    }

    public function update(Request $request, Application $application): JsonResponse
    {
        $user = ApiTokenAuth::userFromRequest($request);

        if (! $user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        if (! $this->canEditSystem($user, $application)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'slug' => [
                'sometimes',
                'string',
                'max:255',
                Rule::unique('applications', 'slug')->ignore($application->id),
            ],
            'description' => ['nullable', 'string'],
            'base_url' => ['nullable', 'string', 'max:2048'],
            'icon_url' => ['nullable', 'string', 'max:2048'],
            'status' => ['sometimes', Rule::in(['online', 'offline', 'maintenance', 'degraded'])],
            'environment' => ['sometimes', Rule::in(['production', 'staging', 'beta', 'alpha', 'development'])],
            'api_key' => ['nullable', 'string', 'max:255'],
            'mcp_catalog_path' => ['nullable', 'string', 'max:255'],
            'mcp_api_key' => ['nullable', 'string', 'max:255'],
            'mcp_auth_mode' => ['nullable', 'in:bearer,x-api-key'],
            'mcp_enabled' => ['sometimes', 'boolean'],
            'ai_enabled' => ['sometimes', 'boolean'],
            'auth_mode' => ['sometimes', Rule::in(['jwt', 'redirect'])],
            'open_mode' => ['sometimes', Rule::in(['embedded', 'new_tab', 'same_window'])],
            'visibility' => ['sometimes', Rule::in(['public', 'private'])],
            'private_allowed_user_emails' => ['nullable', 'array'],
            'private_allowed_user_emails.*' => ['email', 'max:255'],
            'is_enabled' => ['sometimes', 'boolean'],
            'last_heartbeat' => ['nullable', 'date'],
            'health_check_enabled' => ['sometimes', 'boolean'],
            'health_check_path' => ['nullable', 'string', 'max:255'],
            'health_check_mode' => ['nullable', 'in:json_ok,http_status'],
            'notification_config' => ['nullable', 'array'],
            'calendar_config' => ['nullable', 'array'],
            'color' => ['nullable', 'string', 'max:20'],
        ]);

        if ($user->role !== 'admin') {
            $validated = Arr::except($validated, [
                'visibility',
                'auth_mode',
                'api_key',
                'mcp_catalog_path',
                'mcp_api_key',
                'mcp_auth_mode',
                'mcp_enabled',
                'ai_enabled',
                'health_check_enabled',
                'health_check_path',
                'health_check_mode',
                'notification_config',
                'calendar_config',
                'open_mode',
                'status',
                'environment',
            ]);
        }

        $hadPrivateEmailsInput = array_key_exists('private_allowed_user_emails', $validated);
        $privateEmails = null;
        if ($hadPrivateEmailsInput) {
            $privateEmails = $this->normalizePrivateEmails($validated['private_allowed_user_emails'], $user->email);
        }
        unset($validated['private_allowed_user_emails']);

        $nextVisibility = $validated['visibility'] ?? $application->visibility;
        if ($nextVisibility !== 'private') {
            $privateEmails = [];
        }

        if (array_key_exists('notification_config', $validated)) {
            $validated['notification_config'] = NotificationEventMapping::normalizeForStorage($validated['notification_config']);
        }

        if (array_key_exists('calendar_config', $validated)) {
            $validated['calendar_config'] = CalendarEventMapping::normalizeForStorage($validated['calendar_config']);
        }

        $application->update($validated);

        if ($hadPrivateEmailsInput || array_key_exists('visibility', $validated)) {
            SyncAssignmentRecords::syncApplicationPrivateEmails($application, $privateEmails);
        }

        return response()->json($application->fresh()->load(['creator', 'privateAccessEmails']));
    }

    public function reorder(Request $request): JsonResponse
    {
        $user = ApiTokenAuth::userFromRequest($request);

        if (! $user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $validated = $request->validate([
            'order' => ['required', 'array', 'min:1'],
            'order.*' => ['integer', 'exists:applications,id'],
        ]);

        foreach ($validated['order'] as $index => $id) {
            Application::query()->whereKey($id)->update(['sort_order' => $index]);
        }

        return response()->json(['message' => 'Order updated']);
    }

    public function myUsage(Request $request, Application $application): JsonResponse
    {
        $user = ApiTokenAuth::userFromRequest($request);

        if (! $user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        if (! $this->canViewSystem($user, $application)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $weekStart = now()->subDays(7);
        $monthStart = now()->subDays(30);

        $row = ActivityLog::query()
            ->where('system_id', $application->slug)
            ->where('user_id', (string) $user->id)
            ->whereIn('action', ['login', 'view'])
            ->selectRaw('MAX(created_at) as last_opened_at')
            ->selectRaw('COUNT(*) as launches_all_time')
            ->selectRaw('SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) as launches_7d', [$weekStart])
            ->selectRaw('SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) as launches_30d', [$monthStart])
            ->first();

        $lastOpenedAt = $row?->last_opened_at
            ? Carbon::parse($row->last_opened_at)->toISOString()
            : null;

        return response()->json([
            'last_opened_at' => $lastOpenedAt,
            'launches_7d' => (int) ($row?->launches_7d ?? 0),
            'launches_30d' => (int) ($row?->launches_30d ?? 0),
            'launches_all_time' => (int) ($row?->launches_all_time ?? 0),
        ]);
    }

    public function usageStats(Request $request, ApplicationUsageStatsService $usageStats): JsonResponse
    {
        $user = ApiTokenAuth::userFromRequest($request);

        if (! $user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'application_id' => ['nullable', 'integer', 'exists:applications,id'],
        ]);

        $applications = $usageStats->visibleApplications($user);

        if ($applications->isEmpty()) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $application = null;

        if (! empty($validated['application_id'])) {
            $application = $applications->firstWhere('id', (int) $validated['application_id']);

            if (! $application) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
        }

        return response()->json($usageStats->build($applications, $application));
    }

    public function destroy(Application $application): JsonResponse
    {
        $user = ApiTokenAuth::userFromRequest(request());

        if (! $user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        if (! $this->canEditSystem($user, $application)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $application->delete();

        return response()->json([], 204);
    }

    /**
     * Generate a signed SSO launch URL for the application.
     *
     * The application should verify the JWT using the same api_key as the
     * secret, then log in the user identified by the `sub` (user id) and `email`
     * claims.  The token is valid for 60 seconds to prevent replay attacks.
     */
    public function launch(Request $request, Application $application): JsonResponse
    {
        $user = ApiTokenAuth::userFromRequest($request);

        if (! $user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        if (! $this->canViewSystem($user, $application)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        if (! $application->is_enabled) {
            return response()->json(['message' => 'System is not enabled.'], 403);
        }

        if (! $application->base_url) {
            return response()->json(['message' => 'System has no base URL configured.'], 422);
        }

        $returnTo = rtrim((string) config('app.url'), '/') . '/applications';
        $redirectTo = $this->validatedRedirectTo(
            $application,
            $request->input('redirect_to')
        );

        if ($application->auth_mode === 'redirect') {
            $launchUrl = $redirectTo
                ? $this->absoluteRedirectUrl($application, $redirectTo)
                : rtrim($application->base_url, '/');

            ActivityLog::create([
                'user_id'     => (string) $user->id,
                'user_name'   => $user->full_name ?? $user->name ?? $user->email,
                'system_id'   => $application->slug,
                'action'      => 'view',
                'description' => 'Opened redirect link for ' . $application->name,
                'ip_address'  => $request->ip(),
            ]);

            return response()->json([
                'launch_url' => $launchUrl,
                'auth_mode'  => 'redirect',
                'open_mode'  => $application->open_mode ?? 'same_window',
            ]);
        }

        if (! $application->api_key) {
            return response()->json(['message' => 'System has no api_key configured — cannot sign token.'], 422);
        }

        $ssoEmail = ApplicationSsoCredentials::resolveLaunchEmail(
            $user,
            $application,
            $request->input('sso_email')
        );

        if ($ssoEmail === null) {
            return response()->json(['message' => 'No SSO email is available for this application.'], 422);
        }

        if (
            is_string($request->input('sso_email'))
            && trim($request->input('sso_email')) !== ''
            && strtolower(trim($request->input('sso_email'))) !== strtolower(trim($ssoEmail))
        ) {
            return response()->json(['message' => 'The selected SSO email is not allowed for this application.'], 422);
        }

        $token = ApplicationSsoCredentials::mintLaunchToken(
            $user,
            $application,
            $ssoEmail,
            $returnTo,
            $redirectTo,
            ApplicationSsoCredentials::LAUNCH_TTL_SECONDS,
        );

        $launchUrl = rtrim($application->base_url, '/')
            . '/sso/nexus?token=' . urlencode($token)
            . '&return_to=' . urlencode($returnTo);

        if ($redirectTo) {
            $launchUrl .= '&redirect_to=' . urlencode($redirectTo);
        }

        ActivityLog::create([
            'user_id'     => (string) $user->id,
            'user_name'   => $user->full_name ?? $user->name ?? $user->email,
            'system_id'   => $application->slug,
            'action'      => 'login',
            'description' => 'Launched / logged in to ' . $application->name,
            'ip_address'  => $request->ip(),
        ]);

        return response()->json([
            'launch_url' => $launchUrl,
            'token'      => $token,
            'expires_in' => 60,
            'auth_mode'  => 'jwt',
            'open_mode'  => $application->open_mode ?? 'same_window',
        ]);
    }

    private function validatedRedirectTo(Application $application, mixed $redirectTo): ?string
    {
        if (! is_string($redirectTo) || trim($redirectTo) === '') {
            return null;
        }

        return $this->absoluteRedirectUrl($application, trim($redirectTo));
    }

    private function absoluteRedirectUrl(Application $application, string $redirectTo): ?string
    {
        $baseUrl = rtrim((string) $application->base_url, '/');
        $baseParts = parse_url($baseUrl);
        $targetParts = parse_url($redirectTo);

        if (! is_array($baseParts) || empty($baseParts['host'])) {
            return null;
        }

        if (! is_array($targetParts)) {
            return null;
        }

        if (empty($targetParts['host'])) {
            $path = $targetParts['path'] ?? '/';
            $query = isset($targetParts['query']) ? '?' . $targetParts['query'] : '';
            $fragment = isset($targetParts['fragment']) ? '#' . $targetParts['fragment'] : '';

            return $baseUrl . $path . $query . $fragment;
        }

        if (strcasecmp((string) $targetParts['host'], (string) $baseParts['host']) !== 0) {
            return null;
        }

        return $redirectTo;
    }

    private function canEditSystem(User $user, Application $application): bool
    {
        if (PermissionService::can($user, PermissionCatalog::APPLICATIONS_MANAGE)) {
            return true;
        }

        return (int) $application->created_by_user_id === (int) $user->id;
    }

    private function canViewSystem(User $user, Application $application): bool
    {
        if (PermissionService::can($user, PermissionCatalog::APPLICATIONS_MANAGE)) {
            return true;
        }

        if ($application->visibility === 'private') {
            if ((int) $application->created_by_user_id === (int) $user->id) {
                return true;
            }

            $application->loadMissing('privateAccessEmails');
            $allowedEmails = $application->privateAllowedEmailsList();

            return in_array($user->email, $allowedEmails, true);
        }

        $allowedPublicSlugs = UserApplicationAccess::allowedPublicSlugs($user);

        if ($allowedPublicSlugs === null) {
            return true;
        }

        return in_array($application->slug, $allowedPublicSlugs, true);
    }

    private function normalizePrivateEmails(?array $emails, string $ownerEmail): array
    {
        $normalized = [];

        foreach ((array) $emails as $email) {
            if (! is_string($email)) {
                continue;
            }

            $clean = strtolower(trim($email));

            if ($clean === '' || $clean === strtolower(trim($ownerEmail))) {
                continue;
            }

            $normalized[$clean] = $clean;
        }

        return array_values($normalized);
    }
}
