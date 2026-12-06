<?php

namespace App\Services\Mcp\Tools;

use App\Models\User;
use App\Services\Mcp\McpJsonSchema;
use App\Services\Mcp\McpTool;
use App\Services\NetworkHealthReportService;
use App\Support\McpLookup;

class GetNetworkHealthTool implements McpTool
{
    public function __construct(private NetworkHealthReportService $network) {}

    public function name(): string
    {
        return 'get_network_health';
    }

    public function description(): string
    {
        return 'Staff internet speed tests from the Nexus Brain network page between two dates (default the last 7 days): '
            .'average latency, download and upload, a daily trend, active slow-network alerts and the latest tests. '
            .'Users with "View all network health" see everyone, the slowest staff, and results by device, and can '
            .'filter by person or department; users with "View network page" see only their own tests.';
    }

    public function inputSchema(): array
    {
        return McpJsonSchema::object(
            properties: [
                'date_from' => ['type' => 'string', 'description' => 'First day, YYYY-MM-DD. Default 6 days before date_to.'],
                'date_to' => ['type' => 'string', 'description' => 'Last day, YYYY-MM-DD. Default today. At most 92 days.'],
                'user' => ['type' => 'string', 'description' => 'User id, email or full name.'],
                'department' => ['type' => 'string', 'description' => 'Department id or exact name.'],
            ],
        );
    }

    public function call(User $user, array $arguments): array
    {
        [$start, $end] = $this->network->resolveRange($arguments['date_from'] ?? null, $arguments['date_to'] ?? null);

        return $this->network->report(
            $user,
            $start,
            $end,
            ! empty($arguments['user']) ? McpLookup::user((string) $arguments['user']) : null,
            ! empty($arguments['department']) ? McpLookup::department((string) $arguments['department']) : null,
        );
    }
}
