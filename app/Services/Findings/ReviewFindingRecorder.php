<?php

namespace App\Services\Findings;

use App\Enums\GIT\FindingSource;
use App\Models\GIT\PullRequest;
use App\Models\GIT\PullRequestReview;
use App\Models\GIT\PullRequestReviewFinding;

/**
 * Persists what an AI review found, keeping one row per problem in a pull request.
 *
 * Every push is reviewed again. A problem still present is the same finding, so its row
 * moves to the newest review and keeps its comment thread instead of being added again.
 */
class ReviewFindingRecorder
{
    /**
     * Store the findings of a review.
     *
     * The same key and file identify the same problem. One a person dismissed stays
     * dismissed; one that was thought fixed is reopened.
     *
     * @param  array<int, mixed>  $findings  The `findings` array from the model response.
     */
    public function record(PullRequest $pullRequest, PullRequestReview $review, array $findings): void
    {
        // Newest last, so that keyBy keeps the most recent row of an old duplicate.
        $known = PullRequestReviewFinding::query()
            ->where('pull_request_id', $pullRequest->id)
            ->where('source', FindingSource::Ai->value)
            ->where('dedupe_key', '!=', '')
            ->orderBy('created_at')
            ->get()
            ->keyBy(fn (PullRequestReviewFinding $finding): string => $this->identity($finding->dedupe_key, $finding->file));

        foreach ($findings as $finding) {
            $key = (string) data_get($finding, 'dedupe_key');
            $file = (string) data_get($finding, 'file');

            $attributes = [
                'pull_request_review_id' => $review->id,
                'title' => (string) data_get($finding, 'title'),
                'severity' => (string) data_get($finding, 'severity'),
                'category' => (string) data_get($finding, 'category'),
                'file_language' => data_get($finding, 'file_language'),
                'line' => data_get($finding, 'line'),
                'confidence' => (float) data_get($finding, 'confidence', 0.5),
                'explanation' => (string) data_get($finding, 'explanation'),
                'suggested_fix' => (string) data_get($finding, 'suggested_fix'),
            ];

            $existing = $known->get($this->identity($key, $file));

            // Reported twice in one response: two places in a file are two findings.
            if ($existing !== null && $existing->pull_request_review_id !== $review->id) {
                $existing->update($existing->resolution_type?->staysDismissed() === true
                    ? $attributes
                    : [...$attributes, 'resolved_at' => null, 'resolution_type' => null]);

                continue;
            }

            PullRequestReviewFinding::query()->create([
                ...$attributes,
                'pull_request_id' => $pullRequest->id,
                'git_repository_id' => $pullRequest->git_repository_id,
                'dedupe_key' => $key,
                'file' => $file,
            ]);
        }
    }

    /**
     * Delete a review that never reached the provider, without the findings it took over.
     *
     * Findings older than the review belong to an earlier one, so they go back to it.
     */
    public function discard(PullRequestReview $review, ?PullRequestReview $previous): void
    {
        if ($previous !== null) {
            $review->findings()
                ->where('created_at', '<', $review->created_at)
                ->update(['pull_request_review_id' => $previous->id]);
        }

        $review->delete();
    }

    /**
     * What makes two reported problems the same one.
     */
    private function identity(string $key, ?string $file): string
    {
        return $key."\n".ltrim((string) $file, '/');
    }
}
