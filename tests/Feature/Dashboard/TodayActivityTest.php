<?php

use App\Enums\GIT\PullRequestState;
use App\Models\GIT\GitRepository;
use App\Models\GIT\RepositoryCommit;
use App\Models\Users\User;
use App\Services\Dashboard\TodayActivityService;
use App\Support\Access\RepositoryScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->travelTo('2026-12-31 10:00:00');
    $this->repository = secretScanRepository(['web_url' => 'https://github.com/octocat/app']);
});

function commitToday(GitRepository $repository, string $login, string $time, array $attributes = []): RepositoryCommit
{
    return RepositoryCommit::query()->create([
        'git_repository_id' => $repository->id,
        'sha' => sha1($repository->id.$login.$time),
        'author_login' => $login,
        'author_name' => ucfirst($login),
        'message' => 'Add thing',
        'committed_at' => "2026-12-31 {$time}",
        ...$attributes,
    ]);
}

test('the dashboard shows only the five most recently active people but totals everyone', function () {
    foreach (range(1, 7) as $n) {
        commitToday($this->repository, "dev{$n}", "08:0{$n}:00", ['additions' => 10]);
    }

    $this->actingAs(User::factory()->admin()->create())
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('today_activity.people', 5)
            ->where('today_activity.people.0.author_login', 'dev7')
            ->where('today_activity.summary.people', 7)
            ->where('today_activity.summary.commits', 7)
            ->where('today_activity.summary.additions', 70)
            ->etc());
});

test('a person is described with their commits, lines, repositories and pull requests', function () {
    secretScanPullRequest($this->repository, ['author_login' => 'octo']);
    commitToday($this->repository, 'octo', '07:15:00', ['additions' => 10, 'deletions' => 2]);
    $latest = commitToday($this->repository, 'octo', '09:00:00', [
        'additions' => 5,
        'deletions' => 1,
        'message' => "Fix login\n\nLong body",
    ]);

    $this->actingAs(User::factory()->admin()->create())
        ->get(route('today'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('today')
            ->where('people.data.0.additions', 15)
            ->where('people.data.0.deletions', 3)
            ->where('people.data.0.prs_opened', 1)
            ->where('people.data.0.prs_merged', 0)
            ->where('people.data.0.repositories', ['octocat/app'])
            ->has('people.data.0.commit_times', 2)
            ->where('people.data.0.recent_commits.0.subject', 'Fix login')
            ->where('people.data.0.recent_commits.0.url', 'https://github.com/octocat/app/commit/'.$latest->sha)
            ->where('hours.7', 1)
            ->where('hours.8', 0)
            ->where('hours.9', 1)
            ->etc());
});

test('a busy person has every commit counted but only the newest 20 listed', function () {
    foreach (range(10, 31) as $minute) {
        commitToday($this->repository, 'octo', "08:{$minute}:00");
    }

    [$person] = app(TodayActivityService::class)->latestPeople(RepositoryScope::unrestricted(), 5);

    expect($person['commits'])->toBe(22)
        ->and($person['commit_times'])->toHaveCount(22)
        ->and($person['recent_commits'])->toHaveCount(20)
        ->and($person['recent_commits'][0]['committed_at'])->toBe('2026-12-31T08:31:00+00:00');
});

test('people are paginated, searched and sorted', function () {
    foreach (range(10, 34) as $n) {
        commitToday($this->repository, "dev{$n}", "08:{$n}:00");
    }
    commitToday($this->repository, 'dev15', '07:00:00');
    $this->actingAs(User::factory()->admin()->create());

    $this->get(route('today', ['page' => 2]))->assertInertia(fn (Assert $page) => $page
        ->has('people.data', 5)
        ->where('people.pagination.total', 25)
        ->where('people.pagination.last_page', 2)
        ->where('summary.people', 25)
        ->etc());

    $this->get(route('today', ['search' => 'DEV12']))->assertInertia(fn (Assert $page) => $page
        ->has('people.data', 1)
        ->where('people.data.0.author_login', 'dev12')
        ->etc());

    // A wildcard is matched literally.
    $this->get(route('today', ['search' => '%']))
        ->assertInertia(fn (Assert $page) => $page->has('people.data', 0)->etc());

    $this->get(route('today', ['sort' => 'commits']))
        ->assertInertia(fn (Assert $page) => $page->where('people.data.0.author_login', 'dev15')->etc());

    $this->get(route('today', ['sort' => 'nope']))->assertSessionHasErrors('sort');
});

test('the feed merges commits and pull requests newest first, reporting a merge once', function () {
    commitToday($this->repository, 'octo', '08:00:00');
    secretScanPullRequest($this->repository, [
        'state' => PullRequestState::Merged->value,
        'opened_at' => '2026-12-31 07:00:00',
        'merged_at' => '2026-12-31 09:00:00',
        'closed_at' => '2026-12-31 09:00:00',
        'merged_by_login' => 'lead',
    ]);

    $feed = app(TodayActivityService::class)->feed(RepositoryScope::unrestricted(), withReviews: true);

    expect(array_column($feed, 'type'))->toBe(['merged', 'commit', 'opened'])
        ->and($feed[0]['actor'])->toBe('lead');
});

test('AI reviews are in the feed only for those who may see them', function () {
    $pullRequest = secretScanPullRequest($this->repository);
    DB::table('pull_request_reviews')->insert([
        'id' => (string) Str::uuid(),
        'pull_request_id' => $pullRequest->id,
        'walkthrough' => '', 'summary' => '', 'risk_level' => 'low', 'review_intensity' => 'standard',
        'detected_stack' => '[]', 'suggested_labels' => '[]', 'skipped_files' => '[]', 'follow_up_questions' => '[]',
        'verdict' => 'approve',
        'reviewed_at' => '2026-12-31 09:30:00',
    ]);
    $service = app(TodayActivityService::class);

    expect($service->feed(RepositoryScope::unrestricted(), withReviews: true)[0])
        ->toMatchArray(['type' => 'review', 'verdict' => 'Approved'])
        ->and(array_column($service->feed(RepositoryScope::unrestricted(), withReviews: false), 'type'))
        ->not->toContain('review');
});

test('nothing outside the viewer\'s repositories is counted or listed', function () {
    commitToday($this->repository, 'octo', '08:00:00');
    secretScanPullRequest($this->repository);
    $service = app(TodayActivityService::class);
    $none = RepositoryScope::only([]);

    expect($service->summary($none))->toMatchArray(['people' => 0, 'commits' => 0, 'prs_opened' => 0, 'first_commit_at' => null])
        ->and($service->latestPeople($none, 5))->toBe([])
        ->and($service->feed($none, withReviews: true))->toBe([])
        ->and(array_sum($service->commitsByHour($none)))->toBe(0);
});

test('the page needs the reports permission', function () {
    $this->actingAs(User::factory()->create())->get(route('today'))->assertForbidden();
});

test('the number of queries does not grow with the number of people', function () {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(TodayActivityService::class)->paginatePeople(RepositoryScope::unrestricted(), null, 'recent', 20);

        return count(DB::getQueryLog());
    };

    commitToday($this->repository, 'solo', '08:00:00');
    $one = $count();

    foreach (range(10, 25) as $n) {
        commitToday($this->repository, "dev{$n}", "08:{$n}:00");
    }

    expect($count())->toBe($one);
});

test('a merge commit does not repeat the merged work under whoever merged it', function () {
    commitToday($this->repository, 'octo', '08:00:00', ['additions' => 317, 'deletions' => 120]);
    commitToday($this->repository, 'merger', '08:02:00', [
        'message' => 'Merge pull request #1005 from acme/dev',
        'additions' => 317,
        'deletions' => 120,
        'is_merge' => true,
    ]);
    $service = app(TodayActivityService::class);
    $scope = RepositoryScope::unrestricted();

    expect($service->summary($scope))->toMatchArray(['people' => 1, 'commits' => 1, 'additions' => 317, 'deletions' => 120])
        ->and(array_column($service->latestPeople($scope, 5), 'author_login'))->toBe(['octo'])
        ->and($service->feed($scope, withReviews: false))->toHaveCount(1)
        ->and(array_sum($service->commitsByHour($scope)))->toBe(1);
});
