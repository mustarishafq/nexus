<?php

namespace App\Services\Mcp\Tools;

use App\Models\User;
use App\Services\CalendarReportService;
use App\Services\Mcp\McpJsonSchema;
use App\Services\Mcp\McpTool;

class ListCalendarEventsTool implements McpTool
{
    public function __construct(private CalendarReportService $calendar) {}

    public function name(): string
    {
        return 'list_calendar_events';
    }

    public function description(): string
    {
        return 'Nexus Brain calendar events between two dates (default today and the next 6 days, Malaysia time), '
            .'with organiser, location, invitees and whether you checked in. Users with "View all calendar events" '
            .'see every event; others see events they organise, are invited to or checked in to. '
            .'Use get_event_attendance with an event id for who attended.';
    }

    public function inputSchema(): array
    {
        return McpJsonSchema::object(
            properties: [
                'date_from' => ['type' => 'string', 'description' => 'First day, YYYY-MM-DD. Default today.'],
                'date_to' => ['type' => 'string', 'description' => 'Last day, YYYY-MM-DD. Default 6 days after date_from. At most 92 days.'],
                'q' => ['type' => 'string', 'description' => 'Text in the title, description or location.'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => CalendarReportService::MAX_LIMIT, 'default' => 50],
                'offset' => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
            ],
        );
    }

    public function call(User $user, array $arguments): array
    {
        [$start, $end] = $this->calendar->resolveRange(
            $arguments['date_from'] ?? null,
            $arguments['date_to'] ?? null,
        );

        return $this->calendar->events(
            $user,
            $start,
            $end,
            isset($arguments['q']) ? (string) $arguments['q'] : null,
            max(1, min(CalendarReportService::MAX_LIMIT, (int) ($arguments['limit'] ?? 50))),
            max(0, (int) ($arguments['offset'] ?? 0)),
        );
    }
}
