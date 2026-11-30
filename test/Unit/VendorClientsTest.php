<?php

declare(strict_types=1);

namespace Mercurius\Llm\Test\Unit;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\Anthropic\AnthropicClient;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\Message;
use Mercurius\Llm\OpenAI\ResponsesClient;
use Mercurius\Llm\OpenAI\ResponsesMapper;
use Mercurius\Llm\Test\Support\FakeHttp;
use Mercurius\Llm\ToolDefinition;

/**
 * xAI on the Responses API; MiniMax and the TokenPlan of Tencent on the Messages API.
 */
final class VendorClientsTest extends AsyncTestCase
{
    /** @return array<array-key, mixed> */
    private static function arrayAt(mixed $data, string|int ...$path): array
    {
        foreach ($path as $key) {
            self::assertIsArray($data);
            self::assertArrayHasKey($key, $data);
            /** @var mixed $data */
            $data = $data[$key];
        }
        self::assertIsArray($data);

        return $data;
    }

    private const RESPONSE = '{"id":"r1","model":"grok-4.6","status":"completed","output":[{"type":"message","role":"assistant",'
        . '"content":[{"type":"output_text","text":"Hi"}]}],"usage":{"input_tokens":10,"output_tokens":2}}';

    private const MESSAGE = '{"id":"m1","type":"message","role":"assistant","model":"MiniMax-M3","content":[{"type":"text","text":"Hi"}],'
        . '"stop_reason":"end_turn","usage":{"input_tokens":10,"output_tokens":2}}';

    public function testXaiNamesTheAgentAndSendsAnEffortOnlyWhereGrokTakesOne(): void
    {
        $http = (new FakeHttp())->respond(200, self::RESPONSE)->respond(200, self::RESPONSE);
        $client = ResponsesClient::xai($http->client(), 'xai-key', '3.1.0');

        $response = $client->complete(new ChatRequest('grok-4.6', [Message::system('S'), Message::user('Hi')], maxTokens: 100, reasoningEffort: 'max'));
        $sent = $http->requests[0];
        self::assertSame('https://api.x.ai/v1/responses', (string) $sent->getUri());
        self::assertSame('Bearer xai-key', $sent->getHeader('authorization'));
        self::assertSame('Mercurius/3.1.0', $sent->getHeader('user-agent'));
        self::assertSame('Mercurius', $sent->getHeader('x-title'));
        $body = $http->lastPayload();
        self::assertSame(['effort' => 'xhigh'], $body['reasoning'], 'Grok 4.6 stops at xhigh');
        self::assertFalse($body['store']);
        self::assertSame('Hi', $response->text);

        $client->complete(new ChatRequest('grok-4-fast', [Message::user('Hi')], reasoningEffort: 'high'));
        self::assertArrayNotHasKey('reasoning', $http->lastPayload(), 'a Grok outside the list refuses an effort');
    }

    public function testGrokEffortsFollowTheModel(): void
    {
        self::assertSame('high', ResponsesMapper::grokEffort('grok-4.5', 'max'));
        self::assertSame('xhigh', ResponsesMapper::grokEffort('x-ai/grok-4.6-fast', 'xhigh'));
        self::assertNull(ResponsesMapper::grokEffort('grok-4.6', 'none'));
        self::assertNull(ResponsesMapper::grokEffort('grok-4.6', null));
        self::assertNull(ResponsesMapper::grokEffort('grok-code-fast-1', 'high'));
    }

    public function testXaiRefusesAnotherAddressAndNamesItselfInErrors(): void
    {
        $refused = false;
        try {
            ResponsesClient::xai((new FakeHttp())->client(), 'k', '1', 'https://api.x.ai.evil.test/v1');
        } catch (\InvalidArgumentException) {
            $refused = true;
        }
        self::assertTrue($refused, 'another address is refused');
        $http = (new FakeHttp())->respond(401, '{"error":{"message":"bad key"}}');
        try {
            ResponsesClient::xai($http->client(), 'k', '1')->complete(new ChatRequest('grok-4.6', [Message::user('Hi')]));
            self::fail('no error');
        } catch (LlmException $e) {
            self::assertStringStartsWith('xAI', $e->getMessage());
        }
    }

    public function testMiniMaxTakesTheKeyAsABearerTokenAndNoStreamedToolArguments(): void
    {
        $http = (new FakeHttp())->respond(200, ["event: message_start\ndata: " . '{"type":"message_start","message":{"id":"m1","model":"MiniMax-M3","usage":null}}' . "\n\n",
            "event: content_block_start\ndata: " . '{"type":"content_block_start","index":0,"content_block":{"type":"text","text":""}}' . "\n\n",
            "event: content_block_delta\ndata: " . '{"type":"content_block_delta","index":0,"delta":{"type":"text_delta","text":"Hi"}}' . "\n\n",
            "event: message_delta\ndata: " . '{"type":"message_delta","delta":{"stop_reason":"end_turn"},"usage":{"output_tokens":2}}' . "\n\n",
            "event: message_stop\ndata: " . '{"type":"message_stop"}' . "\n\n"]);
        $client = AnthropicClient::compatible($http->client(), 'mm-key', '1.0', 'MiniMax', AnthropicClient::MINIMAX_URLS, bearer: true);
        $tool = new ToolDefinition('f', 'd', ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]]);
        $events = \iterator_to_array($client->stream(new ChatRequest('MiniMax-M3', [Message::user('Hi')], [$tool], maxTokens: 50)), false);

        $sent = $http->requests[0];
        self::assertSame('https://api.minimax.io/anthropic/v1/messages', (string) $sent->getUri());
        self::assertSame('Bearer mm-key', $sent->getHeader('authorization'));
        self::assertNull($sent->getHeader('x-api-key'), 'the key goes once, as a bearer token');
        self::assertSame(AnthropicClient::API_VERSION, $sent->getHeader('anthropic-version'));
        self::assertSame('Mercurius/1.0', $sent->getHeader('user-agent'));
        self::assertArrayNotHasKey('eager_input_streaming', self::arrayAt($http->lastPayload(), 'tools', 0), 'MiniMax fails a tool request with streamed arguments');
        self::assertNotSame([], $events, 'a stream whose start carries usage: null still answers');
    }

    public function testTheTokenPlanKeepsTheKeyHeaderAndOnlyItsAddress(): void
    {
        $http = (new FakeHttp())->respond(200, self::MESSAGE);
        AnthropicClient::compatible($http->client(), 'tp-key', '1', 'Tencent TokenPlan', AnthropicClient::TOKENPLAN_URLS)
            ->complete(new ChatRequest('hy4-preview', [Message::user('Hi')], maxTokens: 50));
        $sent = $http->requests[0];
        self::assertSame('https://api.lkeap.cloud.tencent.com/plan/anthropic/v1/messages', (string) $sent->getUri());
        self::assertSame('tp-key', $sent->getHeader('x-api-key'));
        self::assertNull($sent->getHeader('authorization'));

        $this->expectException(\InvalidArgumentException::class);
        AnthropicClient::compatible($http->client(), 'k', '1', 'MiniMax', AnthropicClient::MINIMAX_URLS, 'https://example.com/anthropic/v1', true);
    }

    public function testTheCodingPlanOfMiniMaxSendsTheTokenOfItsSignInOnly(): void
    {
        $http = (new FakeHttp())->respond(200, self::MESSAGE);
        AnthropicClient::minimaxPlan($http->client(), static fn (): string => 'plan-token', '2.0')
            ->complete(new ChatRequest('MiniMax-M3', [Message::user('Hi')], maxTokens: 50));
        $sent = $http->requests[0];
        self::assertSame('https://api.minimax.io/anthropic/v1/messages', (string) $sent->getUri());
        self::assertSame('Bearer plan-token', $sent->getHeader('authorization'));
        self::assertNull($sent->getHeader('x-api-key'));
        self::assertSame('Mercurius/2.0', $sent->getHeader('user-agent'));
    }

    public function testTheSubscriptionOfGrokAsksTheTokenAtEachRequestAndItsSpendingLimitIsBilling(): void
    {
        $http = (new FakeHttp())->respond(200, self::RESPONSE)->respond(403, '{"code":"personal-team-blocked:spending-limit","error":"Your team has reached its spending limit"}');
        $tokens = ['t-1', 't-2'];
        $client = ResponsesClient::grok($http->client(), static function () use (&$tokens): string {
            return (string) \array_shift($tokens);
        }, '1.0');
        $client->complete(new ChatRequest('grok-4.6', [Message::user('Hi')]));
        self::assertSame('Bearer t-1', $http->requests[0]->getHeader('authorization'));
        self::assertSame('Mercurius/1.0', $http->requests[0]->getHeader('user-agent'));
        try {
            $client->complete(new ChatRequest('grok-4.6', [Message::user('Hi')]));
            self::fail('no error');
        } catch (LlmException $e) {
            self::assertSame('Bearer t-2', $http->requests[1]->getHeader('authorization'), 'a refreshed token goes at once');
            self::assertSame(\Mercurius\Llm\ErrorKind::InsufficientCredits, $e->kind, 'the spending limit is billing, the sign-in is fine');
            self::assertStringStartsWith('SuperGrok', $e->getMessage());
        }
    }
}
