<?php

namespace App\Services\Mcp\Tools;

use App\Models\User;
use App\Services\EmployeeDirectoryService;
use App\Services\Mcp\McpJsonSchema;
use App\Services\Mcp\McpTool;
use App\Support\McpLookup;

class SearchEmployeesTool implements McpTool
{
    public function __construct(private EmployeeDirectoryService $directory) {}

    public function name(): string
    {
        return 'search_employees';
    }

    public function description(): string
    {
        return 'Search the Nexus Brain employee directory (approved staff) by name, email, skill, department or company text, '
            .'or filter by department, company or manager. Returns job title, level/position, department, company, manager, '
            .'location, work phone, join date and last login. Users with "View sensitive people information" also get '
            .'full name, employee number, employment type, gender, date of birth and emergency contact.';
    }

    public function inputSchema(): array
    {
        return McpJsonSchema::object(
            properties: [
                'q' => ['type' => 'string', 'description' => 'Free text: part of a name, email, skill, department or company.'],
                'department' => ['type' => 'string', 'description' => 'Department id or exact name.'],
                'company' => ['type' => 'string', 'description' => 'Company id or exact name.'],
                'manager' => ['type' => 'string', 'description' => 'Manager user id, email or full name: lists their direct reports.'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => EmployeeDirectoryService::MAX_LIMIT, 'default' => 50],
                'offset' => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
            ],
        );
    }

    public function call(User $user, array $arguments): array
    {
        return $this->directory->search(
            $user,
            isset($arguments['q']) ? (string) $arguments['q'] : null,
            ! empty($arguments['department']) ? McpLookup::department((string) $arguments['department']) : null,
            ! empty($arguments['company']) ? McpLookup::company((string) $arguments['company']) : null,
            ! empty($arguments['manager']) ? McpLookup::user((string) $arguments['manager']) : null,
            max(1, min(EmployeeDirectoryService::MAX_LIMIT, (int) ($arguments['limit'] ?? 50))),
            max(0, (int) ($arguments['offset'] ?? 0)),
        );
    }
}
