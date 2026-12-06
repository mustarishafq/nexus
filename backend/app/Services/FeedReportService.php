<?php

namespace App\Services;

use App\Models\Broadcast;
use App\Models\Post;
use App\Models\PostComment;
use App\Models\PostPoll;
use App\Models\PostView;
use App\Models\User;
use App\Support\BroadcastAudience;
use App\Support\PermissionCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Read-only feed posts and announcements for the MCP tools, with the feed
 * screen's rules: Post::visibleTo for posts, BroadcastAudience for
 * announcements, and "seen by" lists only for the author or feed moderators.
 */
class FeedReportService
{
    public const MAX_RANGE_DAYS = 92;

    public const MAX_LIMIT = 100;

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function resolveRange(?string $from, ?string $to, int $defaultDays = 7): array
    {
        $tz = (string) config('app.timezone');
        $today = CarbonImmutable::now($tz)->startOfDay();

        try {
            $end = $to ? CarbonImmutable::parse($to, $tz)->startOfDay() : $today;
            $start = $from ? CarbonImmutable::parse($from, $tz)->startOfDay() : $end->subDays($defaultDays - 1);
        } catch (\Throwable) {
            throw new InvalidArgumentException('Dates must be in YYYY-MM-DD format.');
        }

        if ($end->lt($start)) {
            throw new InvalidArgumentException('date_to must be on or after date_from.');
        }

        if ($start->diffInDays($end) + 1 > self::MAX_RANGE_DAYS) {
            throw new InvalidArgumentException('The date range can be at most '.self::MAX_RANGE_DAYS.' days.');
        }

        return [$start, $end];
    }

    public function canModerate(User $viewer): bool
    {
        return PermissionService::can($viewer, PermissionCatalog::FEED_MODERATE);
    }

    /**
     * @return array<string, mixed>
     */
    public function posts(
        User $viewer,
        CarbonImmutable $start,
        CarbonImmutable $end,
        ?User $author = null,
        ?string $term = null,
        string $sort = 'recent',
        int $limit = 30,
        int $offset = 0,
    ): array {
        $query = Post::query()
            ->visibleTo($viewer)
            ->whereNull('posts.deleted_at')
            ->whereBetween('created_at', [$start, $end->endOfDay()])
            ->with(['author:id,name,full_name,department_id', 'author.department:id,name', 'reactions:id,post_id,reaction', 'polls.options', 'polls.votes'])
            ->withCount(['comments', 'reactions', 'views', 'reaches']);

        if ($author) {
            $query->where('author_user_id', $author->id);
        }

        $term = trim((string) $term);
        if ($term !== '') {
            $query->whereRaw('LOWER(body) LIKE ?', ['%'.mb_strtolower($term).'%']);
        }

        $total = (clone $query)->count();

        if ($sort === 'engagement') {
            $query->orderByRaw('(reactions_count + comments_count) DESC');
        }

        $posts = $query->orderByDesc('created_at')->orderByDesc('id')->offset($offset)->limit($limit)->get();

        return [
            'date_from' => $start->toDateString(),
            'date_to' => $end->toDateString(),
            'timezone' => (string) config('app.timezone'),
            'sort' => $sort,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'has_more' => $offset + $posts->count() < $total,
            'posts' => $posts->map(fn (Post $post) => $this->postSummary($post, $viewer, 600))->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function post(User $viewer, int $postId): array
    {
        $post = Post::query()
            ->visibleTo($viewer)
            ->whereNull('posts.deleted_at')
            ->with(['author:id,name,full_name,department_id', 'author.department:id,name', 'reactions:id,post_id,reaction', 'polls.options', 'polls.votes'])
            ->withCount(['comments', 'reactions', 'views', 'reaches'])
            ->find($postId);

        if (! $post) {
            throw new InvalidArgumentException("Post {$postId} was not found, or you cannot see it.");
        }

        $payload = $this->postSummary($post, $viewer, null);

        $payload['comments'] = $post->comments()
            ->with('author:id,name,full_name')
            ->orderBy('created_at')
            ->limit(200)
            ->get()
            ->map(fn (PostComment $comment) => [
                'id' => $comment->id,
                'reply_to' => $comment->parent_comment_id,
                'author' => $comment->author ? ($comment->author->full_name ?: $comment->author->name) : null,
                'body' => $comment->body,
                'has_attachment' => filled($comment->attachment_url),
                'created_at' => $comment->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $canSeeInsights = (int) $post->author_user_id === (int) $viewer->id || $this->canModerate($viewer);
        $payload['seen_by'] = $canSeeInsights
            ? PostView::query()
                ->where('post_id', $post->id)
                ->with('user:id,name,full_name')
                ->orderByDesc('seen_at')
                ->limit(200)
                ->get()
                ->map(fn (PostView $view) => [
                    'name' => $view->user ? ($view->user->full_name ?: $view->user->name) : null,
                    'seen_at' => $view->seen_at?->toIso8601String(),
                ])
                ->values()
                ->all()
            : null;

        if (! $canSeeInsights) {
            $payload['seen_by_note'] = 'Only the author or a feed moderator can see who has seen this post.';
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    public function announcements(
        User $viewer,
        bool $activeOnly,
        CarbonImmutable $start,
        CarbonImmutable $end,
        int $limit = 50,
    ): array {
        // Notices an application raises for one person (e.g. a letter to sign) are not announcements.
        $query = Broadcast::query()->whereNull('application_id');
        $query = BroadcastAudience::scopeVisibleToUser($query, $viewer);

        if ($activeOnly) {
            $query->active();
        } else {
            $query->whereBetween('created_at', [$start, $end->endOfDay()]);
        }

        $total = (clone $query)->count();
        $tz = (string) config('app.timezone');
        $activeIds = (clone $query)->active()->pluck('id')->flip();

        return [
            'active_only' => $activeOnly,
            'date_from' => $activeOnly ? null : $start->toDateString(),
            'date_to' => $activeOnly ? null : $end->toDateString(),
            'total' => $total,
            'announcements' => $query
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit($limit)
                ->get()
                ->map(fn (Broadcast $b) => [
                    'id' => $b->id,
                    'title' => $b->title,
                    'message' => $b->message,
                    'priority' => $b->priority ?? 'medium',
                    'audience' => $b->audience_type,
                    'action_url' => $b->action_url,
                    'action_label' => $b->action_label,
                    'is_active' => $activeIds->has($b->id),
                    'starts_at' => $b->broadcast_starts_at?->copy()->timezone($tz)->toIso8601String(),
                    'ends_at' => $b->broadcast_ends_at?->copy()->timezone($tz)->toIso8601String(),
                    'created_at' => $b->created_at?->copy()->timezone($tz)->toIso8601String(),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function postSummary(Post $post, User $viewer, ?int $bodyLimit): array
    {
        $isAuthor = (int) $post->author_user_id === (int) $viewer->id;

        return [
            'id' => $post->id,
            'author' => $post->author ? ($post->author->full_name ?: $post->author->name) : null,
            'author_department' => $post->author?->department?->name,
            'body' => $bodyLimit ? Str::limit((string) $post->body, $bodyLimit) : $post->body,
            'status' => $post->approval_status ?? Post::APPROVAL_APPROVED,
            'created_at' => $post->created_at?->copy()->timezone((string) config('app.timezone'))->toIso8601String(),
            'edited' => filled($post->edited_at),
            'image_count' => count($post->resolvedImageUrls()),
            'reactions_count' => (int) $post->reactions_count,
            'reaction_counts' => $post->reactions->countBy('reaction')->all(),
            'comments_count' => (int) $post->comments_count,
            'seen_count' => (int) $post->views_count,
            'reach_count' => (int) $post->reaches_count,
            'polls' => $post->polls->map(fn (PostPoll $poll) => $this->poll($poll, $viewer, $isAuthor))->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function poll(PostPoll $poll, User $viewer, bool $isAuthor): array
    {
        $votes = $poll->votes;
        $voters = $votes->pluck('user_id')->unique()->count();
        $counts = $votes->groupBy('post_poll_option_id')->map->count();
        $hasVoted = $votes->contains(fn ($vote) => (int) $vote->user_id === (int) $viewer->id);

        // Same rule as the feed: a quiz answer shows only to its author and to people who voted.
        $revealCorrect = (bool) $poll->is_qna && ($hasVoted || $isAuthor);

        return [
            'is_quiz' => (bool) $poll->is_qna,
            'allow_multiple' => (bool) $poll->allow_multiple,
            'voters' => $voters,
            'options' => $poll->options->map(fn ($option) => [
                'label' => $option->label,
                'votes' => (int) ($counts[$option->id] ?? 0),
                'percent' => $voters > 0 ? (int) round((($counts[$option->id] ?? 0) / $voters) * 100) : 0,
                'is_correct' => $revealCorrect ? (int) $poll->correct_option_id === (int) $option->id : null,
            ])->values()->all(),
        ];
    }
}
