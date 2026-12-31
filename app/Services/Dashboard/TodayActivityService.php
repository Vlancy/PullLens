<?php

namespace App\Services\Dashboard;

use App\Enums\GIT\PullRequestState;
use App\Models\GIT\PullRequest;
use App\Models\GIT\PullRequestReview;
use App\Models\GIT\RepositoryCommit;
use App\Support\Access\RepositoryScope;
use App\Support\Reports\ReportPeriod;
use App\Support\Time\ViewerTimezone;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What is happening today: who has committed, when, and what they changed.
 *
 * "Today" is the viewer's calendar day. Only commits put someone on the list, so a day
 * spent reviewing does not appear; pull request counts are extra detail on those listed.
 *
 * Totals are aggregated in SQL and commits are loaded only for the developers on
 * screen, so the cost of a page does not grow with the size of the team.
 */
class TodayActivityService
{
    public const SORT_RECENT = 'recent';

    public const SORT_FIRST = 'first';

    public const SORT_COMMITS = 'commits';

    public const SORT_LINES = 'lines';

    public const SORTS = [self::SORT_RECENT, self::SORT_FIRST, self::SORT_COMMITS, self::SORT_LINES];

    /** Commits described per developer. */
    private const LISTED_COMMITS = 20;

    /** Commits drawn on one developer's timeline, so an automated account cannot flood it. */
    private const PLOTTED_COMMITS = 300;

    /** Repositories named per developer; the full number is sent alongside. */
    private const NAMED_REPOSITORIES = 5;

    /** Entries in the live feed. */
    private const FEED_LIMIT = 40;

    /** Longest commit subject sent to the page. */
    private const SUBJECT_LENGTH = 140;

    /**
     * Totals across everyone, whatever page of people is on screen.
     *
     * @return array<string, int|string|null>
     */
    public function summary(RepositoryScope $scope): array
    {
        $row = $this->commits($scope)
            ->toBase()
            ->selectRaw('COUNT(DISTINCT author_login) as people')
            ->selectRaw('COUNT(*) as commits')
            ->selectRaw('COUNT(DISTINCT git_repository_id) as repositories')
            ->selectRaw('SUM(additions) as additions')
            ->selectRaw('SUM(deletions) as deletions')
            ->selectRaw('MIN(committed_at) as first_commit_at')
            ->selectRaw('MAX(committed_at) as last_commit_at')
            ->first();

        return [
            'people' => (int) $row->people,
            'commits' => (int) $row->commits,
            'repositories' => (int) $row->repositories,
            'additions' => (int) $row->additions,
            'deletions' => (int) $row->deletions,
            'prs_opened' => $this->pullRequests($scope, 'opened_at')->count(),
            'prs_merged' => $this->pullRequests($scope, 'merged_at')->count(),
            'first_commit_at' => ViewerTimezone::iso($row->first_commit_at),
            'last_commit_at' => ViewerTimezone::iso($row->last_commit_at),
        ];
    }

    /**
     * Commits in each of the viewer's 24 hours.
     *
     * @return array<int, int>
     */
    public function commitsByHour(RepositoryScope $scope): array
    {
        $midnight = ViewerTimezone::now()->startOfDay();
        $query = $this->commits($scope)->toBase();

        // Compared against bounds rather than extracting the hour, which every
        // database engine spells differently.
        foreach (range(0, 23) as $hour) {
            $query->selectRaw("SUM(CASE WHEN committed_at >= ? AND committed_at < ? THEN 1 ELSE 0 END) as h{$hour}", [
                $midnight->copy()->setTime($hour, 0)->utc()->toDateTimeString(),
                $midnight->copy()->setTime($hour + 1, 0)->utc()->toDateTimeString(),
            ]);
        }

        return array_map(intval(...), array_values((array) $query->first()));
    }

    /**
     * The developers who committed most recently, for the dashboard.
     *
     * @return array<int, array<string, mixed>>
     */
    public function latestPeople(RepositoryScope $scope, int $limit): array
    {
        return $this->describePeople($scope, $this->people($scope, self::SORT_RECENT)->limit($limit)->get());
    }

    /**
     * One page of the developers who committed today.
     *
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function paginatePeople(RepositoryScope $scope, ?string $keyword, string $sort, int $perPage): LengthAwarePaginator
    {
        $page = $this->people($scope, $sort, $keyword)->paginate($perPage);

        return $page->setCollection(collect($this->describePeople($scope, $page->getCollection())));
    }

    /**
     * The newest events of the day, newest first.
     *
     * @param  bool  $withReviews  Whether the viewer may see AI review results.
     * @return array<int, array<string, mixed>>
     */
    public function feed(RepositoryScope $scope, bool $withReviews): array
    {
        return collect()
            ->concat($this->commitEvents($scope))
            ->concat($this->pullRequestEvents($scope, 'opened', 'opened_at'))
            ->concat($this->pullRequestEvents($scope, 'merged', 'merged_at'))
            ->concat($this->pullRequestEvents($scope, 'closed', 'closed_at'))
            ->concat($withReviews ? $this->reviewEvents($scope) : [])
            // Every timestamp carries the viewer's offset, so compare moments, not text.
            ->sortByDesc(static fn (array $event): int => (int) strtotime($event['at']))
            ->take(self::FEED_LIMIT)
            ->values()
            ->all();
    }

    /**
     * Today's commits by a known account, merges left out.
     *
     * @return Builder<RepositoryCommit>
     */
    private function commits(RepositoryScope $scope): Builder
    {
        return $scope->applyTo($this->today(RepositoryCommit::query(), 'committed_at'))
            ->withoutMerges()
            ->whereNotNull('author_login');
    }

    /**
     * Pull requests whose given date falls today.
     *
     * @param  'opened_at'|'merged_at'|'closed_at'  $column
     * @return Builder<PullRequest>
     */
    private function pullRequests(RepositoryScope $scope, string $column): Builder
    {
        return $scope->applyTo($this->today(PullRequest::query(), $column));
    }

    /**
     * Constrain a query to the viewer's calendar day.
     *
     * The upper bound matters: commit dates come from the author's machine, whose clock
     * may run ahead.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function today(Builder $query, string $column): Builder
    {
        return $query
            ->where($column, '>=', ReportPeriod::Today->startsAt())
            ->where($column, '<', ViewerTimezone::now()->addDay()->startOfDay()->utc());
    }

    /**
     * One aggregated row per developer.
     *
     * @return Builder<RepositoryCommit>
     */
    private function people(RepositoryScope $scope, string $sort, ?string $keyword = null): Builder
    {
        $query = $this->commits($scope)
            ->select([
                'author_login',
                DB::raw('MAX(author_name) as author_name'),
                DB::raw('MAX(author_avatar_url) as author_avatar_url'),
                DB::raw('COUNT(*) as commits'),
                DB::raw('COUNT(DISTINCT git_repository_id) as repositories_count'),
                DB::raw('SUM(additions) as additions'),
                DB::raw('SUM(deletions) as deletions'),
                DB::raw('SUM(additions + deletions) as changed_lines'),
                DB::raw('MIN(committed_at) as first_commit_at'),
                DB::raw('MAX(committed_at) as last_commit_at'),
            ])
            ->groupBy('author_login');

        if (filled($keyword)) {
            // "!" escapes, as in FindingQuery: it reads the same on every engine.
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($keyword)).'%';

            $query->where(static fn (Builder $q) => $q
                ->whereRaw("LOWER(author_login) LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("LOWER(author_name) LIKE ? ESCAPE '!'", [$like]));
        }

        match ($sort) {
            self::SORT_FIRST => $query->orderBy('first_commit_at'),
            self::SORT_COMMITS => $query->orderByDesc('commits'),
            self::SORT_LINES => $query->orderByDesc('changed_lines'),
            default => $query->orderByDesc('last_commit_at'),
        };

        return $query->orderBy('author_login');
    }

    /**
     * Add timelines, commits, repositories and pull requests to aggregated rows.
     *
     * @param  Collection<int, RepositoryCommit>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function describePeople(RepositoryScope $scope, Collection $rows): array
    {
        if ($rows->isEmpty()) {
            return [];
        }

        $logins = $rows->pluck('author_login')->all();
        $times = $this->newestCommits($scope, $logins);
        $listed = RepositoryCommit::query()
            ->with('repository:id,full_name,web_url')
            ->findMany(
                $times->flatMap(static fn (Collection $own): Collection => $own->take(self::LISTED_COMMITS)->pluck('id')),
                ['id', 'git_repository_id', 'sha', 'message', 'additions', 'deletions', 'committed_at'],
            )
            ->keyBy('id');
        $repositories = $this->repositoryNames($scope, $logins);
        $opened = $this->pullRequestsByAuthor($scope, 'opened_at', $logins);
        $merged = $this->pullRequestsByAuthor($scope, 'merged_at', $logins);

        return $rows->map(function (RepositoryCommit $row) use ($times, $listed, $repositories, $opened, $merged): array {
            $login = $row->author_login;
            // Raw attributes: the aggregates are plain UTC strings and numbers.
            $attributes = $row->getAttributes();
            $own = $times->get($login, collect());

            return [
                'author_login' => $login,
                'author_name' => $row->author_name,
                'author_avatar_url' => $row->author_avatar_url,
                'commits' => (int) $attributes['commits'],
                'additions' => (int) $attributes['additions'],
                'deletions' => (int) $attributes['deletions'],
                'prs_opened' => (int) $opened->get($login, 0),
                'prs_merged' => (int) $merged->get($login, 0),
                'repositories' => $repositories->get($login, collect())->take(self::NAMED_REPOSITORIES)->all(),
                'repositories_count' => (int) $attributes['repositories_count'],
                'first_commit_at' => ViewerTimezone::iso($attributes['first_commit_at']),
                'last_commit_at' => ViewerTimezone::iso($attributes['last_commit_at']),
                'commit_times' => $own->map(static fn (object $c): ?string => ViewerTimezone::iso($c->committed_at))->all(),
                'recent_commits' => $own->take(self::LISTED_COMMITS)
                    ->map(static fn (object $c): ?RepositoryCommit => $listed->get($c->id))
                    ->filter()
                    ->map($this->describeCommit(...))
                    ->values()
                    ->all(),
            ];
        })->values()->all();
    }

    /**
     * The newest commits of each developer, newest first, keyed by login.
     *
     * @param  array<int, string>  $logins
     * @return Collection<string, Collection<int, object>>
     */
    private function newestCommits(RepositoryScope $scope, array $logins): Collection
    {
        $ranked = $this->commits($scope)
            ->whereIn('author_login', $logins)
            ->select(['id', 'author_login', 'committed_at'])
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY author_login ORDER BY committed_at DESC, id DESC) as recency');

        return DB::query()
            ->fromSub($ranked, 'ranked')
            ->where('recency', '<=', self::PLOTTED_COMMITS)
            ->orderBy('recency')
            ->get()
            ->groupBy('author_login');
    }

    /**
     * Names of the repositories each developer committed to, keyed by login.
     *
     * @param  array<int, string>  $logins
     * @return Collection<string, Collection<int, string>>
     */
    private function repositoryNames(RepositoryScope $scope, array $logins): Collection
    {
        return $this->commits($scope)
            ->with('repository:id,full_name')
            ->whereIn('author_login', $logins)
            ->distinct()
            ->get(['author_login', 'git_repository_id'])
            ->groupBy('author_login')
            ->map(static fn (Collection $own): Collection => $own->pluck('repository.full_name')->filter()->sort()->values());
    }

    /**
     * How many of each author's pull requests were opened or merged today.
     *
     * @param  'opened_at'|'merged_at'  $column
     * @param  array<int, string>  $logins
     * @return Collection<string, int>
     */
    private function pullRequestsByAuthor(RepositoryScope $scope, string $column, array $logins): Collection
    {
        return $this->pullRequests($scope, $column)
            ->whereIn('author_login', $logins)
            ->groupBy('author_login')
            ->select(['author_login', DB::raw('COUNT(*) as total')])
            ->pluck('total', 'author_login');
    }

    /**
     * The newest commits as feed events.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function commitEvents(RepositoryScope $scope): Collection
    {
        return $this->commits($scope)
            ->with('repository:id,full_name,web_url')
            ->latest('committed_at')
            ->limit(self::FEED_LIMIT)
            ->get()
            ->toBase()
            ->map(fn (RepositoryCommit $commit): array => [
                'id' => 'commit-'.$commit->id,
                'type' => 'commit',
                'at' => $this->iso($commit->committed_at),
                'actor' => $commit->author_name ?? $commit->author_login,
                'title' => $this->subject($commit),
                'repository' => $commit->repository?->full_name,
                'url' => $this->commitUrl($commit),
                'additions' => $commit->additions,
                'deletions' => $commit->deletions,
                'verdict' => null,
            ]);
    }

    /**
     * The newest pull request changes of one kind as feed events.
     *
     * @param  'opened'|'merged'|'closed'  $type
     * @param  'opened_at'|'merged_at'|'closed_at'  $column
     * @return Collection<int, array<string, mixed>>
     */
    private function pullRequestEvents(RepositoryScope $scope, string $type, string $column): Collection
    {
        return $this->pullRequests($scope, $column)
            ->with('repository:id,full_name')
            // A merge also closes the pull request; it is reported once, as a merge.
            ->when($type === 'closed', static fn (Builder $q) => $q->where('state', PullRequestState::Closed->value))
            ->latest($column)
            ->limit(self::FEED_LIMIT)
            ->get()
            ->toBase()
            ->map(fn (PullRequest $pullRequest): array => [
                'id' => "{$type}-{$pullRequest->id}",
                'type' => $type,
                'at' => $this->iso($pullRequest->{$column}),
                'actor' => match ($type) {
                    'opened' => $pullRequest->author_name ?? $pullRequest->author_login,
                    'merged' => $pullRequest->merged_by_login,
                    // Who closed it is not recorded.
                    default => null,
                },
                'title' => "#{$pullRequest->number} {$pullRequest->title}",
                'repository' => $pullRequest->repository?->full_name,
                'url' => $pullRequest->web_url,
                'additions' => $pullRequest->additions,
                'deletions' => $pullRequest->deletions,
                'verdict' => null,
            ]);
    }

    /**
     * The newest AI reviews as feed events.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function reviewEvents(RepositoryScope $scope): Collection
    {
        return $this->today(PullRequestReview::query(), 'reviewed_at')
            ->whereHas('pullRequest', static fn (Builder $q) => $scope->applyTo($q))
            ->with('pullRequest:id,git_repository_id,number,title,web_url', 'pullRequest.repository:id,full_name')
            ->latest('reviewed_at')
            ->limit(self::FEED_LIMIT)
            ->get(['id', 'pull_request_id', 'verdict', 'reviewed_at'])
            ->toBase()
            ->map(fn (PullRequestReview $review): array => [
                'id' => 'review-'.$review->id,
                'type' => 'review',
                'at' => $this->iso($review->reviewed_at),
                'actor' => null,
                'title' => "#{$review->pullRequest->number} {$review->pullRequest->title}",
                'repository' => $review->pullRequest->repository?->full_name,
                'url' => $review->pullRequest->web_url,
                'additions' => 0,
                'deletions' => 0,
                'verdict' => $review->verdict?->label(),
            ]);
    }

    /**
     * One commit as a developer's row lists it.
     *
     * @return array<string, mixed>
     */
    private function describeCommit(RepositoryCommit $commit): array
    {
        return [
            'sha' => $commit->sha,
            'subject' => $this->subject($commit),
            'repository' => $commit->repository?->full_name,
            'url' => $this->commitUrl($commit),
            'additions' => $commit->additions,
            'deletions' => $commit->deletions,
            'committed_at' => $this->iso($commit->committed_at),
        ];
    }

    /**
     * The first line of a commit message, or the short SHA when it has none.
     */
    private function subject(RepositoryCommit $commit): string
    {
        $subject = trim(Str::before(trim((string) $commit->message), "\n"));

        return $subject === '' ? substr($commit->sha, 0, 7) : Str::limit($subject, self::SUBJECT_LENGTH);
    }

    /**
     * Where the commit can be read on the provider, when the repository's address is known.
     */
    private function commitUrl(RepositoryCommit $commit): ?string
    {
        $webUrl = $commit->repository?->web_url;

        return filled($webUrl) ? rtrim($webUrl, '/').'/commit/'.$commit->sha : null;
    }

    /**
     * A stored moment with the viewer's offset.
     */
    private function iso(?CarbonInterface $moment): ?string
    {
        return ViewerTimezone::iso($moment?->toDateTimeString());
    }
}
