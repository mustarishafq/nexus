<?php

namespace App\Services\Mcp\Tools;

use App\Models\User;
use App\Services\AttendanceReportService;
use App\Services\Mcp\McpJsonSchema;
use App\Services\Mcp\McpTool;
use App\Support\McpLookup;

class GetAttendanceSummaryTool implements McpTool
{
    public function __construct(private AttendanceReportService $reports) {}

    public function name(): string
    {
        return 'get_attendance_summary';
    }

    public function description(): string
    {
        return 'Nexus Brain attendance per employee for a day or a date range (default today, Malaysia time): '
            .'who clocked in, who was late (and by how many minutes, with their reason), who left early, '
            .'who is on leave and who has not clocked in on a scheduled work day. '
            .'For one day each person gets a status (not_clocked_in, late, on_leave, present, not_scheduled) and their shift start. '
            .'Users with "View all attendance" see every employee; others see only themselves.';
    }

    public function inputSchema(): array
    {
        return McpJsonSchema::object(
            properties: [
                'date_from' => ['type' => 'string', 'description' => 'First day, YYYY-MM-DD. Default today.'],
                'date_to' => ['type' => 'string', 'description' => 'Last day, YYYY-MM-DD. Default the same as date_from. At most 31 days.'],
                'department' => ['type' => 'string', 'description' => 'Department id or exact name, to limit the report to one department.'],
            ],
        );
    }

    public function call(User $user, array $arguments): array
    {
        [$start, $end] = $this->reports->resolveRange(
            $arguments['date_from'] ?? null,
            $arguments['date_to'] ?? null,
        );

        $department = ! empty($arguments['department'])
            ? McpLookup::department((string) $arguments['department'])
            : null;

        return $this->reports->summary($user, $start, $end, $department);
    }
}
