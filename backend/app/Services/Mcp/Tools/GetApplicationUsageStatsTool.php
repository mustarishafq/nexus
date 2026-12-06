<?php

namespace App\Services\Mcp\Tools;

use App\Models\Application;
use App\Models\User;
use App\Services\ApplicationUsageStatsService;
use App\Services\Mcp\McpJsonSchema;
use App\Services\Mcp\McpTool;
use RuntimeException;

class GetApplicationUsageStatsTool implements McpTool
{
    public function __construct(private ApplicationUsageStatsService $usageStats) {}

    public function name(): string
    {
        return 'get_application_usage_stats';
    }

    public function description(): string
    {
        return 'Active users of the Nexus applications, from Nexus Brain SSO launches: '
            .'WAU (last 7 days), MAU (last 30 days), eligible users who were not active, '
            .'a 30-day daily trend and, without a slug, a WAU/MAU breakdown per application. '
            .'Managers see every application; other users see only the applications they created. '
            .'Pass include_users to get who was and was not active.';
    }

    public function inputSchema(): array
    {
        return McpJsonSchema::object(
            properties: [
                'slug' => [
                    'type' => 'string',
                    'description' => 'Application slug (as in list_applications) for one application. Omit for all applications together.',
                ],
                'include_users' => [
                    'type' => 'boolean',
                    'default' => false,
                    'description' => 'Include the lists of active and inactive users (name, email, last active, launch count).',
                ],
            ],
        );
    }

    public function call(User $user, array $arguments): array
    {
        $applications = $this->usageStats->visibleApplications($user);

        if ($applications->isEmpty()) {
            throw new RuntimeException('You have no applications whose usage you can view.');
        }

        $application = null;
        $slug = trim((string) ($arguments['slug'] ?? ''));

        if ($slug !== '') {
            $application = $applications->first(
                fn (Application $app) => strcasecmp((string) $app->slug, $slug) === 0
            );

            if (! $application) {
                throw new RuntimeException("Application \"{$slug}\" was not found, or you cannot view its usage.");
            }
        }

        $payload = $this->usageStats->build($applications, $application);

        if (! filter_var($arguments['include_users'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            unset($payload['users']);
        }

        return $payload;
    }
}
