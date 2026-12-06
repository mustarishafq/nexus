<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Application;
use App\Models\User;
use App\Support\ApiTokenAuth;
use App\Support\McpUserAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class McpApplicationUsageStatsTest extends TestCase
{
    use RefreshDatabase;

    public function test_tool_is_listed_for_users_with_mcp_read_access(): void
    {
        $reader = User::factory()->create(['is_approved' => true, 'mcp_access' => McpUserAccess::READ]);
        $writer = User::factory()->create(['is_approved' => true, 'mcp_access' => McpUserAccess::WRITE]);

        $this->assertContains('get_application_usage_stats', $this->toolNames($reader));
        $this->assertNotContains('get_application_usage_stats', $this->toolNames($writer));
    }

    public function test_admin_gets_wau_and_mau_for_all_applications(): void
    {
        $admin = User::factory()->create([
            'is_approved' => true,
            'role' => 'admin',
            'mcp_access' => McpUserAccess::READ,
        ]);
        $other = User::factory()->create(['is_approved' => true]);
        Application::factory()->create(['slug' => 'nxsmn', 'visibility' => 'public', 'is_enabled' => true]);
        Application::factory()->create(['slug' => 'fms', 'visibility' => 'public', 'is_enabled' => true]);

        $this->createLaunch($admin, 'nxsmn', now()->subDays(2));
        $this->createLaunch($other, 'fms', now()->subDays(20));

        $output = $this->callTool($admin, []);

        $this->assertSame('overall', $output['scope']);
        $this->assertSame(1, $output['wau']);
        $this->assertSame(2, $output['mau']);
        $this->assertArrayNotHasKey('users', $output);
        $this->assertCount(2, $output['by_application']);
    }

    public function test_slug_scopes_to_one_application_and_users_are_optional(): void
    {
        $admin = User::factory()->create([
            'is_approved' => true,
            'role' => 'admin',
            'mcp_access' => McpUserAccess::READ,
        ]);
        Application::factory()->create(['slug' => 'nxsmn', 'visibility' => 'public', 'is_enabled' => true]);
        Application::factory()->create(['slug' => 'fms', 'visibility' => 'public', 'is_enabled' => true]);

        $this->createLaunch($admin, 'nxsmn', now()->subDays(2));

        $output = $this->callTool($admin, ['slug' => 'fms', 'include_users' => true]);

        $this->assertSame('application', $output['scope']);
        $this->assertSame('fms', $output['application']['slug']);
        $this->assertSame(0, $output['wau']);
        $this->assertSame([], $output['users']['wau']);
    }

    public function test_non_manager_only_sees_applications_they_created(): void
    {
        $member = User::factory()->create([
            'is_approved' => true,
            'role' => 'user',
            'mcp_access' => McpUserAccess::READ,
        ]);
        Application::factory()->create(['slug' => 'mine', 'created_by_user_id' => $member->id]);
        Application::factory()->create(['slug' => 'theirs']);

        $this->assertSame('mine', $this->callTool($member, ['slug' => 'mine'])['application']['slug']);

        $response = $this->postTool($member, ['slug' => 'theirs']);
        $response->assertJsonPath('result.isError', true);
        $this->assertStringContainsString('cannot view its usage', $response->json('result.content.0.text'));
    }

    public function test_usage_stats_endpoint_still_returns_the_same_payload(): void
    {
        $admin = User::factory()->create(['is_approved' => true, 'role' => 'admin']);
        $app = Application::factory()->create(['slug' => 'nxsmn', 'visibility' => 'public', 'is_enabled' => true]);
        $this->createLaunch($admin, 'nxsmn', now()->subDays(2));

        $this->withToken(ApiTokenAuth::issueToken($admin))
            ->getJson('/api/applications/usage-stats')
            ->assertOk()
            ->assertJsonPath('scope', 'overall')
            ->assertJsonPath('wau', 1)
            ->assertJsonPath('users.wau.0.user_id', (string) $admin->id);

        $this->withToken(ApiTokenAuth::issueToken($admin))
            ->getJson('/api/applications/usage-stats?application_id='.$app->id)
            ->assertOk()
            ->assertJsonPath('scope', 'application')
            ->assertJsonPath('application.slug', 'nxsmn');
    }

    /**
     * @return array<int, string>
     */
    private function toolNames(User $user): array
    {
        return collect(
            $this->withToken(ApiTokenAuth::issueToken($user))
                ->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
                ->assertOk()
                ->json('result.tools')
        )->pluck('name')->all();
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function callTool(User $user, array $arguments): array
    {
        $response = $this->postTool($user, $arguments)
            ->assertOk()
            ->assertJsonPath('result.isError', false);

        return json_decode($response->json('result.content.0.text'), true);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function postTool(User $user, array $arguments)
    {
        return $this->withToken(ApiTokenAuth::issueToken($user))
            ->postJson('/api/mcp', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/call',
                'params' => ['name' => 'get_application_usage_stats', 'arguments' => (object) $arguments],
            ]);
    }

    private function createLaunch(User $user, string $slug, $at): void
    {
        $log = ActivityLog::create([
            'user_id' => (string) $user->id,
            'user_name' => $user->name,
            'system_id' => $slug,
            'action' => 'login',
            'description' => 'Launch',
        ]);

        $log->forceFill(['created_at' => $at, 'updated_at' => $at])->save();
    }
}
