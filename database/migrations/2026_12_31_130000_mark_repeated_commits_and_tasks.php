<?php

use App\Models\GIT\PullRequest;
use App\Services\Tasks\RepeatedTaskMarker;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Flag merges among pull request commits, and tasks a later pull request only carried on.
     */
    public function up(): void
    {
        Schema::table('pull_request_commits', function (Blueprint $table) {
            $table->boolean('is_merge')->default(false)->after('changed_files_count');
            $table->index('sha');
        });

        Schema::table('pull_requests', function (Blueprint $table) {
            $table->index(['git_repository_id', 'merge_commit_sha']);
        });

        Schema::table('pull_request_tasks', function (Blueprint $table) {
            $table->boolean('is_repeat')->default(false)->after('dedupe_key');
        });

        // Parents were never stored, so existing merges are recognised by the messages
        // git and GitHub write.
        DB::table('pull_request_commits')
            ->where(static fn ($query) => $query
                ->where('message', 'like', 'Merge pull request #%')
                ->orWhere('message', 'like', "Merge branch '%")
                ->orWhere('message', 'like', "Merge remote-tracking branch '%"))
            ->update(['is_merge' => true]);

        // Oldest merge first: whether a task is a repeat depends on the ones before it.
        $marker = app(RepeatedTaskMarker::class);

        PullRequest::query()
            ->whereHas('tasks')
            ->orderByRaw('CASE WHEN merged_at IS NULL THEN 1 ELSE 0 END')
            ->orderBy('merged_at')
            ->orderBy('id')
            ->pluck('id')
            ->each(static fn (string $id) => $marker->mark(PullRequest::query()->findOrFail($id)));
    }

    /**
     * Reverse the schema change.
     */
    public function down(): void
    {
        Schema::table('pull_request_tasks', function (Blueprint $table) {
            $table->dropColumn('is_repeat');
        });

        Schema::table('pull_requests', function (Blueprint $table) {
            $table->dropIndex(['git_repository_id', 'merge_commit_sha']);
        });

        Schema::table('pull_request_commits', function (Blueprint $table) {
            $table->dropIndex(['sha']);
            $table->dropColumn('is_merge');
        });
    }
};
