<?php

use App\Jobs\GIT\RecordPushActivity;
use App\Models\GIT\RepositoryCommit;
use App\Services\Git\GitHubApiClient;

/*
| GitHub reports a merge commit's lines as everything the merge brought in, so counting
| one repeats commits that are already recorded.
*/

function recordPushed(string $message, array $detail): RepositoryCommit
{
    $repository = secretScanRepository();
    test()->mock(GitHubApiClient::class)->shouldReceive('commit')->andReturn($detail);

    (new RecordPushActivity($repository->id, 'main', [[
        'id' => str_repeat('a', 40),
        'message' => $message,
        'timestamp' => '2026-12-31T14:00:00Z',
        'author' => ['username' => 'octo', 'name' => 'Octo'],
    ]]))->handle(app(GitHubApiClient::class));

    return RepositoryCommit::query()->sole();
}

test('a pushed commit is a merge when it has several parents', function (string $message, array $detail, bool $expected) {
    expect(recordPushed($message, $detail)->is_merge)->toBe($expected);
})->with([
    'merge with a custom message' => ['Release 2.0', ['parents' => [['sha' => 'a'], ['sha' => 'b']]], true],
    'ordinary commit that reads like a merge' => ["Merge branch 'x' handling", ['parents' => [['sha' => 'a']]], false],
    'parents unknown, GitHub merge message' => ['Merge pull request #5 from acme/dev', [], true],
    'parents unknown, ordinary message' => ['Merge the two login forms', [], false],
]);

test('the migration marks merges recorded before the column existed', function () {
    $repository = secretScanRepository();
    $messages = [
        'Merge pull request #1005 from acme/dev',
        "Merge branch 'main' into dev",
        "Merge remote-tracking branch 'origin/dev'",
        'Merge the two login forms',
        'fix: locate login logs',
    ];

    $migration = require database_path('migrations/2026_12_31_120000_add_is_merge_to_repository_commits.php');
    $migration->down();
    foreach ($messages as $i => $message) {
        RepositoryCommit::query()->create([
            'git_repository_id' => $repository->id, 'sha' => sha1((string) $i), 'message' => $message,
        ]);
    }
    $migration->up();

    expect(RepositoryCommit::query()->where('is_merge', true)->pluck('message')->all())
        ->toEqualCanonicalizing(array_slice($messages, 0, 3));
});
