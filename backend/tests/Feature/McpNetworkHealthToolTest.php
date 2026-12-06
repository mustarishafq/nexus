<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\NetworkHealthAlert;
use App\Models\NetworkHealthLog;
use App\Models\User;
use App\Support\ApiTokenAuth;
use App\Support\McpUserAccess;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class McpNetworkHealthToolTest extends TestCase
{
    use RefreshDatabase;

    private User $fast;

    private User $slow;

    private Department $ops;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', 'Asia/Kuala_Lumpur'));

        $this->ops = Department::query()->create(['name' => 'Ops']);
        $this->fast = $this->staff('Fast');
        $this->slow = $this->staff('Slow', ['department_id' => $this->ops->id]);

        $this->test($this->fast, '2026-12-06 09:00', 20, 100, 50);
        $this->test($this->fast, '2026-12-07 09:00', 30, 80, 40);
        $slowLog = $this->test($this->slow, '2026-12-07 09:30', 400, 2, 1, '203.0.113.9');
        $this->test($this->slow, '2026-11-01 09:00', 500, 1, 1);

        NetworkHealthAlert::query()->create([
            'network_health_log_id' => $slowLog->id,
            'user_id' => $this->slow->id,
            'alert_type' => 'latency',
            'metric_value' => 400,
            'threshold_value' => 200,
            'status' => 'active',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_tool_is_listed(): void
    {
        $names = collect(
            $this->withToken(ApiTokenAuth::issueToken($this->fast))
                ->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
                ->json('result.tools')
        )->pluck('name');

        $this->assertTrue($names->contains('get_network_health'));
    }

    public function test_network_admin_sees_everyone_and_the_slowest_staff(): void
    {
        $admin = $this->staff('Admin', ['role' => 'admin']);

        $output = $this->callTool($admin, []);

        $this->assertSame('all', $output['scope']);
        $this->assertSame('2026-12-01', $output['date_from']);
        $this->assertSame(3, $output['summary']['tests']);
        $this->assertSame(2, $output['summary']['users_tested']);
        $this->assertSame('Slow', $output['slowest_latency'][0]['user']);
        $this->assertEquals(400, $output['slowest_latency'][0]['avg_latency_ms']);
        $this->assertSame('Slow', $output['lowest_download'][0]['user']);
        $this->assertSame('latency', $output['active_alerts'][0]['type']);
        $this->assertCount(2, $output['daily']);
        $this->assertStringNotContainsString('203.0.113.9', json_encode($output));

        $ops = $this->callTool($admin, ['department' => 'Ops']);
        $this->assertSame(1, $ops['summary']['tests']);
    }

    public function test_staff_see_only_their_own_tests_and_alerts(): void
    {
        $output = $this->callTool($this->fast, []);

        $this->assertSame('self', $output['scope']);
        $this->assertSame(2, $output['summary']['tests']);
        $this->assertEquals(25, $output['summary']['avg_latency_ms']);
        $this->assertSame([], $output['active_alerts']);
        $this->assertArrayNotHasKey('slowest_latency', $output);

        $this->postTool($this->fast, ['user' => 'Slow'])->assertJsonPath('result.isError', true);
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

    private function test(User $user, string $at, int $latency, float $down, float $up, string $ip = '198.51.100.1'): NetworkHealthLog
    {
        return NetworkHealthLog::query()->create([
            'user_id' => $user->id,
            'latency_ms' => $latency,
            'download_mbps' => $down,
            'upload_mbps' => $up,
            'browser' => 'Chrome',
            'operating_system' => 'macOS',
            'device_type' => 'desktop',
            'ip_address' => $ip,
            'tested_at' => Carbon::parse($at, 'Asia/Kuala_Lumpur'),
        ]);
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
                'params' => ['name' => 'get_network_health', 'arguments' => (object) $arguments],
            ]);
    }
}
