<?php

namespace App\Ai\Tools;

use App\Exceptions\Assistant\ReportDataUnavailableException;
use App\Services\Reports\CommitQualityReportService;
use App\Services\Reports\DailyActivityReportService;
use App\Services\Reports\DeveloperDailyReportService;
use App\Services\Reports\DeveloperMetricsReportService;
use App\Services\Reports\OverviewReportService;
use App\Services\Reports\RepositoryReportService;
use App\Support\Reports\ReportPeriod;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;
use Throwable;

class QueryReportDataTool implements Tool
{
    /**
     * What this tool does, shown to the model when it chooses a tool.
     */
    public function description(): Stringable|string
    {
        return 'Fetches live metrics from PullLens. Call this before answering any question about numbers, performance, efficiency, trends, or developer activity.';
    }

    /**
     * Execute the query report data tool job.
     */
    public function handle(Request $request): Stringable|string
    {
        $action = (string) $request->string('action');
        $period = ReportPeriod::tryFrom((string) $request->string('period'));
        $developer = $request->has('developer') ? trim((string) $request->string('developer')) : null;

        try {
            $data = $this->fetch($action, $period);
        } catch (Throwable $e) {
            throw new ReportDataUnavailableException("Report [{$action}] failed: {$e->getMessage()}", previous: $e);
        }

        if ($developer !== null && is_array($data) && isset($data[0])) {
            $data = array_values(array_filter($data, fn ($row) => isset($row['author_login'])
                && str_contains(strtolower((string) $row['author_login']), strtolower($developer))
                || isset($row['author_name'])
                && str_contains(strtolower((string) $row['author_name']), strtolower($developer))));
        }

        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Run the report behind an action.
     *
     * @return array<int|string, mixed>
     */
    private function fetch(string $action, ?ReportPeriod $period): array
    {
        return match ($action) {
            'team_overview' => app(OverviewReportService::class)->handle($period ?? ReportPeriod::AllTime),
            'developer_stats' => app(DeveloperMetricsReportService::class)->handle($period ?? ReportPeriod::AllTime),
            'repositories' => app(RepositoryReportService::class)->handle(),
            'commit_quality' => app(CommitQualityReportService::class)->handle($period ?? ReportPeriod::AllTime),
            'daily_activity' => app(DailyActivityReportService::class)->handle($period ?? ReportPeriod::LastMonth),
            'developer_daily' => app(DeveloperDailyReportService::class)->handle($period ?? ReportPeriod::LastWeek),
            default => ['error' => "Unknown action: {$action}"],
        };
    }

    /**
     * The arguments this tool accepts.
     *
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()
                ->enum(['team_overview', 'developer_stats', 'repositories', 'commit_quality', 'daily_activity', 'developer_daily'])
                ->description('The type of report data to fetch.')
                ->required(),
            'period' => $schema->string()
                ->enum(ReportPeriod::values())
                ->description('Time period filter. Use "today" for questions about today. Defaults to "all", or to a recent window for the daily reports. Ignored by "repositories".'),
            'developer' => $schema->string()
                ->description('Optional: filter results to a specific developer by login or name substring.')
                ->nullable(),
        ];
    }
}
