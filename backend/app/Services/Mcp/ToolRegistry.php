<?php

namespace App\Services\Mcp;

use App\Services\Mcp\Tools\CallApplicationApiTool;
use App\Services\Mcp\Tools\DescribeApplicationApiTool;
use App\Services\Mcp\Tools\GetApplicationUsageStatsTool;
use App\Services\Mcp\Tools\GetAttendanceRecordsTool;
use App\Services\Mcp\Tools\GetAttendanceSummaryTool;
use App\Services\Mcp\Tools\GetEmployeeTool;
use App\Services\Mcp\Tools\GetEventAttendanceTool;
use App\Services\Mcp\Tools\GetExpLeaderboardTool;
use App\Services\Mcp\Tools\GetExpSummaryTool;
use App\Services\Mcp\Tools\GetFeedPostTool;
use App\Services\Mcp\Tools\GetNetworkHealthTool;
use App\Services\Mcp\Tools\GetOrgChartTool;
use App\Services\Mcp\Tools\GetQuizResultsTool;
use App\Services\Mcp\Tools\GetQuizSessionResultsTool;
use App\Services\Mcp\Tools\ListAnnouncementsTool;
use App\Services\Mcp\Tools\ListApplicationsTool;
use App\Services\Mcp\Tools\ListCalendarEventsTool;
use App\Services\Mcp\Tools\ListDepartmentsTool;
use App\Services\Mcp\Tools\ListFeedPostsTool;
use App\Services\Mcp\Tools\ListQuizzesTool;
use App\Services\Mcp\Tools\SearchEmployeesTool;
use Illuminate\Container\Container;

class ToolRegistry
{
    /** @var array<int, class-string<McpTool>> */
    private array $toolClasses = [
        ListApplicationsTool::class,
        DescribeApplicationApiTool::class,
        CallApplicationApiTool::class,
        GetApplicationUsageStatsTool::class,
        GetAttendanceSummaryTool::class,
        GetAttendanceRecordsTool::class,
        ListDepartmentsTool::class,
        SearchEmployeesTool::class,
        GetEmployeeTool::class,
        GetOrgChartTool::class,
        ListCalendarEventsTool::class,
        GetEventAttendanceTool::class,
        ListFeedPostsTool::class,
        GetFeedPostTool::class,
        ListAnnouncementsTool::class,
        GetExpLeaderboardTool::class,
        GetExpSummaryTool::class,
        ListQuizzesTool::class,
        GetQuizResultsTool::class,
        GetQuizSessionResultsTool::class,
        GetNetworkHealthTool::class,
    ];

    /** @var array<string, McpTool>|null */
    private ?array $tools = null;

    public function __construct(private Container $container) {}

    /**
     * @return array<string, McpTool>
     */
    public function all(): array
    {
        if ($this->tools === null) {
            $this->tools = [];
            foreach ($this->toolClasses as $class) {
                $tool = $this->container->make($class);
                $this->tools[$tool->name()] = $tool;
            }
        }

        return $this->tools;
    }

    public function find(string $name): ?McpTool
    {
        return $this->all()[$name] ?? null;
    }
}
