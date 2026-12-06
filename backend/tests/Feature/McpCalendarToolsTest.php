<?php

namespace Tests\Feature;

use App\Models\CalendarEvent;
use App\Models\CalendarEventAttendance;
use App\Models\User;
use App\Support\ApiTokenAuth;
use App\Support\McpUserAccess;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class McpCalendarToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $organiser;

    private User $guest;

    private User $outsider;

    private CalendarEvent $townHall;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', 'Asia/Kuala_Lumpur'));

        $this->organiser = $this->staff('Olivia', 'olivia@example.com');
        $this->guest = $this->staff('Ghani', 'ghani@example.com');
        $this->outsider = $this->staff('Omar', 'omar@example.com');
        $absent = $this->staff('Aisyah', 'aisyah@example.com');

        $this->townHall = $this->event('Town Hall', '2026-12-08 14:00', $this->organiser->email, [
            $this->guest->email,
            $absent->email,
        ]);
        $this->event('Board meeting', '2026-12-09 09:00', 'someone@example.com', []);
        $this->event('Old planning', '2026-11-01 09:00', $this->organiser->email, [$this->guest->email]);

        CalendarEventAttendance::query()->create([
            'calendar_event_id' => $this->townHall->id,
            'email' => $this->guest->email,
            'user_id' => $this->guest->id,
            'display_name' => 'Ghani',
            'source' => 'qr',
            'checked_in_at' => Carbon::parse('2026-12-08 14:05', 'Asia/Kuala_Lumpur'),
            'form_answers' => ['team' => 'IT'],
        ]);
        CalendarEventAttendance::query()->create([
            'calendar_event_id' => $this->townHall->id,
            'email' => 'visitor@partner.test',
            'display_name' => 'Visitor',
            'source' => 'public',
            'checked_in_at' => Carbon::parse('2026-12-08 14:10', 'Asia/Kuala_Lumpur'),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_calendar_tools_are_listed_for_mcp_readers(): void
    {
        $names = collect(
            $this->withToken(ApiTokenAuth::issueToken($this->guest))
                ->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
                ->json('result.tools')
        )->pluck('name');

        $this->assertTrue($names->contains('list_calendar_events'));
        $this->assertTrue($names->contains('get_event_attendance'));
    }

    public function test_staff_see_only_their_own_events_in_the_coming_week(): void
    {
        $output = $this->callTool($this->guest, 'list_calendar_events', []);

        $this->assertSame('2026-12-07', $output['date_from']);
        $this->assertSame('2026-12-13', $output['date_to']);
        $this->assertSame(['Town Hall'], collect($output['events'])->pluck('title')->all());

        $event = $output['events'][0];
        $this->assertSame(2, $event['invited_count']);
        $this->assertNull($event['check_in_count']);
        $this->assertFalse($event['you_can_see_attendance']);
        $this->assertNotNull($event['you_checked_in_at']);

        $this->assertSame([], $this->callTool($this->outsider, 'list_calendar_events', [])['events']);
    }

    public function test_calendar_admin_sees_every_event_and_can_search(): void
    {
        $admin = $this->staff('Admin', 'admin@example.com', ['role' => 'admin']);

        $all = $this->callTool($admin, 'list_calendar_events', []);
        $this->assertSame(['Town Hall', 'Board meeting'], collect($all['events'])->pluck('title')->all());

        $search = $this->callTool($admin, 'list_calendar_events', [
            'date_from' => '2026-11-01',
            'date_to' => '2026-12-31',
            'q' => 'planning',
        ]);
        $this->assertSame(['Old planning'], collect($search['events'])->pluck('title')->all());
    }

    public function test_organiser_sees_who_attended_and_who_did_not(): void
    {
        $output = $this->callTool($this->organiser, 'get_event_attendance', ['event_id' => $this->townHall->id]);

        $this->assertSame('Town Hall', $output['event']['title']);
        $this->assertSame(2, $output['totals']['invited']);
        $this->assertSame(2, $output['totals']['checked_in']);
        $this->assertSame(1, $output['totals']['staff_checked_in']);
        $this->assertSame(1, $output['totals']['public_checked_in']);
        $this->assertSame([['email' => 'aisyah@example.com', 'name' => 'Aisyah']], $output['invited_not_checked_in']);
        $this->assertSame(['visitor@partner.test'], $output['checked_in_without_invitation']);
        $this->assertSame(['team' => 'IT'], $output['checked_in'][0]['form_answers']);
    }

    public function test_invitee_cannot_see_attendance_and_outsider_cannot_see_event(): void
    {
        $this->postTool($this->guest, 'get_event_attendance', ['event_id' => $this->townHall->id])
            ->assertJsonPath('result.isError', true);

        $response = $this->postTool($this->outsider, 'get_event_attendance', ['event_id' => $this->townHall->id]);
        $response->assertJsonPath('result.isError', true);
        $this->assertStringContainsString('cannot see it', $response->json('result.content.0.text'));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function staff(string $name, string $email, array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'is_approved' => true,
            'role' => 'user',
            'name' => $name,
            'full_name' => $name,
            'email' => $email,
            'mcp_access' => McpUserAccess::READ,
        ], $attributes));
    }

    /**
     * @param  array<int, string>  $invitees
     */
    private function event(string $title, string $start, string $organiser, array $invitees): CalendarEvent
    {
        $startAt = Carbon::parse($start, 'Asia/Kuala_Lumpur');

        $event = CalendarEvent::query()->create([
            'title' => $title,
            'start_at' => $startAt,
            'end_at' => $startAt->copy()->addHour(),
            'is_all_day' => false,
            'created_by' => $organiser,
            'check_in_token' => 'token-'.str()->random(8),
        ]);

        foreach ($invitees as $email) {
            $event->attendees()->create(['email' => $email]);
        }

        return $event;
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
