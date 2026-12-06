<?php

namespace App\Services\Mcp\Tools;

use App\Models\User;
use App\Services\CalendarReportService;
use App\Services\Mcp\McpJsonSchema;
use App\Services\Mcp\McpTool;

class GetEventAttendanceTool implements McpTool
{
    public function __construct(private CalendarReportService $calendar) {}

    public function name(): string
    {
        return 'get_event_attendance';
    }

    public function description(): string
    {
        return 'Who attended a Nexus Brain calendar event: everyone who checked in (staff and public, with time, '
            .'source and check-in form answers), invitees who did not check in, and people who checked in without '
            .'an invitation. Only the organiser or someone with "Manage all calendar events" can see this.';
    }

    public function inputSchema(): array
    {
        return McpJsonSchema::object(
            properties: [
                'event_id' => ['type' => 'integer', 'description' => 'Event id from list_calendar_events.'],
            ],
            required: ['event_id'],
        );
    }

    public function call(User $user, array $arguments): array
    {
        $event = $this->calendar->findEvent($user, (int) ($arguments['event_id'] ?? 0));

        return $this->calendar->attendance($user, $event);
    }
}
