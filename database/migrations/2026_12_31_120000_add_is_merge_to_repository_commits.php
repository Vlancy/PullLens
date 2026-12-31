<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Apply the schema change.
     */
    public function up(): void
    {
        Schema::table('repository_commits', function (Blueprint $table) {
            $table->boolean('is_merge')->default(false)->after('changed_files_count');
        });

        // Parents were never stored, so existing merges are recognised by the messages
        // git and GitHub write.
        DB::table('repository_commits')
            ->where(static fn ($query) => $query
                ->where('message', 'like', 'Merge pull request #%')
                ->orWhere('message', 'like', "Merge branch '%")
                ->orWhere('message', 'like', "Merge remote-tracking branch '%"))
            ->update(['is_merge' => true]);
    }

    /**
     * Reverse the schema change.
     */
    public function down(): void
    {
        Schema::table('repository_commits', function (Blueprint $table) {
            $table->dropColumn('is_merge');
        });
    }
};
