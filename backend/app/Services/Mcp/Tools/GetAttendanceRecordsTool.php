<?php

namespace App\Services\Mcp\Tools;

use App\Models\User;
use App\Services\AttendanceReportService;
use App\Services\Mcp\McpJsonSchema;
use App\Services\Mcp\McpTool;
use App\Support\McpLookup;
use InvalidArgumentException;

class GetAttendanceRecordsTool implements McpTool
{
    public function __construct(private AttendanceReportService $reports) {}

    public function name(): string
    {
        return 'get_attendance_records';
    }

    public function description(): string
    {
        return 'Individual Nexus Brain clock-in and clock-out records, newest first (default today, Malaysia time), '
            .'with location, shift, lateness, early leave, reasons and Insan sync status. '
            .'Users with "View all attendance" can filter by any employee or department; others see only their own records.';
    }

    public function inputSchema(): array
    {
        return McpJsonSchema::object(
            properties: [
                'date_from' => ['type' => 'string', 'description' => 'First day, YYYY-MM-DD. Default today.'],
                'date_to' => ['type' => 'string', 'description' => 'Last day, YYYY-MM-DD. Default the same as date_from. At most 31 days.'],
                'user' => ['type' => 'string', 'description' => 'Employee user id, email or full name.'],
                'department' => ['type' => 'string', 'description' => 'Department id or exact name.'],
                'type' => ['type' => 'string', 'enum' => ['clock_in', 'clock_out']],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50],
                'offset' => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
            ],
        );
    }

    public function call(User $user, array $arguments): array
    {
        [$start, $end] = $this->reports->resolveRange(
            $arguments['date_from'] ?? null,
            $arguments['date_to'] ?? null,
        );

        $person = ! empty($arguments['user'])
            ? McpLookup::user((string) $arguments['user'])
            : null;

        if ($person && $person->id !== $user->id && ! $this->reports->canViewAll($user)) {
            throw new InvalidArgumentException('You can only view your own attendance records.');
        }

        $department = ! empty($arguments['department'])
            ? McpLookup::department((string) $arguments['department'])
            : null;

        $type = $arguments['type'] ?? null;
        if ($type !== null && ! in_array($type, ['clock_in', 'clock_out'], true)) {
            throw new InvalidArgumentException('type must be clock_in or clock_out.');
        }

        return $this->reports->records(
            $user,
            $start,
            $end,
            $person,
            $department,
            $type,
            max(1, min(200, (int) ($arguments['limit'] ?? 50))),
            max(0, (int) ($arguments['offset'] ?? 0)),
        );
    }
}
