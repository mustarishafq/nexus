<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\ExpReward;
use App\Models\Quiz;
use App\Models\QuizOption;
use App\Models\QuizQuestion;
use App\Models\QuizSession;
use App\Models\User;
use App\Support\ApiTokenAuth;
use App\Support\McpUserAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\GrantsUserRoleQuizPlayAccess;
use Tests\TestCase;

class McpGamesToolsTest extends TestCase
{
    use GrantsUserRoleQuizPlayAccess;
    use RefreshDatabase;

    public function test_games_tools_are_listed_for_mcp_readers(): void
    {
        $names = collect(
            $this->withToken(ApiTokenAuth::issueToken($this->staff('Reader')))
                ->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
                ->json('result.tools')
        )->pluck('name');

        foreach (['get_exp_leaderboard', 'get_exp_summary', 'list_quizzes', 'get_quiz_results', 'get_quiz_session_results'] as $tool) {
            $this->assertTrue($names->contains($tool), "{$tool} is not listed");
        }
    }

    public function test_leaderboard_ranks_total_and_recent_exp_by_department(): void
    {
        $it = Department::query()->create(['name' => 'IT']);
        $alpha = $this->staff('Alpha', ['exp_total' => 500, 'department_id' => $it->id]);
        $beta = $this->staff('Beta', ['exp_total' => 900]);
        $gamma = $this->staff('Gamma', ['exp_total' => 300, 'department_id' => $it->id]);

        $this->reward($gamma, 200, now()->subDays(2));
        $this->reward($alpha, 50, now()->subDays(3));
        $this->reward($beta, 400, now()->subDays(20));

        $all = $this->callTool($alpha, 'get_exp_leaderboard', []);
        $this->assertSame(['Beta', 'Alpha', 'Gamma'], collect($all['entries'])->pluck('name')->all());

        $week = $this->callTool($alpha, 'get_exp_leaderboard', ['period' => 'week']);
        $this->assertSame(['Gamma', 'Alpha'], collect($week['entries'])->pluck('name')->all());
        $this->assertSame(200, $week['entries'][0]['exp']);

        $itMonth = $this->callTool($alpha, 'get_exp_leaderboard', ['period' => 'month', 'department' => 'IT']);
        $this->assertSame(['Gamma', 'Alpha'], collect($itMonth['entries'])->pluck('name')->all());
        $this->assertSame('IT', $itMonth['entries'][0]['department']);
    }

    public function test_exp_history_is_for_yourself_or_exp_awarders(): void
    {
        $me = $this->staff('Me', ['exp_total' => 120]);
        $other = $this->staff('Other', ['exp_total' => 80]);
        $this->reward($me, 20, now()->subDay(), 'attendance.clock_in');
        $this->reward($me, 30, now()->subDays(2), 'feed.post');
        ExpReward::query()->create([
            'user_id' => $me->id, 'action_key' => 'quiz.play', 'amount' => 15,
            'title' => 'Quiz', 'status' => ExpReward::STATUS_PENDING,
            'source_type' => 'test', 'source_id' => '1',
        ]);

        $mine = $this->callTool($me, 'get_exp_summary', []);
        $this->assertSame(120, $mine['exp_total']);
        $this->assertSame(1, $mine['rank']);
        $this->assertSame(50, $mine['exp_last_7_days']);
        $this->assertSame(1, $mine['unclaimed_count']);
        $this->assertSame('feed.post', $mine['exp_by_activity_last_30_days'][0]['activity']);

        $theirs = $this->callTool($other, 'get_exp_summary', ['user' => 'Me']);
        $this->assertSame(120, $theirs['exp_total']);
        $this->assertArrayNotHasKey('recent_rewards', $theirs);
        $this->assertArrayHasKey('history_note', $theirs);

        $admin = $this->staff('Admin', ['role' => 'admin']);
        $this->assertArrayHasKey('recent_rewards', $this->callTool($admin, 'get_exp_summary', ['user' => 'Me']));
    }

    public function test_quiz_list_shows_published_and_own_quizzes_without_answers(): void
    {
        $owner = $this->staff('Owner');
        $player = $this->staff('Player');
        $published = $this->makeQuiz($owner, 'Safety quiz');
        $this->makeQuiz($owner, 'Draft quiz', ['status' => Quiz::STATUS_DRAFT]);

        $this->completeAsync($player, $published);

        $forPlayer = $this->callTool($player, 'list_quizzes', []);
        $this->assertSame(['Safety quiz'], collect($forPlayer['quizzes'])->pluck('title')->all());
        $this->assertSame('completed', $forPlayer['quizzes'][0]['your_attempt']);
        $this->assertNull($forPlayer['quizzes'][0]['self_paced_completed']);
        $this->assertStringNotContainsString('is_correct', json_encode($forPlayer));

        $forOwner = $this->callTool($owner, 'list_quizzes', []);
        $this->assertEqualsCanonicalizing(['Safety quiz', 'Draft quiz'], collect($forOwner['quizzes'])->pluck('title')->all());
        $this->assertSame(1, collect($forOwner['quizzes'])->firstWhere('title', 'Safety quiz')['self_paced_completed']);
    }

    public function test_quiz_owner_gets_self_paced_and_live_results(): void
    {
        $owner = $this->staff('Owner');
        $player = $this->staff('Player');
        $quiz = $this->makeQuiz($owner, 'Safety quiz');

        $this->completeAsync($player, $quiz);
        $liveId = $this->finishLive($owner, $player, $quiz);

        $results = $this->callTool($owner, 'get_quiz_results', ['quiz_id' => $quiz->id]);
        $this->assertSame(1, $results['self_paced']['summary']['completed_count']);
        $this->assertSame('Player', $results['self_paced']['participants'][0]['display_name']);
        $this->assertArrayNotHasKey('questions', $results['self_paced']['participants'][0]);
        $this->assertSame([$liveId], collect($results['live_games'])->pluck('id')->all());

        $withAnswers = $this->callTool($owner, 'get_quiz_results', ['quiz_id' => $quiz->id, 'include_answers' => true]);
        $this->assertNotEmpty($withAnswers['self_paced']['participants'][0]['questions']);

        $live = $this->callTool($owner, 'get_quiz_session_results', ['session_id' => $liveId]);
        $this->assertSame('Player', $live['players'][0]['display_name']);

        $this->postTool($player, 'get_quiz_results', ['quiz_id' => $quiz->id])->assertJsonPath('result.isError', true);

        $asPlayer = $this->callTool($player, 'get_quiz_session_results', ['session_id' => $liveId]);
        $this->assertSame([], $asPlayer['players']);
        $this->assertSame($player->id, $asPlayer['me']['user_id']);

        $this->postTool($this->staff('Stranger'), 'get_quiz_session_results', ['session_id' => $liveId])
            ->assertJsonPath('result.isError', true);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function staff(string $name, array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'is_approved' => true,
            'name' => $name,
            'full_name' => $name,
            'mcp_access' => McpUserAccess::READ,
        ], $attributes));
    }

    private function reward(User $user, int $amount, $claimedAt, string $action = 'feed.post'): void
    {
        ExpReward::query()->create([
            'user_id' => $user->id,
            'action_key' => $action,
            'amount' => $amount,
            'title' => 'Reward',
            'status' => ExpReward::STATUS_CLAIMED,
            'source_type' => 'test',
            'source_id' => (string) random_int(1, 1_000_000),
            'claimed_at' => $claimedAt,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeQuiz(User $owner, string $title, array $attributes = []): Quiz
    {
        $quiz = Quiz::create(array_merge([
            'user_id' => $owner->id,
            'title' => $title,
            'description' => 'Test',
            'status' => Quiz::STATUS_PUBLISHED,
        ], $attributes));

        $question = QuizQuestion::create([
            'quiz_id' => $quiz->id,
            'prompt' => 'Where is the fire exit?',
            'time_limit_seconds' => 20,
            'points_base' => 1000,
            'sort_order' => 0,
        ]);
        QuizOption::create(['quiz_question_id' => $question->id, 'label' => 'Left', 'is_correct' => true, 'sort_order' => 0]);
        QuizOption::create(['quiz_question_id' => $question->id, 'label' => 'Right', 'is_correct' => false, 'sort_order' => 1]);

        return $quiz->fresh(['questions.options']);
    }

    private function completeAsync(User $player, Quiz $quiz): void
    {
        $session = $this->withToken(ApiTokenAuth::issueToken($player))
            ->postJson("/api/quizzes/{$quiz->id}/sessions", ['mode' => 'async'])
            ->assertSuccessful()
            ->json();

        foreach ($quiz->questions as $question) {
            $this->withToken(ApiTokenAuth::issueToken($player))
                ->postJson("/api/quiz-sessions/{$session['id']}/answer", [
                    'option_id' => $question->options->firstWhere('is_correct', true)->id,
                ])
                ->assertOk();
        }
    }

    private function finishLive(User $host, User $player, Quiz $quiz): int
    {
        $hostToken = ApiTokenAuth::issueToken($host);
        $playerToken = ApiTokenAuth::issueToken($player);

        $sessionId = $this->withToken($hostToken)
            ->postJson("/api/quizzes/{$quiz->id}/sessions", ['mode' => 'live'])
            ->assertCreated()
            ->json('id');
        $pin = QuizSession::findOrFail($sessionId)->pin;
        $this->withToken($playerToken)->postJson('/api/quiz-sessions/join', ['pin' => $pin])->assertOk();
        $this->withToken($hostToken)->postJson("/api/quiz-sessions/{$sessionId}/start")->assertOk();

        foreach ($quiz->questions as $ignored) {
            $session = QuizSession::with('currentQuestion.options')->findOrFail($sessionId);
            $correct = $session->currentQuestion->options->firstWhere('is_correct', true);
            $this->withToken($playerToken)->postJson("/api/quiz-sessions/{$sessionId}/answer", ['option_id' => $correct->id]);
            $this->withToken($hostToken)->postJson("/api/quiz-sessions/{$sessionId}/reveal")->assertOk();
            $this->withToken($hostToken)->postJson("/api/quiz-sessions/{$sessionId}/next")->assertOk();
            $this->withToken($hostToken)->postJson("/api/quiz-sessions/{$sessionId}/next")->assertOk();
        }

        return $sessionId;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function callTool(User $user, string $tool, array $arguments): array
    {
        $response = $this->postTool($user, $tool, $arguments)
            ->assertOk()
            ->assertJsonPath('result.isError', false);

        return json_decode($response->json('result.content.0.text'), true);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function postTool(User $user, string $tool, array $arguments)
    {
        return $this->withToken(ApiTokenAuth::issueToken($user))
            ->postJson('/api/mcp', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/call',
                'params' => ['name' => $tool, 'arguments' => (object) $arguments],
            ]);
    }
}
