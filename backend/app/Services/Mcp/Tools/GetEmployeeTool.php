<?php

namespace App\Services\Mcp\Tools;

use App\Models\User;
use App\Services\EmployeeDirectoryService;
use App\Services\Mcp\McpJsonSchema;
use App\Services\Mcp\McpTool;
use App\Support\McpLookup;

class GetEmployeeTool implements McpTool
{
    public function __construct(private EmployeeDirectoryService $directory) {}

    public function name(): string
    {
        return 'get_employee';
    }

    public function description(): string
    {
        return 'One Nexus Brain employee\'s profile: the directory fields plus bio, "ask me about", skills, '
            .'the chain of managers above them and their direct reports. Users with "View sensitive people information" '
            .'also get HR basics and how complete the profile is.';
    }

    public function inputSchema(): array
    {
        return McpJsonSchema::object(
            properties: [
                'user' => ['type' => 'string', 'description' => 'User id, email or full name.'],
            ],
            required: ['user'],
        );
    }

    public function call(User $user, array $arguments): array
    {
        return $this->directory->profile($user, McpLookup::user((string) ($arguments['user'] ?? '')));
    }
}
