<?php

use App\Models\GIT\GitRepository;
use App\Models\GIT\PullRequest;
use App\Models\GIT\PullRequestCommit;
use App\Models\GIT\PullRequestReview;
use App\Models\GIT\PullRequestReviewFinding;
use App\Models\GIT\PullRequestTask;
use App\Models\GIT\RepositoryCommit;
use App\Services\Findings\FindingFilterOptionsService;
use App\Services\Findings\ReviewFindingRecorder;
use App\Services\Reports\CommitQualityReportService;
use App\Services\Reports\DailyActivityReportService;
use App\Services\Reports\DeveloperDailyReportService;
use App\Services\Reports\DeveloperMetricsReportService;
use App\Services\Reports\DeveloperProfileReportService;
use App\Services\Reports\LeaderboardReportService;
use App\Services\Reports\ReportFilterOptionsService;
use App\Services\Tasks\TaskRecorder;
use App\Services\Tasks\TaskReportService;
use App\Support\Access\RepositoryScope;
use App\Support\Queries\GIT\TaskQuery;
use App\Support\Reports\ReportPeriod;
use Illuminate\Support\Facades\DB;

/*
| Work travels: a feature branch merges into dev, then dev merges into main. The second
| pull request carries the same commits, so anything counted per pull request repeats.
*/

function flowPr(GitRepository $repository, int $number, string $mergedAt, array $attributes = []): PullRequest
{
    return secretScanPullRequest($repository, [
        'number' => $number,
        'state' => 'merged',
        'opened_at' => '2026-12-30 08:00:00',
        'merged_at' => $mergedAt,
        'head_sha' => "head-{$number}",
        'merge_commit_sha' => "merge-{$number}",
        ...$attributes,
    ]);
}

function flowCommit(PullRequest $pullRequest, string $sha, string $login = 'octocat', array $attributes = []): void
{
    PullRequestCommit::query()->create([
        'pull_request_id' => $pullRequest->id,
        'sha' => $sha,
        'short_sha' => substr($sha, 0, 7),
        'message' => "Add {$sha} endpoint",
        'author_login' => $login,
        'author_name' => $login,
        'committed_at' => '2026-12-30 07:00:00',
        'additions' => 100,
        'deletions' => 10,
        'files' => ["app/{$sha}.php"],
        ...$attributes,
    ]);
}

function flowReview(PullRequest $pullRequest): PullRequestReview
{
    return PullRequestReview::query()->create([
        'pull_request_id' => $pullRequest->id,
        'walkthrough' => '', 'summary' => '', 'verdict' => 'comment', 'risk_level' => 'low',
        'review_intensity' => 'balanced', 'triggered_by' => 'auto', 'reviewed_at' => now(),
        'detected_stack' => [], 'suggested_labels' => [], 'skipped_files' => [], 'follow_up_questions' => [],
    ]);
}

function flowTask(string $key, array $files): array
{
    return ['dedupe_key' => $key, 'title' => $key, 'type' => 'feature', 'estimated_hours' => 2, 'files' => $files];
}

function flowFinding(string $key, array $attributes = []): array
{
    return [
        'dedupe_key' => $key, 'title' => $key, 'severity' => 'high', 'category' => 'security',
        'file' => 'app/A.php', 'line' => 3, 'explanation' => 'e', 'suggested_fix' => 'f', ...$attributes,
    ];
}

beforeEach(function () {
    $this->travelTo('2026-12-31 10:00:00');
    $this->repository = secretScanRepository();
    $this->feature = flowPr($this->repository, 1, '2026-12-30 09:00:00');
    $this->release = flowPr($this->repository, 2, '2026-12-30 10:00:00', ['source_branch' => 'dev']);
});

test('a commit carried by several pull requests is counted once, without the merge', function () {
    foreach ([$this->feature, $this->release] as $pullRequest) {
        flowCommit($pullRequest, 'aaa');
    }
    flowCommit($this->release, 'merge-1', 'octocat', ['is_merge' => true, 'message' => 'Merge pull request #1 from x/y']);

    [$day] = app(DailyActivityReportService::class)->handle(ReportPeriod::AllTime);
    [$leader] = app(LeaderboardReportService::class)->handle(ReportPeriod::AllTime);

    expect($day)->toMatchArray(['commits' => 1, 'additions' => 100, 'deletions' => 10])
        ->and($leader['commits'])->toBe(1);
});

test('the same sha in two repositories is two commits', function () {
    $other = secretScanRepository(['provider_repo_id' => 98765, 'name' => 'other', 'full_name' => 'octocat/other']);
    flowCommit($this->feature, 'aaa');
    flowCommit(flowPr($other, 1, '2026-12-30 09:00:00'), 'aaa');

    expect(app(DailyActivityReportService::class)->handle(ReportPeriod::AllTime)[0]['commits'])->toBe(2);
});

test('a squash commit does not repeat the pull request it squashed', function () {
    flowCommit($this->feature, 'aaa');
    flowCommit($this->release, 'merge-1');
    foreach (['aaa', 'merge-1'] as $sha) {
        RepositoryCommit::query()->create(['git_repository_id' => $this->repository->id, 'sha' => $sha, 'author_login' => 'octocat']);
    }

    expect(app(DailyActivityReportService::class)->handle(ReportPeriod::AllTime)[0]['commits'])->toBe(1)
        ->and(RepositoryCommit::query()->withoutMerges()->pluck('sha')->all())->toBe(['aaa']);
});

test('a fast-forwarded head commit is work, not a squash', function () {
    $this->feature->update(['merge_commit_sha' => 'aaa', 'head_sha' => 'aaa']);
    flowCommit($this->feature, 'aaa');

    expect(app(DailyActivityReportService::class)->handle(ReportPeriod::AllTime)[0]['commits'])->toBe(1);
});

test('a release pull request does not deliver the same tasks again', function () {
    flowCommit($this->feature, 'aaa');
    flowCommit($this->release, 'aaa');
    flowCommit($this->release, 'bbb');
    flowCommit($this->release, 'merge-1', 'merger', ['is_merge' => true, 'files' => ['app/aaa.php']]);
    $recorder = app(TaskRecorder::class);

    $recorder->record($this->feature, flowReview($this->feature), [flowTask('add-a', ['app/aaa.php'])]);
    $recorder->record($this->release, flowReview($this->release), [
        flowTask('add-a-again', ['app/aaa.php']),
        flowTask('add-b', ['app/bbb.php']),
        flowTask('no-files', []),
    ]);

    $scope = RepositoryScope::unrestricted();

    expect(PullRequestTask::query()->where('is_repeat', true)->pluck('dedupe_key')->all())->toBe(['add-a-again'])
        ->and(app(TaskReportService::class)->totals(ReportPeriod::AllTime, $scope))->toMatchArray(['total_tasks' => 3, 'estimated_hours' => 6.0])
        ->and((new TaskQuery)->builder()->count())->toBe(3)
        ->and(PullRequestTask::query()->where('author_login', 'merger')->exists())->toBeFalse();
});

test('a release keeps its tasks when the feature pull request was never reviewed', function () {
    flowCommit($this->feature, 'aaa');
    flowCommit($this->release, 'aaa');

    app(TaskRecorder::class)->record($this->release, flowReview($this->release), [flowTask('add-a', ['app/aaa.php'])]);

    expect(PullRequestTask::query()->sole()->is_repeat)->toBeFalse();
});

test('a repeated task is noticed at delivery when commits arrived after the review', function () {
    flowCommit($this->feature, 'aaa');
    $recorder = app(TaskRecorder::class);
    $recorder->record($this->feature, flowReview($this->feature), [flowTask('add-a', ['app/aaa.php'])]);
    $recorder->record($this->release, flowReview($this->release), [flowTask('again', ['app/aaa.php'])]);
    flowCommit($this->release, 'aaa');

    $recorder->markDelivered($this->release);

    expect(PullRequestTask::query()->where('is_repeat', true)->pluck('dedupe_key')->all())->toBe(['again']);
});

test('the migration marks repeats and merges already recorded', function () {
    flowCommit($this->feature, 'aaa');
    flowCommit($this->release, 'aaa');
    flowCommit($this->release, 'merge-1', 'merger', ['message' => "Merge branch 'x' into dev"]);
    $recorder = app(TaskRecorder::class);
    $recorder->record($this->feature, flowReview($this->feature), [flowTask('add-a', ['app/aaa.php'])]);
    $recorder->record($this->release, flowReview($this->release), [flowTask('again', ['app/aaa.php'])]);

    $migration = require database_path('migrations/2026_12_31_130000_mark_repeated_commits_and_tasks.php');
    $migration->down();
    $migration->up();

    expect(PullRequestTask::query()->where('is_repeat', true)->pluck('dedupe_key')->all())->toBe(['again'])
        ->and(PullRequestCommit::query()->where('is_merge', true)->pluck('author_login')->all())->toBe(['merger']);
});

test('a finding seen again by a later review stays one finding', function () {
    $recorder = app(ReviewFindingRecorder::class);
    $first = flowReview($this->feature);
    $second = flowReview($this->feature);

    $recorder->record($this->feature, $first, [flowFinding('leak'), flowFinding('gone'), flowFinding('dismissed')]);
    PullRequestReviewFinding::query()->where('dedupe_key', 'leak')->update([
        'resolved_at' => now(), 'resolution_type' => 'fix_submitted', 'provider_comment_id' => 55, 'is_posted' => true,
    ]);
    PullRequestReviewFinding::query()->where('dedupe_key', 'dismissed')->update([
        'resolved_at' => now(), 'resolution_type' => 'false_positive',
    ]);
    $recorder->record($this->feature, $second, [
        flowFinding('leak', ['line' => 9]), flowFinding('dismissed'), flowFinding('leak', ['file' => 'app/B.php']),
    ]);

    $leak = PullRequestReviewFinding::query()->where('dedupe_key', 'leak')->where('file', 'app/A.php')->sole();

    expect(PullRequestReviewFinding::query()->count())->toBe(4)
        ->and($leak)->line->toBe(9)->resolved_at->toBeNull()->resolution_type->toBeNull()->provider_comment_id->toBe(55)
        ->and($leak->pull_request_review_id)->toBe($second->id)
        ->and(PullRequestReviewFinding::query()->where('dedupe_key', 'dismissed')->sole()->resolved_at)->not->toBeNull()
        ->and($first->findings()->pluck('dedupe_key')->all())->toBe(['gone']);
});

test('discarding a failed review keeps the findings it took over', function () {
    $recorder = app(ReviewFindingRecorder::class);
    $first = flowReview($this->feature);
    $recorder->record($this->feature, $first, [flowFinding('leak')]);
    $this->travel(1)->hours();
    $failed = flowReview($this->feature);
    $recorder->record($this->feature, $failed, [flowFinding('leak'), flowFinding('new')]);

    $recorder->discard($failed, $first);

    expect(PullRequestReviewFinding::query()->sole())
        ->dedupe_key->toBe('leak')
        ->pull_request_review_id->toBe($first->id)
        ->and(PullRequestReview::query()->count())->toBe(1);
});

test('a developer with two display names is one filter option', function () {
    $this->feature->update(['author_name' => 'Octo']);
    $this->release->update(['author_name' => 'Octo Cat', 'author_avatar_url' => 'https://x.test/a.png']);
    gitleaksFinding($this->feature);
    gitleaksFinding($this->release);

    expect(app(ReportFilterOptionsService::class)->authors())->toHaveCount(1)
        ->and(app(FindingFilterOptionsService::class)->developers(RepositoryScope::unrestricted()))->toHaveCount(1);
});

test('the PostgreSQL-only reports count a carried commit once', function () {
    foreach ([$this->feature, $this->release] as $pullRequest) {
        flowCommit($pullRequest, 'aaa');
        flowCommit($pullRequest, 'merge-0', 'merger', ['is_merge' => true, 'additions' => 900]);
    }
    foreach (['aaa' => false, 'merge-0' => true] as $sha => $isMerge) {
        RepositoryCommit::query()->create([
            'git_repository_id' => $this->repository->id, 'sha' => $sha, 'author_login' => 'octocat',
            'additions' => 100, 'committed_at' => '2026-12-30 07:00:00', 'is_merge' => $isMerge,
        ]);
    }

    $metrics = app(DeveloperMetricsReportService::class)->handle(ReportPeriod::AllTime);
    $quality = app(CommitQualityReportService::class)->handle(ReportPeriod::AllTime);
    $daily = app(DeveloperDailyReportService::class)->handle(ReportPeriod::LastMonth);
    $profile = app(DeveloperProfileReportService::class)->handle('octocat');

    expect($metrics)->toHaveCount(1)
        ->and($metrics[0])->toMatchArray(['author_login' => 'octocat', 'total_prs' => 1, 'total_commits' => 1, 'total_additions' => 100])
        ->and($quality)->toHaveCount(1)
        ->and($quality[0])->toMatchArray(['total_commits' => 1, 'total_additions' => 100])
        ->and($daily)->toHaveCount(1)
        ->and($daily[0])->toMatchArray(['total_commits' => 1, 'additions' => 100])
        ->and($profile['active_days'])->toBe(1);
})->skip(fn (): bool => DB::connection()->getDriverName() !== 'pgsql', 'Needs PostgreSQL.');
