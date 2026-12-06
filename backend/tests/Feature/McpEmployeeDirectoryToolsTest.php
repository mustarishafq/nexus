<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Department;
use App\Models\User;
use App\Support\ApiTokenAuth;
use App\Support\McpUserAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class McpEmployeeDirectoryToolsTest extends TestCase
{
    use RefreshDatabase;

    private Department $it;

    private Department $finance;

    private User $ceo;

    private User $head;

    private User $developer;

    protected function setUp(): void
    {
        parent::setUp();

        $company = Company::query()->create(['name' => 'EMZI Holdings']);
        $this->it = Department::query()->create(['name' => 'IT']);
        $this->finance = Department::query()->create(['name' => 'Finance']);

        $this->ceo = $this->person('Chief', $this->finance, null, ['company_id' => $company->id, 'job_title' => 'CEO']);
        $this->head = $this->person('Hana', $this->it, $this->ceo, ['job_title' => 'Head of IT', 'level_position' => 'Manager']);
        $this->developer = $this->person('Danial', $this->it, $this->head, [
            'job_title' => 'Developer',
            'employee_id' => 'EMZ-0042',
            'ic_number' => '900101-01-1234',
            'epf_number' => 'EPF-1',
            'health_status' => 'Private',
        ]);
        User::factory()->create(['is_approved' => false, 'department_id' => $this->it->id, 'name' => 'Pending']);
    }

    public function test_directory_tools_are_listed_for_mcp_readers(): void
    {
        $names = collect(
            $this->withToken(ApiTokenAuth::issueToken($this->viewer()))
                ->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
                ->json('result.tools')
        )->pluck('name');

        foreach (['list_departments', 'search_employees', 'get_employee', 'get_org_chart'] as $tool) {
            $this->assertTrue($names->contains($tool), "{$tool} is not listed");
        }
    }

    public function test_search_filters_by_department_and_hides_hr_fields_from_regular_staff(): void
    {
        $output = $this->callTool($this->viewer(), 'search_employees', ['department' => 'it']);

        $this->assertSame(2, $output['total']);
        $this->assertFalse($output['includes_hr_fields']);
        $this->assertSame(['Danial', 'Hana'], collect($output['employees'])->pluck('name')->all());

        $danial = $output['employees'][0];
        $this->assertSame('Hana', $danial['manager']['name']);
        $this->assertArrayNotHasKey('employee_id', $danial);
        $this->assertArrayNotHasKey('ic_number', $danial);
    }

    public function test_hr_viewer_gets_hr_basics_but_never_identity_numbers(): void
    {
        $admin = $this->viewer(['role' => 'admin']);

        $output = $this->callTool($admin, 'search_employees', ['q' => 'Danial']);
        $danial = $output['employees'][0];

        $this->assertTrue($output['includes_hr_fields']);
        $this->assertSame('EMZ-0042', $danial['employee_id']);
        $this->assertArrayNotHasKey('ic_number', $danial);
        $this->assertArrayNotHasKey('epf_number', $danial);
        $this->assertArrayNotHasKey('health_status', $danial);

        $profile = $this->callTool($admin, 'get_employee', ['user' => $this->developer->email]);
        $this->assertArrayNotHasKey('ic_number', $profile);
        $this->assertArrayHasKey('profile_completeness', $profile);
    }

    public function test_search_by_manager_lists_direct_reports(): void
    {
        $output = $this->callTool($this->viewer(), 'search_employees', ['manager' => 'Hana']);

        $this->assertSame(['Danial'], collect($output['employees'])->pluck('name')->all());
    }

    public function test_get_employee_returns_management_chain_and_reports(): void
    {
        $profile = $this->callTool($this->viewer(), 'get_employee', ['user' => (string) $this->head->id]);

        $this->assertSame('Head of IT', $profile['job_title']);
        $this->assertSame('Manager', $profile['level_position']);
        $this->assertSame(['Chief'], collect($profile['management_chain'])->pluck('name')->all());
        $this->assertSame(['Danial'], collect($profile['direct_reports'])->pluck('name')->all());

        $developer = $this->callTool($this->viewer(), 'get_employee', ['user' => 'danial']);
        $this->assertSame(['Hana', 'Chief'], collect($developer['management_chain'])->pluck('name')->all());
    }

    public function test_unknown_employee_is_an_error(): void
    {
        $this->postTool($this->viewer(), 'get_employee', ['user' => 'nobody@example.com'])
            ->assertJsonPath('result.isError', true);
    }

    public function test_ambiguous_name_asks_for_id_or_email(): void
    {
        $this->person('Danial', $this->finance, null);

        $response = $this->postTool($this->viewer(), 'get_employee', ['user' => 'Danial']);

        $response->assertJsonPath('result.isError', true);
        $this->assertStringContainsString('More than one employee', $response->json('result.content.0.text'));
    }

    public function test_org_chart_is_a_tree_of_reporting_lines(): void
    {
        $output = $this->callTool($this->viewer(), 'get_org_chart', []);

        $root = collect($output['tree'])->firstWhere('user.name', 'Chief');
        $this->assertNotNull($root);
        $this->assertSame('Hana', $root['reports'][0]['user']['name']);
        $this->assertSame('Danial', $root['reports'][0]['reports'][0]['user']['name']);

        $it = $this->callTool($this->viewer(), 'get_org_chart', ['department' => 'IT']);
        $this->assertSame('IT', $it['department']);
        $this->assertSame('Chief', $it['tree'][0]['user']['name']);
    }

    public function test_list_departments_counts_approved_staff(): void
    {
        $output = $this->callTool($this->viewer(), 'list_departments', []);

        $departments = collect($output['departments'])->keyBy('name');
        $this->assertSame(2, $departments['IT']['headcount']);
        $this->assertSame(1, $departments['Finance']['headcount']);
        $this->assertSame(1, collect($output['companies'])->firstWhere('name', 'EMZI Holdings')['headcount']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function person(string $name, Department $department, ?User $manager, array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'is_approved' => true,
            'role' => 'user',
            'name' => $name,
            'full_name' => $name,
            'department_id' => $department->id,
            'manager_id' => $manager?->id,
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function viewer(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'is_approved' => true,
            'role' => 'user',
            'name' => 'Viewer',
            'full_name' => 'Viewer',
            'mcp_access' => McpUserAccess::READ,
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
