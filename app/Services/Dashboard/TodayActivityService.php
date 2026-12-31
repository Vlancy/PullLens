<?php

namespace App\Services\Dashboard;

use App\Models\GIT\RepositoryCommit;
use App\Support\Access\RepositoryScope;
use App\Support\Reports\ReportPeriod;
use App\Support\Time\ViewerTimezone;
use Illuminate\Support\Facades\DB;

/**
 * Who has committed today, and when they started.
 *
 * "Today" is the viewer's calendar day. Only commits are counted, so someone who spent
 * the day reviewing does not appear.
 */
class TodayActivityService
{
    /**
     * One row per developer, earliest first commit first.
     *
     * @return array<int, array{author_login: string, author_name: ?string, author_avatar_url: ?string, commits: int, first_commit_at: ?string, last_commit_at: ?string}>
     */
    public function handle(RepositoryScope $scope): array
    {
        return $scope->applyTo(RepositoryCommit::query())
            ->whereNotNull('author_login')
            ->where('committed_at', '>=', ReportPeriod::Today->startsAt())
            // Commit dates come from the author's machine, whose clock may run ahead.
            ->where('committed_at', '<', ViewerTimezone::now()->addDay()->startOfDay()->utc())
            ->select([
                'author_login',
                DB::raw('MAX(author_name) as author_name'),
                DB::raw('MAX(author_avatar_url) as author_avatar_url'),
                DB::raw('COUNT(*) as commits'),
                DB::raw('MIN(committed_at) as first_commit_at'),
                DB::raw('MAX(committed_at) as last_commit_at'),
            ])
            ->groupBy('author_login')
            ->orderBy('first_commit_at')
            ->orderBy('author_login')
            ->get()
            ->map(static fn (object $row): array => [
                'author_login' => $row->author_login,
                'author_name' => $row->author_name,
                'author_avatar_url' => $row->author_avatar_url,
                'commits' => (int) $row->commits,
                'first_commit_at' => ViewerTimezone::iso($row->first_commit_at),
                'last_commit_at' => ViewerTimezone::iso($row->last_commit_at),
            ])
            ->all();
    }
}
