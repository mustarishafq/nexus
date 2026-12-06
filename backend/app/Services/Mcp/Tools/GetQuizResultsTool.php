<?php

namespace App\Services\Mcp\Tools;

use App\Models\User;
use App\Services\GamesReportService;
use App\Services\Mcp\McpJsonSchema;
use App\Services\Mcp\McpTool;

class GetQuizResultsTool implements McpTool
{
    public function __construct(private GamesReportService $games) {}

    public function name(): string
    {
        return 'get_quiz_results';
    }

    public function description(): string
    {
        return 'Results of a Nexus Brain quiz you own: its live games (date, players), and self-paced results '
            .'(completed and in progress, average accuracy and score, winner, each participant\'s score and rank, '
            .'and which questions were hardest). Use get_quiz_session_results for one live game.';
    }

    public function inputSchema(): array
    {
        return McpJsonSchema::object(
            properties: [
                'quiz_id' => ['type' => 'integer', 'description' => 'Quiz id from list_quizzes.'],
                'include_answers' => ['type' => 'boolean', 'default' => false, 'description' => 'Include each participant\'s answer to every question.'],
            ],
            required: ['quiz_id'],
        );
    }

    public function call(User $user, array $arguments): array
    {
        return $this->games->quizResults(
            $user,
            (int) ($arguments['quiz_id'] ?? 0),
            filter_var($arguments['include_answers'] ?? false, FILTER_VALIDATE_BOOLEAN),
        );
    }
}
