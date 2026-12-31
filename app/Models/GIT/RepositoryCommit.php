<?php

namespace App\Models\GIT;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'git_repository_id',
    'sha',
    'pull_request_id',
    'branch',
    'author_login',
    'author_name',
    'author_email',
    'author_avatar_url',
    'message',
    'additions',
    'deletions',
    'changed_files_count',
    'is_merge',
    'committed_at',
    'stats_synced',
])]
class RepositoryCommit extends Model
{
    use HasUuids;

    /**
     * Attribute casts for this model.
     *      *
     *      * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'additions' => 'integer',
            'deletions' => 'integer',
            'changed_files_count' => 'integer',
            'is_merge' => 'boolean',
            'committed_at' => 'datetime',
            'stats_synced' => 'boolean',
        ];
    }

    /**
     * Whether a commit is a merge: it has several parents or, when GitHub's answer did
     * not include them, carries a message git or GitHub writes for merges.
     *
     * @param  array<int, mixed>|null  $parents
     */
    public static function detectMerge(?array $parents, ?string $message): bool
    {
        return $parents !== null
            ? count($parents) > 1
            : preg_match("/^Merge (pull request #|branch '|remote-tracking branch ')/", (string) $message) === 1;
    }

    /**
     * Leave out merge commits when counting work.
     *
     * GitHub reports a merge's lines as everything it brought in, which repeats commits
     * already recorded and credits them to whoever merged. A squash commit repeats its
     * pull request's commits the same way.
     *
     * @param  Builder<RepositoryCommit>  $query
     */
    public function scopeWithoutMerges(Builder $query): void
    {
        $query->where('is_merge', false)->whereNotExists(PullRequest::squashedInto(
            $this->qualifyColumn('sha'),
            $this->qualifyColumn('git_repository_id'),
        ));
    }

    /**
     * The git repository this repository commit belongs to.
     */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(GitRepository::class, 'git_repository_id');
    }

    /**
     * The pull request this repository commit belongs to.
     */
    public function pullRequest(): BelongsTo
    {
        return $this->belongsTo(PullRequest::class);
    }
}
