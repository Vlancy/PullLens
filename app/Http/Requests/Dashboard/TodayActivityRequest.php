<?php

namespace App\Http\Requests\Dashboard;

use App\Enums\Users\UserPermission;
use App\Models\GIT\GitRepository;
use App\Services\Dashboard\TodayActivityService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates the filters on the Today Activities page.
 */
class TodayActivityRequest extends FormRequest
{
    public const PER_PAGE = 20;

    /**
     * Whether the current user may perform this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->hasPermission(UserPermission::ViewReports) ?? false;
    }

    /**
     * Validation rules for this request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'repo_id' => ['nullable', 'uuid', Rule::exists(GitRepository::class, 'id')],
            'sort' => ['nullable', 'string', Rule::in(TodayActivityService::SORTS)],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * The developer name to search for, or null when the box is empty.
     */
    public function keyword(): ?string
    {
        return $this->filled('search') ? trim((string) $this->validated('search')) : null;
    }

    /**
     * The repository to narrow to, if any.
     */
    public function repositoryId(): ?string
    {
        return $this->filled('repo_id') ? (string) $this->validated('repo_id') : null;
    }

    /**
     * The order of the people list; whoever committed last comes first by default.
     */
    public function sort(): string
    {
        return $this->filled('sort') ? (string) $this->validated('sort') : TodayActivityService::SORT_RECENT;
    }

    /**
     * The filter state echoed back so the controls stay in sync with the URL.
     *
     * @return array<string, string>
     */
    public function filterState(): array
    {
        return [
            'search' => $this->keyword() ?? '',
            'repo_id' => $this->repositoryId() ?? '',
            'sort' => $this->sort(),
        ];
    }
}
