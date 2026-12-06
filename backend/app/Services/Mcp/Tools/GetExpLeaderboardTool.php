<?php

namespace App\Services\Mcp\Tools;

use App\Models\User;
use App\Services\GamesReportService;
use App\Services\Mcp\McpJsonSchema;
use App\Services\Mcp\McpTool;
use App\Support\McpLookup;

class GetExpLeaderboardTool implements McpTool
{
    public function __construct(private GamesReportService $games) {}

    public function name(): string
    {
        return 'get_exp_leaderboard';
    }

    public function description(): string
    {
        return 'The Nexus Brain EXP leaderboard: total EXP, or EXP claimed in the last 7 or 30 days, '
            .'optionally for one department. Each entry has rank, name, job title, department, EXP, level and stars.';
    }

    public function inputSchema(): array
    {
        return McpJsonSchema::object(
            properties: [
                'period' => ['type' => 'string', 'enum' => ['week', 'month', 'all'], 'default' => 'all', 'description' => 'week = last 7 days, month = last 30 days, all = total EXP.'],
                'department' => ['type' => 'string', 'description' => 'Department id or exact name.'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20],
            ],
        );
    }

    public function call(User $user, array $arguments): array
    {
        return $this->games->leaderboard(
            (string) ($arguments['period'] ?? 'all'),
            ! empty($arguments['department']) ? McpLookup::department((string) $arguments['department']) : null,
            max(1, min(100, (int) ($arguments['limit'] ?? 20))),
        );
    }
}
