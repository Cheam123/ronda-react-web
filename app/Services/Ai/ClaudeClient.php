<?php

namespace App\Services\Ai;

use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use Illuminate\Support\Facades\Log;

/**
 * Claude, through the Claude API and the official Anthropic PHP SDK. Used for
 * the manager daily digest and the rep assistant on the outlet page (visit
 * brief, Ask Ronda, follow-up drafts).
 *
 * The key comes from the Claude Console (ANTHROPIC_API_KEY); settings live in
 * config/ife.php (claude.*). isConfigured() is false without a key; callers
 * then use their template fallback rather than calling out, so the app works
 * without AI.
 */
class ClaudeClient
{
    /** The model when CLAUDE_MODEL is not set: Claude Haiku 5.5, the lowest-cost Claude. */
    private const DEFAULT_MODEL = 'claude-haiku-5-5';

    /**
     * Models that reject output_config.effort without a beta header: Haiku
     * 4.5, Sonnet 4.5, Opus 4.5 and older. They answer at their own default.
     */
    private const NO_EFFORT = '/claude-(3|haiku-4-5|sonnet-4-5|sonnet-4-2|opus-4-1|opus-4-2|opus-4-5)/';

    /** @param array<string, mixed> $requestOptions SDK request options (tests pass a fake transport here). */
    public function __construct(private array $requestOptions = [])
    {
    }

    public function isConfigured(): bool
    {
        return (bool) config('ife.claude.enabled', false) && !empty(config('ife.claude.api_key'));
    }

    public function model(): string
    {
        return (string) (config('ife.claude.model') ?: self::DEFAULT_MODEL);
    }

    /**
     * One request, one text answer.
     *
     * @return array{text: string, input_tokens: int, output_tokens: int, cache_read_tokens: int, model: string, stop_reason: string}
     * @throws \RuntimeException when Claude is not configured, the call fails,
     *                           Claude declines, or no text comes back
     */
    public function complete(string $system, string $prompt, ?string $effort = null): array
    {
        return $this->chat([$system], [['role' => 'user', 'content' => $prompt]], $effort);
    }

    /**
     * A conversation: the system prompt as one or more text blocks, then the
     * turns so far (user first, alternating). With $cache the last system
     * block is a prompt-cache breakpoint, so the next turns of the same chat
     * reuse the outlet's facts instead of paying for them again.
     *
     * @param string[] $system
     * @param array<int, array{role: string, content: string}> $messages
     * @param string|null $effort low | medium | high; null leaves the model's default (always, on models in NO_EFFORT)
     * @param int|null $maxTokens the answer's ceiling, thinking included; null is claude.max_tokens
     * @return array{text: string, input_tokens: int, output_tokens: int, cache_read_tokens: int, model: string, stop_reason: string}
     * @throws \RuntimeException as complete()
     */
    public function chat(array $system, array $messages, ?string $effort = null, bool $cache = false, ?int $maxTokens = null): array
    {
        if (!$this->isConfigured()) {
            throw new \RuntimeException('Claude is not configured.');
        }

        $blocks = array_map(fn (string $text) => ['type' => 'text', 'text' => $text], array_values($system));
        if ($cache && $blocks) {
            $blocks[count($blocks) - 1]['cacheControl'] = ['type' => 'ephemeral'];
        }

        try {
            $message = (new Client(apiKey: (string) config('ife.claude.api_key'), requestOptions: $this->requestOptions))->messages->create(
                maxTokens: $maxTokens ?? (int) config('ife.claude.max_tokens', 16000),
                messages: $messages,
                model: $this->model(),
                outputConfig: $effort && !preg_match(self::NO_EFFORT, $this->model()) ? ['effort' => $effort] : null,
                system: $blocks,
            );
        } catch (AnthropicException $e) {
            throw new \RuntimeException('Claude call failed: ' . $e->getMessage(), 0, $e);
        }

        // A policy decline: the digest and brief fall back to their templates.
        if ($message->stopReason === 'refusal') {
            throw new \RuntimeException('Claude declined the request.');
        }

        $text = '';
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $text .= $block->text;
            }
        }

        if (trim($text) === '') {
            throw new \RuntimeException('Claude returned no text (stop reason: ' . ($message->stopReason ?? 'unknown') . ').');
        }

        $this->measure($message);

        return [
            'text'              => trim($text),
            'input_tokens'      => (int) $message->usage->inputTokens,
            'output_tokens'     => (int) $message->usage->outputTokens,
            'cache_read_tokens' => (int) ($message->usage->cacheReadInputTokens ?? 0),
            'model'             => (string) ($message->model ?: $this->model()),
            // "max_tokens" when the answer hit its ceiling and was cut short.
            'stop_reason'       => (string) ($message->stopReason ?? ''),
        ];
    }

    /**
     * One line in the metrics log per call, which CloudWatch turns into the
     * ClaudeInputTokens / ClaudeOutputTokens metrics. A logging problem never
     * costs the rep their answer.
     */
    private function measure(object $message): void
    {
        try {
            Log::channel('metrics')->info('claude', [
                'model'             => (string) ($message->model ?: $this->model()),
                'input_tokens'      => (int) $message->usage->inputTokens,
                'output_tokens'     => (int) $message->usage->outputTokens,
                'cache_read_tokens' => (int) ($message->usage->cacheReadInputTokens ?? 0),
            ]);
        } catch (\Throwable) {
            // Nothing to do: the answer matters more than the measurement.
        }
    }
}
