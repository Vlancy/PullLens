<?php

namespace App\Http\Controllers\Dashboard;

use App\Enums\Users\UserPermission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Dashboard\TodayActivityRequest;
use App\Services\Dashboard\TodayActivityService;
use App\Services\Reports\ReportFilterOptionsService;
use App\Support\Access\RepositoryScope;
use App\Support\Time\ViewerTimezone;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Today Activities: a live view of the day, which the page refreshes by polling.
 */
class TodayActivityController extends Controller
{
    /**
     * Inject the today activity and filter options services this class delegates to.
     */
    public function __construct(
        private readonly TodayActivityService $activity,
        private readonly ReportFilterOptionsService $options,
    ) {}

    /**
     * Render the page. Props are closures so a poll skips the ones it does not ask for.
     */
    public function __invoke(TodayActivityRequest $request): Response
    {
        // The viewer's grants first, then the repository they picked, so a crafted
        // repo_id can only narrow the result set.
        $visible = RepositoryScope::forUser($request->user());
        $scope = $visible->intersect($request->repositoryId());

        return Inertia::render('today', [
            'summary' => fn (): array => $this->activity->summary($scope),
            'hours' => fn (): array => $this->activity->commitsByHour($scope),
            'people' => fn (): array => $this->people($request, $scope),
            'feed' => fn (): array => $this->activity->feed(
                $scope,
                withReviews: $request->user()->hasPermission(UserPermission::ViewFindings),
            ),
            'updated_at' => fn (): string => ViewerTimezone::now()->toIso8601String(),
            'filters' => $request->filterState(),
            'repositories' => fn (): array => $this->options->repositories($visible),
        ]);
    }

    /**
     * The requested page of people with its pagination.
     *
     * @return array{data: array<int, array<string, mixed>>, pagination: array<string, int|null>}
     */
    private function people(TodayActivityRequest $request, RepositoryScope $scope): array
    {
        $page = $this->activity->paginatePeople(
            $scope,
            $request->keyword(),
            $request->sort(),
            TodayActivityRequest::PER_PAGE,
        );

        return [
            'data' => $page->items(),
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
            ],
        ];
    }
}
