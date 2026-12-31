<?php

namespace App\Services\Assistant;

use App\Ai\Agents\AssistantScopeAgent;
use App\Enums\AI\AiOperation;
use App\Services\AI\AiUsageRecorder;
use App\Services\AI\ResolvedAiProvider;
use Illuminate\Support\Str;

/**
 * Screens a message before the assistant sees it.
 *
 * Fails closed: anything but an explicit "in scope" verdict blocks the message, and a
 * provider failure is left to the caller rather than treated as a pass.
 */
class AssistantScopeGuard
{
    /** Turns of history sent along, so a short follow-up can be understood. */
    private const CONTEXT_TURNS = 4;

    /** Longest excerpt of each earlier turn, to keep the check cheap. */
    private const CONTEXT_TURN_LENGTH = 500;

    /** Seconds to wait for a verdict. */
    private const TIMEOUT_SECONDS = 15;

    /**
     * Inject the ai usage recorder this class delegates to.
     */
    public function __construct(private readonly AiUsageRecorder $usage) {}

    /**
     * Whether the message may be passed to the assistant.
     *
     * @param  array<int, array{role: string, content: string}>  $history
     */
    public function allows(string $message, array $history, ResolvedAiProvider $provider, int|string $userId): bool
    {
        $agent = new AssistantScopeAgent;
        $startedAt = microtime(true);

        $recentTurns = array_map(static fn (array $turn): array => [
            'role' => $turn['role'],
            'content' => Str::limit($turn['content'], self::CONTEXT_TURN_LENGTH),
        ], array_slice($history, -self::CONTEXT_TURNS));

        $verdict = $agent->prompt(
            $agent->buildPrompt($recentTurns, $message),
            provider: $provider->configName,
            model: $provider->model,
            timeout: self::TIMEOUT_SECONDS,
        );

        $this->usage->record(
            AiOperation::AssistantScopeCheck,
            $provider,
            $verdict->usage,
            (int) round((microtime(true) - $startedAt) * 1000),
            ['user_id' => $userId],
        );

        return data_get($verdict, 'in_scope') === true;
    }
}
