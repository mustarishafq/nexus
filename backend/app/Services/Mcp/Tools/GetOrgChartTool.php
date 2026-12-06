<?php

namespace App\Services\Mcp\Tools;

use App\Models\User;
use App\Services\EmployeeDirectoryService;
use App\Services\Mcp\McpJsonSchema;
use App\Services\Mcp\McpTool;
use App\Support\McpLookup;

class GetOrgChartTool implements McpTool
{
    public function __construct(private EmployeeDirectoryService $directory) {}

    public function name(): string
    {
        return 'get_org_chart';
    }

    public function description(): string
    {
        return 'The Nexus Brain organisation chart as a tree of managers and their reports (name, job title, '
            .'level/position, department). Pass a department for that department, its reports and the managers above it.';
    }

    public function inputSchema(): array
    {
        return McpJsonSchema::object(
            properties: [
                'department' => ['type' => 'string', 'description' => 'Department id or exact name. Omit for the whole company.'],
            ],
        );
    }

    public function call(User $user, array $arguments): array
    {
        return $this->directory->orgChart(
            ! empty($arguments['department']) ? McpLookup::department((string) $arguments['department']) : null,
        );
    }
}
