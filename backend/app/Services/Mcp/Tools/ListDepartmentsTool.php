<?php

namespace App\Services\Mcp\Tools;

use App\Models\User;
use App\Services\EmployeeDirectoryService;
use App\Services\Mcp\McpJsonSchema;
use App\Services\Mcp\McpTool;

class ListDepartmentsTool implements McpTool
{
    public function __construct(private EmployeeDirectoryService $directory) {}

    public function name(): string
    {
        return 'list_departments';
    }

    public function description(): string
    {
        return 'Every Nexus Brain department and company with its headcount of approved staff, '
            .'plus how many staff have no department. Use the names here in the other employee and attendance tools.';
    }

    public function inputSchema(): array
    {
        return McpJsonSchema::object();
    }

    public function call(User $user, array $arguments): array
    {
        return $this->directory->departments();
    }
}
