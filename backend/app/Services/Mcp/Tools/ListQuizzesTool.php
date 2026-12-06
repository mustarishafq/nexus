<?php

namespace App\Services\Mcp\Tools;

use App\Models\User;
use App\Services\GamesReportService;
use App\Services\Mcp\McpJsonSchema;
use App\Services\Mcp\McpTool;

class ListQuizzesTool implements McpTool
{
    public function __construct(private GamesReportService $games) {}

    public function name(): string
    {
        return 'list_quizzes';
    }

    public function description(): string
    {
        return 'Nexus Brain quizzes (games): the published ones you can play and the ones you own, with owner, question '
            .'count, self-paced deadline and whether you completed it. For quizzes you manage, also how many live games '
            .'were hosted and self-paced attempts completed. Answers are never included.';
    }

    public function inputSchema(): array
    {
        return McpJsonSchema::object();
    }

    public function call(User $user, array $arguments): array
    {
        return $this->games->quizzes($user);
    }
}
