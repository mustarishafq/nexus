<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\Department;
use App\Models\DepartmentAttendanceSetting;
use App\Models\User;
use App\Services\ResourceTimeOffClient;
use App\Support\ApiTokenAuth;
use App\Support\McpUserAccess;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class McpAttendanceToolsTest extends TestCase
{
    use RefreshDatabase;

    private Department $ops;

    protected function setUp(): void
    {
        parent::setUp();

        // Monday 7 December 2026, 10:00 in Kuala Lumpur.
        Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', 'Asia/Kuala_Lumpur'));

        $this->ops = Department::query()->create(['name' => 'Ops']);

        DepartmentAttendanceSetting::query()->create([
            'department_id' => $this->ops->id,
            'enabled' => true,
            'timezone' => 'Asia/Kuala_Lumpur',
            'grace_period_minutes' => 0,
            'require_early_clock_out_reason' => false,
            'require_late_clock_in_reason' => false,
            'allow_outside_shift_hours' => true,
            'overtime_enabled' => false,
            'standard_hours_per_day' => 8,
            'overtime_threshold_minutes' => 0,
            'shifts' => [[
                'name' => 'Office',
                'days_of_week' => [1, 2, 3, 4, 5],
                'start_time' => '09:00',
                'end_time' => '18:00',
                'crosses_midnight' => false,
            ]],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_attendance_tools_are_listed_for_mcp_readers(): void
    {
        $reader = User::factory()->create(['is_approved' => true, 'mcp_access' => McpUserAccess::READ]);

        $names = collect(
            $this->withToken(ApiTokenAuth::issueToken($reader))
                ->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
                ->json('result.tools')
        )->pluck('name');

        $this->assertTrue($names->contains('get_attendance_summary'));
        $this->assertTrue($names->contains('get_attendance_records'));
    }

    public function test_daily_summary_shows_present_late_on_leave_and_missing(): void
    {
        $admin = $this->admin();
        $present = $this->employee('Aina');
        $late = $this->employee('Badrul');
        $missing = $this->employee('Chong');
        $onLeave = $this->employee('Devi');

        $this->mock(ResourceTimeOffClient::class)
            ->shouldReceive('onLeaveNexusUserIds')
            ->andReturn([(string) $onLeave->id => true]);

        $this->clock($present, 'clock_in', '2026-12-07 08:55:00');
        $this->clock($late, 'clock_in', '2026-12-07 09:20:00', [
            'is_late' => true,
            'late_minutes' => 20,
            'late_clock_in_reason' => 'Traffic jam on the highway',
        ]);

        $output = $this->callTool($admin, 'get_attendance_summary', []);

        $this->assertSame('2026-12-07', $output['date_from']);
        $this->assertSame('all', $output['scope']);
        $this->assertSame(4, $output['totals']['employees']);
        $this->assertSame(2, $output['totals']['present']);
        $this->assertSame(1, $output['totals']['late']);
        $this->assertSame(1, $output['totals']['on_leave']);
        $this->assertSame(1, $output['totals']['not_clocked_in']);

        $byName = collect($output['people'])->keyBy('name');
        $this->assertSame('not_clocked_in', $output['people'][0]['status']);
        $this->assertSame('not_clocked_in', $byName['Chong']['status']);
        $this->assertSame('09:00', $byName['Chong']['shift_start']);
        $this->assertSame('late', $byName['Badrul']['status']);
        $this->assertSame(20, $byName['Badrul']['late_minutes']);
        $this->assertSame('Traffic jam on the highway', $byName['Badrul']['late_reason']);
        $this->assertSame('present', $byName['Aina']['status']);
        $this->assertSame('on_leave', $byName['Devi']['status']);
    }

    public function test_range_summary_counts_late_days_and_skips_weekends(): void
    {
        $admin = $this->admin();
        $employee = $this->employee('Aina');

        $this->clock($employee, 'clock_in', '2026-12-01 09:10:00', ['is_late' => true, 'late_minutes' => 10]);
        $this->clock($employee, 'clock_in', '2026-12-02 08:50:00');

        // Tuesday 1 to Monday 7 December: five weekdays.
        $output = $this->callTool($admin, 'get_attendance_summary', [
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-07',
            'department' => 'ops',
        ]);

        $person = $output['people'][0];
        $this->assertSame('Ops', $output['department']);
        $this->assertSame(5, $person['scheduled_days']);
        $this->assertSame(2, $person['days_present']);
        $this->assertSame(1, $person['late_count']);
        $this->assertSame(10, $person['late_minutes_total']);
        $this->assertSame(['2026-12-03', '2026-12-04', '2026-12-07'], $person['dates_without_clock_in']);
    }

    public function test_non_manager_only_sees_their_own_attendance(): void
    {
        $member = $this->employee('Aina', ['mcp_access' => McpUserAccess::READ]);
        $other = $this->employee('Badrul');

        $this->clock($member, 'clock_in', '2026-12-07 08:55:00');
        $this->clock($other, 'clock_in', '2026-12-07 08:58:00');

        $summary = $this->callTool($member, 'get_attendance_summary', []);
        $this->assertSame('self', $summary['scope']);
        $this->assertSame(['Aina'], collect($summary['people'])->pluck('name')->all());

        $records = $this->callTool($member, 'get_attendance_records', []);
        $this->assertSame(1, $records['total']);
        $this->assertSame($member->id, $records['records'][0]['user']['id']);

        $denied = $this->postTool($member, 'get_attendance_records', ['user' => (string) $other->id]);
        $denied->assertJsonPath('result.isError', true);
    }

    public function test_records_filter_by_user_and_type(): void
    {
        $admin = $this->admin();
        $employee = $this->employee('Aina');
        $this->employee('Badrul');

        $this->clock($employee, 'clock_in', '2026-12-07 08:55:00');
        $this->clock($employee, 'clock_out', '2026-12-07 09:30:00', ['is_early_leave' => true, 'early_leave_minutes' => 510]);

        $output = $this->callTool($admin, 'get_attendance_records', [
            'user' => $employee->email,
            'type' => 'clock_out',
        ]);

        $this->assertSame(1, $output['total']);
        $this->assertSame('clock_out', $output['records'][0]['type']);
        $this->assertTrue($output['records'][0]['is_early_leave']);
        $this->assertSame('Ops', $output['records'][0]['user']['department']);
    }

    public function test_range_longer_than_31_days_is_rejected(): void
    {
        $response = $this->postTool($this->admin(), 'get_attendance_summary', [
            'date_from' => '2026-10-01',
            'date_to' => '2026-12-07',
        ]);

        $response->assertJsonPath('result.isError', true);
        $this->assertStringContainsString('at most 31 days', $response->json('result.content.0.text'));
    }

    private function admin(): User
    {
        return User::factory()->create([
            'is_approved' => true,
            'role' => 'admin',
            'mcp_access' => McpUserAccess::READ,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function employee(string $name, array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'is_approved' => true,
            'role' => 'user',
            'name' => $name,
            'full_name' => $name,
            'department_id' => $this->ops->id,
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $policy
     */
    private function clock(User $user, string $type, string $localTime, array $policy = []): void
    {
        AttendanceRecord::query()->create([
            'user_id' => $user->id,
            'type' => $type,
            'photo_url' => 'https://example.test/photo.jpg',
            'captured_at' => Carbon::parse($localTime, 'Asia/Kuala_Lumpur'),
            'metadata' => $policy === [] ? [] : ['policy' => $policy],
        ]);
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
