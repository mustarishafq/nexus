<?php

namespace App\Services\Mcp\Tools;

use App\Models\User;
use App\Services\FeedReportService;
use App\Services\Mcp\McpJsonSchema;
use App\Services\Mcp\McpTool;

class ListAnnouncementsTool implements McpTool
{
    public function __construct(private FeedReportService $feed) {}

    public function name(): string
    {
        return 'list_announcements';
    }

    public function description(): string
    {
        return 'Nexus Brain announcements (broadcasts) addressed to you: to everyone, your department or you. '
            .'By default only those live now; set active_only to false for every announcement created between two dates '
            .'(default the last 30 days).';
    }

    public function inputSchema(): array
    {
        return McpJsonSchema::object(
            properties: [
                'active_only' => ['type' => 'boolean', 'default' => true],
                'date_from' => ['type' => 'string', 'description' => 'With active_only false: first day, YYYY-MM-DD.'],
                'date_to' => ['type' => 'string', 'description' => 'With active_only false: last day, YYYY-MM-DD. Default today.'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => FeedReportService::MAX_LIMIT, 'default' => 50],
            ],
        );
    }

    public function call(User $user, array $arguments): array
    {
        $activeOnly = filter_var($arguments['active_only'] ?? true, FILTER_VALIDATE_BOOLEAN);
        [$start, $end] = $this->feed->resolveRange($arguments['date_from'] ?? null, $arguments['date_to'] ?? null, 30);

        return $this->feed->announcements(
            $user,
            $activeOnly,
            $start,
            $end,
            max(1, min(FeedReportService::MAX_LIMIT, (int) ($arguments['limit'] ?? 50))),
        );
    }
}
