<?php

namespace App\Services\Ai;

use Anthropic\Bedrock\Client as BedrockClient;
use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;

/**
 * Claude, through the official Anthropic PHP SDK. Used for the manager daily
 * digest and the rep assistant on the outlet page (visit brief, Ask Ronda,
 * follow-up drafts).
 *
 * By default it calls the Claude API with a key from the Claude Console
 * (ANTHROPIC_API_KEY). With CLAUDE_PROVIDER=bedrock it calls Claude on
 * Amazon Bedrock instead, through the bedrock-runtime endpoint, which takes
 * the global and geo model IDs (global.…, au.…) in every Region that offers
 * Claude. Settings live in config/ife.php (claude.*).
 * isConfigured() is false when the chosen provider has no credentials;
 * callers then use their template fallback rather than calling out, so the
 * app works without AI.
 */
class ClaudeClient
{
    /** The Claude API model when CLAUDE_MODEL is not set. */
    private const DEFAULT_MODEL = 'claude-opus-5-5';

    /**
     * The Bedrock model when CLAUDE_MODEL is not set: Claude Haiku 4.5, the
     * lowest-cost Claude this AWS account has access to, through the global
     * profile (AWS may answer from any Region). The au. profile keeps
     * requests in Australia; global.anthropic.claude-haiku-5-5 costs a tenth
     * as much once the account has access to it.
     */
    private const DEFAULT_BEDROCK_MODEL = 'global.anthropic.claude-haiku-4-5-20251001-v1:0';

    /**
     * Models that reject output_config.effort without a beta header: Haiku
     * 4.5, Sonnet 4.5, Opus 4.5 and older. They answer at their own default.
     */
    private const NO_EFFORT = '/claude-(3|haiku-4-5|sonnet-4-5|sonnet-4-2|opus-4-1|opus-4-2|opus-4-5)/';

    /** @param array<string, mixed> $requestOptions SDK request options (tests pass a fake transport here). */
    public function __construct(private array $requestOptions = [])
    {
    }

    /**
     * On the Claude API, a request Claude declines for policy reasons is
     * retried once on the server's default fallback model, so a false
     * positive doesn't leave the rep with nothing. Bedrock has no such
     * option.
     */
    private const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    public function isConfigured(): bool
    {
        $config = config('ife.claude', []);

        if (!($config['enabled'] ?? false)) {
            return false;
        }

        if ($this->onBedrock()) {
            $bedrock = $config['bedrock'] ?? [];

            return !empty($bedrock['api_key']) || (!empty($bedrock['key']) && !empty($bedrock['secret']));
        }

        return !empty($config['api_key']);
    }

    public function model(): string
    {
        return (string) (config('ife.claude.model') ?: ($this->onBedrock() ? self::DEFAULT_BEDROCK_MODEL : self::DEFAULT_MODEL));
    }

    /**
     * One request, one text answer.
     *
     * @return array{text: string, input_tokens: int, output_tokens: int, cache_read_tokens: int, model: string}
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

        $request = [
            'maxTokens'    => $maxTokens ?? (int) config('ife.claude.max_tokens', 16000),
            'messages'     => $messages,
            'model'        => $this->model(),
            'outputConfig' => $effort && !preg_match(self::NO_EFFORT, $this->model()) ? ['effort' => $effort] : null,
            'system'       => $blocks,
        ];

        try {
            $message = $this->onBedrock()
                ? $this->bedrockClient()->messages->create(...$request)
                : (new Client(apiKey: (string) config('ife.claude.api_key'), requestOptions: $this->requestOptions))->beta->messages->create(
                    ...$request,
                    fallbacks: 'default',
                    betas: [self::FALLBACK_BETA],
                );
        } catch (AnthropicException $e) {
            throw new \RuntimeException('Claude call failed: ' . $e->getMessage(), 0, $e);
        }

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

        return [
            'text'              => trim($text),
            'input_tokens'      => (int) $message->usage->inputTokens,
            'output_tokens'     => (int) $message->usage->outputTokens,
            'cache_read_tokens' => (int) ($message->usage->cacheReadInputTokens ?? 0),
            // The model that answered: a fallback model when the first one declined.
            'model'             => (string) ($message->model ?: $this->model()),
            // "max_tokens" when the answer hit its ceiling and was cut short.
            'stop_reason'       => (string) ($message->stopReason ?? ''),
        ];
    }

    private function onBedrock(): bool
    {
        return config('ife.claude.provider') === 'bedrock';
    }

    /** A Bedrock API key when there is one (sent as a bearer token), else the access key pair (SigV4). */
    private function bedrockClient(): BedrockClient
    {
        $config = config('ife.claude.bedrock', []);
        $region = ($config['region'] ?? null) ?: 'us-east-1';

        if (!empty($config['api_key'])) {
            return BedrockClient::withApiKey((string) $config['api_key'], $region, requestOptions: $this->requestOptions);
        }

        return BedrockClient::withCredentials(
            (string) $config['key'],
            (string) $config['secret'],
            $region,
            ($config['session'] ?? null) ?: null,
            requestOptions: $this->requestOptions,
        );
    }
}
