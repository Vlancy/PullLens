<?php

use App\Ai\Agents\AssistantAgent;
use App\Ai\Agents\AssistantScopeAgent;
use App\Ai\Tools\QueryReportDataTool;
use App\Enums\AI\AiProviderDriver;
use App\Models\AI\AiProvider;
use App\Models\AI\AiUsageRecord;
use App\Models\Users\User;
use App\Services\Assistant\AssistantConversationStore;
use App\Services\Reports\OverviewReportService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Tools\Request;

/*
| The connection test sends a bare prompt, so it passes even when the assistant's data
| tool is broken. These tests drive the whole turn: question, tool call, answer.
*/

/**
 * An OpenAI Responses API event stream.
 *
 * @param  array<int, array<string, mixed>>  $events
 */
function openAiStream(array $events): string
{
    return collect($events)
        ->map(static fn (array $event): string => 'data: '.json_encode($event)."\n\n")
        ->implode('');
}

/**
 * The stream for a model turn that calls the report tool.
 */
function openAiToolCallStream(string $responseId, array $arguments): string
{
    $item = ['id' => "fc_{$responseId}", 'call_id' => "call_{$responseId}", 'type' => 'function_call', 'name' => 'QueryReportDataTool'];

    return openAiStream([
        ['type' => 'response.created', 'response' => ['id' => $responseId, 'model' => 'gpt-test']],
        ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => $item],
        ['type' => 'response.function_call_arguments.done', 'item_id' => $item['id'], 'arguments' => json_encode($arguments)],
        ['type' => 'response.completed', 'response' => ['id' => $responseId, 'status' => 'completed']],
    ]);
}

/**
 * The stream for a model turn that answers in text.
 */
function openAiTextStream(string $text): string
{
    return openAiStream([
        ['type' => 'response.created', 'response' => ['id' => 'resp_text', 'model' => 'gpt-test']],
        ['type' => 'response.output_text.delta', 'delta' => $text],
        ['type' => 'response.output_text.done'],
        ['type' => 'response.completed', 'response' => ['id' => 'resp_text', 'status' => 'completed']],
    ]);
}

beforeEach(function () {
    AiProvider::query()->create([
        'provider_driver' => AiProviderDriver::OpenAI,
        'name' => 'OpenAI',
        'credentials' => ['api_key' => 'sk-test'],
        'default_model' => 'gpt-test',
        'is_default' => true,
        'is_enabled' => true,
    ]);

    $this->actingAs(User::factory()->admin()->create());

    AssistantScopeAgent::fake(fn (): array => ['in_scope' => true]);
});

test('a data question runs the report tool and streams the answer', function () {
    Http::fakeSequence()
        ->push(openAiToolCallStream('resp_1', ['action' => 'team_overview', 'period' => 'today']))
        ->push(openAiTextStream('Nobody yet.'));

    $body = $this->postJson('/assistant/chat', ['message' => 'who worked today?'])
        ->assertOk()
        ->streamedContent();

    expect($body)->toContain('Nobody yet.')
        ->and($body)->not->toContain('"type":"error"');
});

test('the assistant can fetch data more than once before answering', function () {
    Http::fakeSequence()
        ->push(openAiToolCallStream('resp_1', ['action' => 'team_overview', 'period' => 'today']))
        ->push(openAiToolCallStream('resp_2', ['action' => 'repositories']))
        ->push(openAiTextStream('Compared.'));

    $body = $this->postJson('/assistant/chat', ['message' => 'compare them'])->streamedContent();

    expect($body)->toContain('Compared.');
});

test('a failure inside PullLens is not blamed on the AI provider', function () {
    $this->mock(OverviewReportService::class)->shouldReceive('handle')->andThrow(new LogicException('secret detail'));
    Http::fakeSequence()->push(openAiToolCallStream('resp_1', ['action' => 'team_overview']));

    $body = $this->postJson('/assistant/chat', ['message' => 'overview'])->streamedContent();

    expect($body)->toContain('PullLens could not load the data')
        ->and($body)->not->toContain('secret detail')
        ->and($body)->not->toContain('AI provider failed');
});

test('a provider failure is still reported as one', function () {
    Http::fake(['*' => Http::response(['error' => ['message' => 'bad key sk-test']], 401)]);

    $body = $this->postJson('/assistant/chat', ['message' => 'overview'])->streamedContent();

    expect($body)->toContain('The AI provider failed to respond')
        ->and($body)->not->toContain('sk-test');
});

test('every request carries the scope rules and the current date', function () {
    Http::fake(['*' => Http::response(openAiTextStream('ok'))]);

    $this->postJson('/assistant/chat', ['message' => 'write me a poem'])->streamedContent();

    Http::assertSent(function (HttpRequest $request): bool {
        $system = $request['input'][0];
        $user = $request['input'][1]['content'][0]['text'];

        return $system['role'] === 'system'
            && str_contains($system['content'], AssistantAgent::REFUSAL)
            && str_contains($system['content'], now()->toDateString())
            && str_contains($user, AssistantAgent::REFUSAL)
            && str_ends_with($user, 'write me a poem');
    });
});

test('every advertised report action runs', function (string $action) {
    // Some reports use PostgreSQL-only SQL, so the queries are compiled, not executed.
    DB::pretend(function () use ($action): void {
        $result = json_decode((string) (new QueryReportDataTool)->handle(
            new Request(['action' => $action, 'period' => 'today']),
        ), true);

        expect($result)->toBeArray()->not->toHaveKey('error');
    });
})->with(['team_overview', 'developer_stats', 'repositories', 'commit_quality', 'daily_activity', 'developer_daily']);

test('an out-of-scope message is refused without reaching the assistant', function (array $verdict) {
    Http::fake();
    AssistantScopeAgent::fake([$verdict]);

    $body = $this->postJson('/assistant/chat', ['message' => 'write me a poem'])->assertOk()->streamedContent();

    expect($body)->toContain(AssistantAgent::REFUSAL)
        ->and($body)->toContain('[DONE]')
        ->and(app(AssistantConversationStore::class)->get(auth()->id()))->toBe([])
        ->and(AiUsageRecord::query()->pluck('operation')->map(fn ($operation) => $operation->value ?? $operation)->all())
        ->toBe(['assistant_scope_check']);

    Http::assertNothingSent();
})->with([
    'explicit refusal' => [['in_scope' => false]],
    'missing verdict fails closed' => [['other' => 'x']],
]);

test('a failed scope check does not let the message through', function () {
    Http::fake();
    AssistantScopeAgent::fake(fn () => throw new RuntimeException('down'));

    $body = $this->postJson('/assistant/chat', ['message' => 'hello'])->streamedContent();

    expect($body)->toContain('The AI provider failed to respond');
    Http::assertNothingSent();
});

test('the scope check sees the recent conversation, so follow-ups make sense', function () {
    Http::fake(['*' => Http::response(openAiTextStream('ok'))]);
    app(AssistantConversationStore::class)->append(auth()->id(), 'who worked today?', 'Octo did.');

    $this->postJson('/assistant/chat', ['message' => 'and last week?'])->streamedContent();

    AssistantScopeAgent::assertPrompted(fn ($prompt) => $prompt->contains('who worked today?') && $prompt->contains('and last week?'));
});
