<?php

namespace Tests\Feature;

use App\Models\Broadcast;
use App\Models\Department;
use App\Models\Post;
use App\Models\PostComment;
use App\Models\PostPoll;
use App\Models\PostReaction;
use App\Models\PostView;
use App\Models\User;
use App\Support\ApiTokenAuth;
use App\Support\McpUserAccess;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class McpFeedToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    private User $reader;

    private Department $finance;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', 'Asia/Kuala_Lumpur'));

        $this->finance = Department::query()->create(['name' => 'Finance']);
        $this->author = $this->staff('Aina');
        $this->reader = $this->staff('Rizal');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_feed_tools_are_listed_for_mcp_readers(): void
    {
        $names = collect(
            $this->withToken(ApiTokenAuth::issueToken($this->reader))
                ->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
                ->json('result.tools')
        )->pluck('name');

        foreach (['list_feed_posts', 'get_feed_post', 'list_announcements'] as $tool) {
            $this->assertTrue($names->contains($tool), "{$tool} is not listed");
        }
    }

    public function test_lists_recent_approved_posts_and_sorts_by_engagement(): void
    {
        $quiet = $this->feedPost($this->author, 'Quiet update', '2026-12-06 09:00');
        $popular = $this->feedPost($this->reader, 'Team lunch photos', '2026-12-05 12:00');
        $this->feedPost($this->author, 'Last month', '2026-11-01 09:00');
        $this->feedPost($this->reader, 'Waiting for approval', '2026-12-06 10:00', Post::APPROVAL_PENDING);
        $this->feedPost($this->author, 'Deleted', '2026-12-06 11:00')->delete();

        PostReaction::query()->create(['post_id' => $popular->id, 'user_id' => $this->author->id, 'reaction' => '👍']);
        PostReaction::query()->create(['post_id' => $popular->id, 'user_id' => $this->reader->id, 'reaction' => '❤️']);

        $recent = $this->callTool($this->author, 'list_feed_posts', []);
        $this->assertSame('2026-12-01', $recent['date_from']);
        $this->assertSame(['Quiet update', 'Team lunch photos'], collect($recent['posts'])->pluck('body')->all());

        $byEngagement = $this->callTool($this->author, 'list_feed_posts', ['sort' => 'engagement']);
        $this->assertSame([$popular->id, $quiet->id], collect($byEngagement['posts'])->pluck('id')->all());
        $this->assertSame(2, $byEngagement['posts'][0]['reactions_count']);

        $moderator = $this->staff('Mod', ['role' => 'admin']);
        $all = $this->callTool($moderator, 'list_feed_posts', []);
        $this->assertContains('Waiting for approval', collect($all['posts'])->pluck('body')->all());
        $this->assertNotContains('Deleted', collect($all['posts'])->pluck('body')->all());
    }

    public function test_filters_by_author_and_text(): void
    {
        $this->feedPost($this->author, 'Quarterly results are in', '2026-12-06 09:00');
        $this->feedPost($this->reader, 'Quarterly planning', '2026-12-06 10:00');

        $output = $this->callTool($this->reader, 'list_feed_posts', ['author' => 'Aina', 'q' => 'quarterly']);

        $this->assertSame(['Quarterly results are in'], collect($output['posts'])->pluck('body')->all());
    }

    public function test_get_post_returns_comments_and_seen_by_only_for_the_author(): void
    {
        $post = $this->feedPost($this->author, 'Please read the new policy', '2026-12-06 09:00');
        PostComment::query()->create(['post_id' => $post->id, 'author_user_id' => $this->reader->id, 'body' => 'Noted, thanks']);
        PostView::query()->create(['post_id' => $post->id, 'user_id' => $this->reader->id, 'seen_at' => now()]);

        $asAuthor = $this->callTool($this->author, 'get_feed_post', ['post_id' => $post->id]);
        $this->assertSame('Noted, thanks', $asAuthor['comments'][0]['body']);
        $this->assertSame('Rizal', $asAuthor['comments'][0]['author']);
        $this->assertSame(['Rizal'], collect($asAuthor['seen_by'])->pluck('name')->all());

        $asReader = $this->callTool($this->reader, 'get_feed_post', ['post_id' => $post->id]);
        $this->assertNull($asReader['seen_by']);
        $this->assertSame(1, $asReader['seen_count']);
    }

    public function test_quiz_answer_is_hidden_until_the_viewer_votes(): void
    {
        $post = $this->feedPost($this->author, 'Quiz time', '2026-12-06 09:00');
        $poll = PostPoll::query()->create(['post_id' => $post->id, 'sort_order' => 0, 'is_qna' => true]);
        $right = $poll->options()->create(['label' => 'Kuala Lumpur', 'sort_order' => 0]);
        $poll->options()->create(['label' => 'Putrajaya', 'sort_order' => 1]);
        $poll->update(['correct_option_id' => $right->id]);

        $before = $this->callTool($this->reader, 'get_feed_post', ['post_id' => $post->id]);
        $this->assertNull($before['polls'][0]['options'][0]['is_correct']);

        $poll->votes()->create(['post_poll_option_id' => $right->id, 'user_id' => $this->reader->id]);

        $after = $this->callTool($this->reader, 'get_feed_post', ['post_id' => $post->id]);
        $this->assertTrue($after['polls'][0]['options'][0]['is_correct']);
        $this->assertSame(1, $after['polls'][0]['voters']);
    }

    public function test_pending_post_of_someone_else_is_not_found(): void
    {
        $pending = $this->feedPost($this->author, 'Draft', '2026-12-06 09:00', Post::APPROVAL_PENDING);

        $this->postTool($this->reader, 'get_feed_post', ['post_id' => $pending->id])
            ->assertJsonPath('result.isError', true);
    }

    public function test_announcements_follow_their_audience(): void
    {
        $this->broadcast('Office closed on Friday', Broadcast::AUDIENCE_ALL);
        $this->broadcast('Finance month-end', Broadcast::AUDIENCE_DEPARTMENT)
            ->assignedDepartments()->attach($this->finance->id);
        $this->broadcast('Old notice', Broadcast::AUDIENCE_ALL, ['broadcast_ends_at' => now()->subDay()]);

        $financeStaff = $this->staff('Faiz', ['department_id' => $this->finance->id]);

        $this->assertSame(
            ['Office closed on Friday'],
            collect($this->callTool($this->reader, 'list_announcements', [])['announcements'])->pluck('title')->all()
        );
        $this->assertEqualsCanonicalizing(
            ['Office closed on Friday', 'Finance month-end'],
            collect($this->callTool($financeStaff, 'list_announcements', [])['announcements'])->pluck('title')->all()
        );

        $history = $this->callTool($this->reader, 'list_announcements', ['active_only' => false]);
        $titles = collect($history['announcements'])->keyBy('title');
        $this->assertTrue($titles->has('Old notice'));
        $this->assertFalse($titles['Old notice']['is_active']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function staff(string $name, array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'is_approved' => true,
            'role' => 'user',
            'name' => $name,
            'full_name' => $name,
            'mcp_access' => McpUserAccess::READ,
        ], $attributes));
    }

    private function feedPost(User $author, string $body, string $at, string $status = Post::APPROVAL_APPROVED): Post
    {
        $post = Post::query()->create([
            'author_user_id' => $author->id,
            'body' => $body,
            'approval_status' => $status,
        ]);

        $time = Carbon::parse($at, 'Asia/Kuala_Lumpur');
        $post->forceFill(['created_at' => $time, 'updated_at' => $time])->save();

        return $post;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function broadcast(string $title, string $audience, array $attributes = []): Broadcast
    {
        return Broadcast::query()->create(array_merge([
            'title' => $title,
            'message' => $title.'.',
            'priority' => 'medium',
            'audience_type' => $audience,
        ], $attributes));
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
