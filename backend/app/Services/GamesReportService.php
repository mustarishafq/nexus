<?php

namespace App\Services;

use App\Models\Department;
use App\Models\ExpReward;
use App\Models\Quiz;
use App\Models\QuizSession;
use App\Models\User;
use App\Support\GamificationCatalog;
use App\Support\PermissionCatalog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Read-only EXP and quiz reports for the MCP tools. The leaderboard and
 * everyone's EXP total, level and rank are public, as on the profile; the
 * EXP history is for the person themself or for EXP awarders. Quiz results
 * follow QuizAnalyticsService's owner and player rules.
 */
class GamesReportService
{
    public function __construct(
        private GamificationService $gamification,
        private QuizAnalyticsService $quizAnalytics,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function leaderboard(string $period, ?Department $department, int $limit): array
    {
        $period = in_array($period, ['week', 'month', 'all'], true) ? $period : 'all';

        $users = User::query()
            ->with('department:id,name')
            ->where('is_approved', true)
            ->whereNull('users.deleted_at')
            ->when($department, fn ($q) => $q->where('department_id', $department->id));

        if ($period === 'all') {
            $rows = $users->where('exp_total', '>', 0)
                ->orderByDesc('exp_total')
                ->orderBy('id')
                ->limit($limit)
                ->get()
                ->map(fn (User $user) => [$user, (int) $user->exp_total]);
        } else {
            $since = $period === 'week' ? now()->subDays(7) : now()->subDays(30);
            $totals = ExpReward::query()
                ->select('user_id', DB::raw('SUM(amount) as period_exp'))
                ->where('status', ExpReward::STATUS_CLAIMED)
                ->where('claimed_at', '>=', $since)
                ->whereIn('user_id', (clone $users)->select('id'))
                ->groupBy('user_id')
                ->orderByDesc('period_exp')
                ->orderBy('user_id')
                ->limit($limit)
                ->get();

            $byId = $users->whereIn('id', $totals->pluck('user_id'))->get()->keyBy('id');
            $rows = $totals
                ->filter(fn ($row) => $byId->has($row->user_id))
                ->map(fn ($row) => [$byId->get($row->user_id), (int) $row->period_exp])
                ->values();
        }

        return [
            'period' => $period,
            'period_note' => $period === 'all' ? 'Total EXP.' : 'EXP claimed in the last '.($period === 'week' ? 7 : 30).' days.',
            'department' => $department?->name,
            'entries' => $rows->values()->map(function (array $pair, int $index) {
                [$user, $exp] = $pair;
                $progress = GamificationCatalog::levelProgress((int) $user->exp_total);

                return [
                    'rank' => $index + 1,
                    'user_id' => $user->id,
                    'name' => $user->displayName(),
                    'job_title' => $user->job_title,
                    'department' => $user->department?->name,
                    'exp' => $exp,
                    'exp_total' => (int) $user->exp_total,
                    'level' => $progress['level'],
                    'stars' => $progress['stars'],
                ];
            })->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function expSummary(User $viewer, User $user): array
    {
        $payload = array_merge(
            ['user_id' => $user->id, 'name' => $user->displayName()],
            $this->gamification->expProgressPayload($user),
        );

        $canSeeHistory = (int) $viewer->id === (int) $user->id
            || PermissionService::can($viewer, PermissionCatalog::GAMIFICATION_AWARD_MANUAL);

        if (! $canSeeHistory) {
            $payload['history_note'] = 'Only the person themself or an EXP awarder can see the EXP history.';

            return $payload;
        }

        $claimed = ExpReward::query()->where('user_id', $user->id)->where('status', ExpReward::STATUS_CLAIMED);

        $payload['exp_last_7_days'] = (int) (clone $claimed)->where('claimed_at', '>=', now()->subDays(7))->sum('amount');
        $payload['exp_last_30_days'] = (int) (clone $claimed)->where('claimed_at', '>=', now()->subDays(30))->sum('amount');
        $payload['exp_by_activity_last_30_days'] = (clone $claimed)
            ->where('claimed_at', '>=', now()->subDays(30))
            ->select('action_key', DB::raw('SUM(amount) as total'), DB::raw('COUNT(*) as times'))
            ->groupBy('action_key')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($row) => ['activity' => $row->action_key, 'exp' => (int) $row->total, 'times' => (int) $row->times])
            ->all();

        $pending = ExpReward::query()->where('user_id', $user->id)->where('status', ExpReward::STATUS_PENDING);
        $payload['unclaimed_count'] = (clone $pending)->count();
        $payload['unclaimed_exp'] = (int) (clone $pending)->sum('amount');

        $payload['streaks'] = $user->streaks()
            ->get()
            ->map(fn ($streak) => [
                'streak' => $streak->streak_key,
                'current' => (int) $streak->current_count,
                'longest' => (int) $streak->longest_count,
                'last_qualified_on' => $streak->last_qualified_on?->toDateString(),
            ])
            ->values()
            ->all();

        $payload['recent_rewards'] = ExpReward::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit(30)
            ->get()
            ->map(fn (ExpReward $reward) => [
                'title' => $reward->title,
                'activity' => $reward->action_key,
                'exp' => (int) $reward->amount,
                'status' => $reward->status,
                'earned_at' => $reward->created_at?->toIso8601String(),
                'claimed_at' => $reward->claimed_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return $payload;
    }

    /**
     * Published quizzes the viewer can play, plus the ones they manage.
     *
     * @return array<string, mixed>
     */
    public function quizzes(User $viewer): array
    {
        $canPlay = PermissionService::canAccessGames($viewer);
        $manageAll = PermissionService::can($viewer, PermissionCatalog::QUIZ_MANAGE);

        if (! $canPlay && ! $manageAll) {
            throw new InvalidArgumentException('You do not have access to Nexus Brain games.');
        }

        $quizzes = Quiz::query()
            ->with('owner:id,name,full_name')
            ->withCount('questions')
            ->where(function ($q) use ($viewer, $canPlay, $manageAll) {
                if ($manageAll) {
                    return;
                }

                $q->where('user_id', $viewer->id);
                if ($canPlay) {
                    $q->orWhere('status', Quiz::STATUS_PUBLISHED);
                }
            })
            ->orderByDesc('updated_at')
            ->limit(200)
            ->get();

        $sessions = QuizSession::query()
            ->whereIn('quiz_id', $quizzes->pluck('id'))
            ->where('is_preview', false)
            ->get(['id', 'quiz_id', 'mode', 'status']);

        $myAttempts = QuizSession::query()
            ->whereIn('quiz_id', $quizzes->pluck('id'))
            ->selfPaced()
            ->whereHas('players', fn ($q) => $q->where('user_id', $viewer->id))
            ->get(['id', 'quiz_id', 'status'])
            ->groupBy('quiz_id');

        return [
            'quizzes' => $quizzes->map(function (Quiz $quiz) use ($viewer, $sessions, $myAttempts) {
                $canManage = PermissionService::canManageQuiz($viewer, $quiz);
                $quizSessions = $sessions->where('quiz_id', $quiz->id);
                $mine = $myAttempts->get($quiz->id) ?? collect();

                return [
                    'id' => $quiz->id,
                    'title' => $quiz->title,
                    'description' => $quiz->description,
                    'status' => $quiz->status,
                    'owner' => $quiz->owner?->displayName(),
                    'question_count' => (int) $quiz->questions_count,
                    'self_paced_deadline' => $quiz->async_deadline_at?->toIso8601String(),
                    'you_manage_it' => $canManage,
                    'live_games_hosted' => $canManage ? $quizSessions->where('mode', QuizSession::MODE_LIVE)->count() : null,
                    'self_paced_completed' => $canManage
                        ? $quizSessions->where('mode', QuizSession::MODE_ASYNC)->where('status', QuizSession::STATUS_FINISHED)->count()
                        : null,
                    'your_attempt' => $mine->isEmpty()
                        ? null
                        : ($mine->contains('status', QuizSession::STATUS_FINISHED) ? 'completed' : 'in_progress'),
                ];
            })->values()->all(),
        ];
    }

    /**
     * For a quiz the viewer owns: its live games and self-paced results.
     *
     * @return array<string, mixed>
     */
    public function quizResults(User $viewer, int $quizId, bool $includeAnswers): array
    {
        $quiz = Quiz::query()->find($quizId);

        // Same rule as the quiz analytics screen: results are for the quiz's owner.
        if (! $quiz || (int) $quiz->user_id !== (int) $viewer->id) {
            throw new InvalidArgumentException("Quiz {$quizId} was not found, or it is not yours. Use get_quiz_session_results for a game you hosted or played.");
        }

        try {
            $history = $this->quizAnalytics->historyForQuiz($quiz, $viewer);
            $selfPaced = $this->quizAnalytics->selfPacedForQuiz($quiz, $viewer);
        } catch (AuthorizationException $e) {
            throw new InvalidArgumentException($e->getMessage());
        }

        return [
            'quiz' => $history['quiz'],
            'live_games' => array_map(
                fn (array $row) => array_diff_key($row, array_flip(['can_delete', 'host_user_id'])),
                $history['live_sessions'],
            ),
            'self_paced' => [
                'summary' => $selfPaced['summary'],
                'question_quality' => $selfPaced['question_quality'],
                'participants' => $this->players($selfPaced['participants'], $includeAnswers),
                'in_progress' => $selfPaced['in_progress'],
            ],
        ];
    }

    /**
     * One finished game: everyone's results for its host or quiz owner,
     * otherwise only the viewer's own result.
     *
     * @return array<string, mixed>
     */
    public function sessionResults(User $viewer, int $sessionId, bool $includeAnswers): array
    {
        $session = QuizSession::query()->find($sessionId);

        if (! $session) {
            throw new InvalidArgumentException("Game {$sessionId} was not found.");
        }

        try {
            $result = $this->quizAnalytics->forSession($session, $viewer);
        } catch (AuthorizationException $e) {
            throw new InvalidArgumentException("Game {$sessionId} was not found, or you did not host or play it.");
        } catch (ValidationException $e) {
            throw new InvalidArgumentException(collect($e->errors())->flatten()->first() ?? 'This game has no results.');
        }

        $result['players'] = $this->players($result['players'], $includeAnswers);
        if ($result['me']) {
            $result['me'] = $this->players([$result['me']], true)[0];
        }

        return $result;
    }

    /**
     * @param  array<int, array<string, mixed>>  $players
     * @return array<int, array<string, mixed>>
     */
    private function players(array $players, bool $includeAnswers): array
    {
        return array_map(function (array $player) use ($includeAnswers) {
            unset($player['profile_picture'], $player['profile_picture_crop'], $player['accessory_id']);

            if (! $includeAnswers) {
                unset($player['questions'], $player['power_ups']);
            }

            return $player;
        }, $players);
    }
}
