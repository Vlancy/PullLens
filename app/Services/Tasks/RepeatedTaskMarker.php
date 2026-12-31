<?php

namespace App\Services\Tasks;

use App\Models\GIT\PullRequest;
use App\Models\GIT\PullRequestCommit;
use App\Models\GIT\PullRequestTask;
use App\Models\GIT\PullRequestTaskLink;
use Illuminate\Database\Eloquent\Builder;

/**
 * Flags tasks that a pull request only carried onwards.
 *
 * Merging dev into main brings along commits that earlier pull requests delivered, and
 * its review describes that work again. A task is a repeat when every commit behind it
 * already arrived through an earlier merged pull request that has tasks of its own.
 * Repeats are flagged rather than deleted, so the decision can be revisited.
 */
class RepeatedTaskMarker
{
    /**
     * Inject the task linker this class delegates to.
     */
    public function __construct(private readonly TaskLinker $linker) {}

    /**
     * Set or clear the repeat flag on each of the pull request's tasks.
     */
    public function mark(PullRequest $pullRequest): void
    {
        $tasks = PullRequestTask::query()->where('pull_request_id', $pullRequest->id)->get();

        if ($tasks->isEmpty()) {
            return;
        }

        $commits = PullRequestCommit::query()
            ->where('pull_request_id', $pullRequest->id)
            ->where('is_merge', false)
            ->get(['sha', 'files']);
        $carried = $this->alreadyDelivered($pullRequest, $commits->pluck('sha')->all());
        $changed = [];

        foreach ($tasks as $task) {
            $files = array_map($this->normalize(...), (array) $task->files);
            $behind = $commits->filter(fn (PullRequestCommit $commit): bool => array_intersect(
                $files,
                array_map($this->normalize(...), (array) $commit->files),
            ) !== []);

            // Without a matching file, the whole pull request has to be old work.
            $behind = $behind->isEmpty() ? $commits : $behind;
            $isRepeat = $behind->isNotEmpty()
                && $behind->every(static fn (PullRequestCommit $commit): bool => isset($carried[$commit->sha]));

            if ($task->is_repeat !== $isRepeat) {
                $task->update(['is_repeat' => $isRepeat]);
                $changed[] = $task->id;
            }
        }

        if ($changed !== []) {
            // A repeat says nothing about the tasks it links to, so their status can change.
            $this->linker->refreshStatuses(PullRequestTaskLink::query()
                ->whereIn('task_id', $changed)
                ->pluck('related_task_id')
                ->unique()
                ->all());
        }
    }

    /**
     * Which of the commits arrived through an earlier merged pull request with tasks,
     * either as themselves or as the squash of that pull request.
     *
     * @param  array<int, string>  $shas
     * @return array<string, true>
     */
    private function alreadyDelivered(PullRequest $pullRequest, array $shas): array
    {
        $earlier = PullRequest::query()
            ->where('git_repository_id', $pullRequest->git_repository_id)
            ->whereKeyNot($pullRequest->id)
            ->whereNotNull('merged_at')
            ->when($pullRequest->merged_at, fn (Builder $q) => $q->where('merged_at', '<', $pullRequest->merged_at))
            ->whereHas('tasks', fn (Builder $q) => $q->where('is_repeat', false));

        $same = PullRequestCommit::query()
            ->whereIn('sha', $shas)
            ->whereIn('pull_request_id', (clone $earlier)->select('id'))
            ->pluck('sha');

        $squashed = (clone $earlier)
            ->whereIn('merge_commit_sha', $shas)
            ->pluck('merge_commit_sha');

        return array_fill_keys($same->concat($squashed)->all(), true);
    }

    /**
     * A repository-relative path without a leading slash, as TaskAuthorResolver compares them.
     */
    private function normalize(mixed $path): string
    {
        return ltrim(trim((string) $path), '/');
    }
}
