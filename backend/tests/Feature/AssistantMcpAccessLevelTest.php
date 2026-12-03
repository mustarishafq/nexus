<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\User;
use App\Models\UserSystemAccess;
use App\Support\McpUserAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AssistantMcpAccessLevelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        McpUserAccess::resetOverrideCache();
    }

    private function makeUserAndApp(string $mcp, string $assistant): array
    {
        $user = User::factory()->create([
            'is_approved' => true,
            'role' => 'user',
            'mcp_access' => $mcp,
            'assistant_access' => $assistant,
        ]);
        $application = Application::factory()->create([
            'slug' => 'nxsmn',
            'mcp_enabled' => true,
            'visibility' => 'public',
            'is_enabled' => true,
        ]);
        UserSystemAccess::query()->create(['user_email' => $user->email])
            ->allowedApplications()->attach($application->id);

        return [$user, $application];
    }

    public function test_mcp_default_write_enables_assistant_write(): void
    {
        [$user, $app] = $this->makeUserAndApp(McpUserAccess::BOTH, McpUserAccess::READ);

        $this->assertSame(
            ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],
            McpUserAccess::assistantHttpMethodsForApplication($user, $app)
        );
    }

    public function test_per_app_full_override_enables_assistant_write(): void
    {
        [$user, $app] = $this->makeUserAndApp(McpUserAccess::READ, McpUserAccess::READ);
        McpUserAccess::syncApplicationOverrides($user, [
            ['application_id' => $app->id, 'mcp_access' => McpUserAccess::BOTH],
        ]);

        $this->assertTrue(McpUserAccess::canAssistantWriteForApplication($user, $app));
    }

    public function test_per_app_read_override_restricts_assistant_to_get(): void
    {
        [$user, $app] = $this->makeUserAndApp(McpUserAccess::BOTH, McpUserAccess::BOTH);
        McpUserAccess::syncApplicationOverrides($user, [
            ['application_id' => $app->id, 'mcp_access' => McpUserAccess::READ],
        ]);

        $this->assertSame(['GET'], McpUserAccess::assistantHttpMethodsForApplication($user, $app));
    }

    public function test_read_only_everywhere_stays_read_only(): void
    {
        [$user, $app] = $this->makeUserAndApp(McpUserAccess::READ, McpUserAccess::READ);

        $this->assertSame(['GET'], McpUserAccess::assistantHttpMethodsForApplication($user, $app));
    }

    public function test_assistant_none_still_disables_assistant(): void
    {
        [$user, $app] = $this->makeUserAndApp(McpUserAccess::BOTH, McpUserAccess::NONE);

        $this->assertSame([], McpUserAccess::assistantHttpMethodsForApplication($user, $app));
    }
}
