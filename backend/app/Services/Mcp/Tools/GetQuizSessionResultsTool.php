<?php

namespace App\Services\Mcp\Tools;

use App\Models\User;
use App\Services\GamesReportService;
use App\Services\Mcp\McpJsonSchema;
use App\Services\Mcp\McpTool;

class GetQuizSessionResultsTool implements McpTool
{
    public function __construct(private GamesReportService $games) {}

    public function name(): string
    {
        return 'get_quiz_session_results';
    }

    public function description(): string
    {
        return 'Results of one finished Nexus Brain live game: winner, accuracy and, for its host or the quiz owner, '
            .'every player\'s score and rank and the hardest questions. A player sees only their own result.';
    }

    public function inputSchema(): array
    {
        return McpJsonSchema::object(
            properties: [
                'session_id' => ['type' => 'integer', 'description' => 'Game id from get_quiz_results (live_games).'],
                'include_answers' => ['type' => 'boolean', 'default' => false, 'description' => 'Include each player\'s answer to every question.'],
            ],
            required: ['session_id'],
        );
    }

    public function call(User $user, array $arguments): array
    {
        return $this->games->sessionResults(
            $user,
            (int) ($arguments['session_id'] ?? 0),
            filter_var($arguments['include_answers'] ?? false, FILTER_VALIDATE_BOOLEAN),
        );
    }
}
