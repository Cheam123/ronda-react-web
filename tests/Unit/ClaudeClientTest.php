<?php

namespace Tests\Unit;

use App\Services\Ai\ClaudeClient;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Tests\TestCase;

/**
 * How Claude is called: the Claude API with a Claude Console key, Claude
 * Haiku 5.5 unless another model is chosen, and nothing at all without a key.
 */
class ClaudeClientTest extends TestCase
{
    private function settings(array $claude): void
    {
        config(['ife.claude' => array_replace([
            'enabled'    => true,
            'api_key'    => null,
            'model'      => null,
            'max_tokens' => 16000,
        ], $claude)]);
    }

    public function test_the_claude_api_needs_a_console_key()
    {
        $this->settings([]);
        $this->assertFalse((new ClaudeClient())->isConfigured());

        $this->settings(['api_key' => 'test-key']);
        $this->assertTrue((new ClaudeClient())->isConfigured());
        $this->assertSame('claude-haiku-5-5', (new ClaudeClient())->model());

        // Switched off, a key changes nothing.
        $this->settings(['api_key' => 'test-key', 'enabled' => false]);
        $this->assertFalse((new ClaudeClient())->isConfigured());
    }

    public function test_the_model_can_be_chosen()
    {
        $this->settings(['api_key' => 'test-key', 'model' => 'claude-sonnet-5-5']);

        $this->assertSame('claude-sonnet-5-5', (new ClaudeClient())->model());
    }

    public function test_without_a_key_nothing_is_sent()
    {
        $this->settings([]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Claude is not configured.');
        (new ClaudeClient())->complete('System', 'Hello');
    }

    public function test_an_ask_ronda_call_reaches_the_claude_api()
    {
        [$answer, $request] = $this->ask();

        // Read by block type: Haiku 5.5 can open with a thinking block.
        $this->assertSame('They ordered the espresso blend.', $answer['text']);
        $this->assertSame(1000, $answer['cache_read_tokens']);

        $this->assertSame('https://api.anthropic.com/v1/messages', (string) $request->getUri());
        $this->assertSame('test-key', $request->getHeaderLine('x-api-key'));

        $body = json_decode((string) $request->getBody(), true);
        $this->assertSame('claude-haiku-5-5', $body['model']);
        $this->assertSame(2000, $body['max_tokens']);
        $this->assertSame(['effort' => 'low'], $body['output_config']);
        $this->assertSame(['type' => 'ephemeral'], $body['system'][0]['cache_control']);
        $this->assertArrayNotHasKey('fallbacks', $body, 'Haiku 5.5 has no server-side fallback');
    }

    public function test_each_call_writes_its_tokens_to_the_metrics_log()
    {
        $dir = storage_path('framework/testing/metrics-' . uniqid());
        config(['logging.channels.metrics.path' => $dir . '/metrics.log']);

        $this->ask();

        $files = glob($dir . '/metrics*.log');
        $this->assertCount(1, $files, 'The daily metrics file was written');
        $line = json_decode(trim(file_get_contents($files[0])), true);
        $this->assertSame('claude', $line['message']);
        $this->assertSame(['model' => 'claude-haiku-5-5', 'input_tokens' => 1200, 'output_tokens' => 40, 'cache_read_tokens' => 1000], $line['context']);

        array_map('unlink', $files);
        rmdir($dir);
    }

    public function test_effort_goes_only_to_models_that_take_it()
    {
        [, $request] = $this->ask('claude-haiku-4-5');

        $this->assertArrayNotHasKey('output_config', json_decode((string) $request->getBody(), true));
    }

    /**
     * One Ask Ronda-sized call, answered by a fake transport.
     *
     * @return array{0: array, 1: \Psr\Http\Message\RequestInterface} the answer and the request sent
     */
    private function ask(?string $model = null): array
    {
        $this->settings(['api_key' => 'test-key', 'model' => $model]);

        $sent    = [];
        $handler = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id'            => 'msg_1',
            'type'          => 'message',
            'role'          => 'assistant',
            'model'         => $model ?? 'claude-haiku-5-5',
            'content'       => [['type' => 'thinking', 'thinking' => '', 'signature' => 'sig'], ['type' => 'text', 'text' => 'They ordered the espresso blend.']],
            'stop_reason'   => 'end_turn',
            'stop_sequence' => null,
            'usage'         => ['input_tokens' => 1200, 'output_tokens' => 40, 'cache_read_input_tokens' => 1000],
        ]))]));
        $handler->push(Middleware::history($sent));

        $answer = (new ClaudeClient(['transporter' => new Guzzle(['handler' => $handler]), 'maxRetries' => 0]))
            ->chat(['Outlet facts'], [['role' => 'user', 'content' => 'What did they order?']], 'low', cache: true, maxTokens: 2000);

        return [$answer, $sent[0]['request']];
    }
}
