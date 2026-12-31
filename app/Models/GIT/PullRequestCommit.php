<?php

namespace App\Models\GIT;

use App\Support\Database\Table;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

#[Fillable([
    'pull_request_id',
    'sha',
    'short_sha',
    'message',
    'author_login',
    'author_name',
    'author_email',
    'author_avatar_url',
    'committed_at',
    'additions',
    'deletions',
    'changed_files_count',
    'is_merge',
    'files',
])]
class PullRequestCommit extends Model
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
            'committed_at' => 'datetime',
            'additions' => 'integer',
            'deletions' => 'integer',
            'changed_files_count' => 'integer',
            'is_merge' => 'boolean',
            'files' => 'array',
        ];
    }

    /**
     * Count each commit once, however many pull requests carried it.
     *
     * A commit is stored for every pull request it travels through (feature into dev, dev
     * into main). It counts in the one that merged first; merge and squash commits, which
     * repeat other commits, do not count at all.
     *
     * @param  Builder<PullRequestCommit>  $query
     * @param  string|null  $alias  The alias this table has in the query, when it has one.
     */
    public function scopeCountedOnce(Builder $query, ?string $alias = null): void
    {
        $ranked = DB::table(Table::as(self::class, 'rc'))
            ->join(Table::as(PullRequest::class, 'rpr'), 'rpr.id', '=', 'rc.pull_request_id')
            ->where('rc.is_merge', false)
            ->whereNotExists(PullRequest::squashedInto('rc.sha', 'rpr.git_repository_id'))
            ->select('rc.id')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY rpr.git_repository_id, rc.sha ORDER BY CASE WHEN rpr.merged_at IS NULL THEN 1 ELSE 0 END, rpr.merged_at, rpr.number) as occurrence');

        $query->whereIn(
            ($alias ?? $this->getTable()).'.id',
            DB::query()->fromSub($ranked, 'ranked_commits')->where('occurrence', 1)->select('id'),
        );
    }

    /**
     * The pull request this pull request commit belongs to.
     */
    public function pullRequest(): BelongsTo
    {
        return $this->belongsTo(PullRequest::class);
    }
}
