<?php

namespace App\Services\Mcp\Tools;

use App\Models\User;
use App\Services\FeedReportService;
use App\Services\Mcp\McpJsonSchema;
use App\Services\Mcp\McpTool;

class GetFeedPostTool implements McpTool
{
    public function __construct(private FeedReportService $feed) {}

    public function name(): string
    {
        return 'get_feed_post';
    }

    public function description(): string
    {
        return 'One Nexus Brain feed post in full, with its comments and replies and poll results. '
            .'The author and feed moderators also get who has seen it.';
    }

    public function inputSchema(): array
    {
        return McpJsonSchema::object(
            properties: [
                'post_id' => ['type' => 'integer', 'description' => 'Post id from list_feed_posts.'],
            ],
            required: ['post_id'],
        );
    }

    public function call(User $user, array $arguments): array
    {
        return $this->feed->post($user, (int) ($arguments['post_id'] ?? 0));
    }
}
