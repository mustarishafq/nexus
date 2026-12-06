<?php

namespace App\Services\Mcp\Tools;

use App\Models\User;
use App\Services\FeedReportService;
use App\Services\Mcp\McpJsonSchema;
use App\Services\Mcp\McpTool;
use App\Support\McpLookup;

class ListFeedPostsTool implements McpTool
{
    public function __construct(private FeedReportService $feed) {}

    public function name(): string
    {
        return 'list_feed_posts';
    }

    public function description(): string
    {
        return 'Nexus Brain feed posts between two dates (default the last 7 days, Malaysia time), newest first or by '
            .'engagement (reactions + comments). Each post has its author, text, reactions by type, comments, seen and '
            .'reach counts and poll results. Feed moderators also see posts waiting for approval. '
            .'Use get_feed_post with an id for the comments.';
    }

    public function inputSchema(): array
    {
        return McpJsonSchema::object(
            properties: [
                'date_from' => ['type' => 'string', 'description' => 'First day, YYYY-MM-DD. Default 6 days before date_to.'],
                'date_to' => ['type' => 'string', 'description' => 'Last day, YYYY-MM-DD. Default today. At most 92 days.'],
                'author' => ['type' => 'string', 'description' => 'Author user id, email or full name.'],
                'q' => ['type' => 'string', 'description' => 'Text in the post.'],
                'sort' => ['type' => 'string', 'enum' => ['recent', 'engagement'], 'default' => 'recent'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => FeedReportService::MAX_LIMIT, 'default' => 30],
                'offset' => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
            ],
        );
    }

    public function call(User $user, array $arguments): array
    {
        [$start, $end] = $this->feed->resolveRange($arguments['date_from'] ?? null, $arguments['date_to'] ?? null);

        return $this->feed->posts(
            $user,
            $start,
            $end,
            ! empty($arguments['author']) ? McpLookup::user((string) $arguments['author']) : null,
            isset($arguments['q']) ? (string) $arguments['q'] : null,
            ($arguments['sort'] ?? 'recent') === 'engagement' ? 'engagement' : 'recent',
            max(1, min(FeedReportService::MAX_LIMIT, (int) ($arguments['limit'] ?? 30))),
            max(0, (int) ($arguments['offset'] ?? 0)),
        );
    }
}
