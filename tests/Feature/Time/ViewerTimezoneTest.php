<?php

use App\Jobs\GIT\RecordPushActivity;
use App\Models\GIT\GitRepository;
use App\Models\GIT\RepositoryCommit;
use App\Models\Users\User;
use App\Services\Git\GitHubApiClient;
use App\Services\Reports\DeveloperDailyReportService;
use App\Support\Reports\ReportPeriod;
use App\Support\Time\ViewerTimezone;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Commits are stored in UTC, while "today" is the viewer's day. The browser reports its
| timezone in a cookie, which is untrusted input that ends up inside SQL.
*/

function commitAt(GitRepository $repository, string $login, string $utc): RepositoryCommit
{
    return RepositoryCommit::query()->create([
        'git_repository_id' => $repository->id,
        'sha' => sha1($login.$utc),
        'author_login' => $login,
        'author_name' => ucfirst($login),
        'message' => 'Add thing',
        'committed_at' => $utc,
    ]);
}

test('the timezone cookie is validated', function (mixed $cookie, string $expected) {
    request()->cookies->set(ViewerTimezone::COOKIE, $cookie);

    expect(ViewerTimezone::name())->toBe($expected);
})->with([
    'valid' => ['Africa/Cairo', 'Africa/Cairo'],
    'old name browsers still send' => ['Asia/Calcutta', 'Asia/Kolkata'],
    'unknown' => ['Mars/Base', 'UTC'],
    'injection' => ["UTC'; DROP TABLE users; --", 'UTC'],
    'missing' => [null, 'UTC'],
]);

test('a period starts at the viewer\'s midnight, expressed in UTC', function () {
    $this->travelTo('2026-12-31 23:30:00');
    request()->cookies->set(ViewerTimezone::COOKIE, 'Africa/Cairo');

    // 23:30 UTC is already 01:30 on 1 January in Cairo (UTC+2).
    expect(ReportPeriod::Today->startsAt()->format('Y-m-d H:i:s e'))->toBe('2026-12-31 22:00:00 UTC')
        ->and(ReportPeriod::ThisCalendarMonth->startsAt()->format('Y-m-d H:i:s e'))->toBe('2026-12-31 22:00:00 UTC');
});

test('the dashboard shows who worked today in the viewer\'s timezone', function () {
    $this->travelTo('2026-12-31 10:00:00');
    $repository = secretScanRepository();
    commitAt($repository, 'late', '2026-12-30 21:59:00');   // 23:59 yesterday in Cairo
    commitAt($repository, 'early', '2026-12-30 22:30:00');  // 00:30 today in Cairo
    commitAt($repository, 'octo', '2026-12-31 09:00:00');
    commitAt($repository, 'octo', '2026-12-31 07:15:00');

    $this->actingAs(User::factory()->admin()->create())
        ->withUnencryptedCookie(ViewerTimezone::COOKIE, 'Africa/Cairo')
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('timezone', 'Africa/Cairo')
            ->has('today_activity.people', 2)
            ->where('today_activity.summary.first_commit_at', '2026-12-31T00:30:00+02:00')
            ->where('today_activity.people.0.author_login', 'octo')
            ->where('today_activity.people.0.commits', 2)
            ->where('today_activity.people.0.first_commit_at', '2026-12-31T09:15:00+02:00')
            ->where('today_activity.people.0.last_commit_at', '2026-12-31T11:00:00+02:00')
            ->where('today_activity.people.1.author_login', 'early')
            ->where('today_activity.people.1.first_commit_at', '2026-12-31T00:30:00+02:00')
            ->etc());
});

test('a user without report access is not sent who worked today', function () {
    commitAt(secretScanRepository(), 'octo', now()->toDateTimeString());

    $this->actingAs(User::factory()->create())
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('today_activity', null)->etc());
});

test('the daily effort report groups by the viewer\'s day', function () {
    request()->cookies->set(ViewerTimezone::COOKIE, 'Africa/Cairo');

    // PostgreSQL-only SQL, so it is compiled rather than run.
    $sql = collect(DB::pretend(fn () => app(DeveloperDailyReportService::class)->handle(ReportPeriod::Today)))
        ->pluck('query')->implode("\n");

    expect($sql)->toContain("AT TIME ZONE 'UTC' AT TIME ZONE 'Africa/Cairo'");
});

test('a pushed commit is stored in UTC whatever offset it carries', function () {
    $repository = secretScanRepository();
    $this->mock(GitHubApiClient::class)->shouldReceive('commit')->andReturn([]);

    (new RecordPushActivity($repository->id, 'main', [[
        'id' => str_repeat('a', 40),
        'message' => 'Add thing',
        'timestamp' => '2026-12-31T14:00:00+02:00',
        'author' => ['username' => 'octo', 'name' => 'Octo'],
    ]]))->handle(app(GitHubApiClient::class));

    expect(DB::table('repository_commits')->value('committed_at'))->toBe('2026-12-31 12:00:00');
});
