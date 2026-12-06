<?php

namespace App\Services\Mcp\Tools;

use App\Models\User;
use App\Services\GamesReportService;
use App\Services\Mcp\McpJsonSchema;
use App\Services\Mcp\McpTool;
use App\Support\McpLookup;

class GetExpSummaryTool implements McpTool
{
    public function __construct(private GamesReportService $games) {}

    public function name(): string
    {
        return 'get_exp_summary';
    }

    public function description(): string
    {
        return 'Someone\'s Nexus Brain EXP: total, level, stars and rank (anyone\'s). For yourself, or anyone if you can '
            .'award EXP: EXP in the last 7 and 30 days, EXP by activity, unclaimed rewards, streaks and recent rewards.';
    }

    public function inputSchema(): array
    {
        return McpJsonSchema::object(
            properties: [
                'user' => ['type' => 'string', 'description' => 'User id, email or full name. Omit for yourself.'],
            ],
        );
    }

    public function call(User $user, array $arguments): array
    {
        $target = ! empty($arguments['user']) ? McpLookup::user((string) $arguments['user']) : $user;

        return $this->games->expSummary($user, $target);
    }
}
