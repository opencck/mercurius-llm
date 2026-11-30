<?php

declare(strict_types=1);

namespace Mercurius\Llm\OpenAI;

use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\ChatResponse;
use Mercurius\Llm\ClientIdentity;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\LlmClient;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\OpenRouter\EventStream;
use Mercurius\Llm\OpenRouter\HttpTransport;
use Mercurius\Llm\StreamEnd;
use Mercurius\Llm\StreamEvent;

/**
 * The OpenAI Responses API (`POST /v1/responses`): the API of the codex models and of the models that always reason,
 * which take function tools here and not in Chat Completions. Nothing is stored on the provider side (`store: false`),
 * so every request carries the whole conversation, as with Chat Completions. The API reports no cost:
 * `Usage::$costUsd` stays null and the caller estimates it from prices. Grok of xAI speaks the same API
 * ({@see self::xai()}).
 */
final class ResponsesClient implements LlmClient
{
    public const XAI_URL = 'https://api.x.ai/v1';

    private readonly HttpTransport $transport;

    /**
     * @param float $firstEventTimeout Seconds a stream may go without its first event.
     * @param float $eventTimeout Seconds a stream may go between events.
     * @param string $name The provider the errors are worded with.
     * @param array<non-empty-string, string> $headers Headers of every request: the name of the agent.
     * @param bool $xai The Responses API of xAI: its own vocabulary of efforts.
     * @param (\Closure(?Cancellation): string)|null $bearer A token that changes (a sign-in) instead of the key.
     */
    public function __construct(
        HttpClient $http,
        #[\SensitiveParameter]
        string $apiKey,
        string $baseUrl = OpenAIClient::DEFAULT_BASE_URL,
        float $connectTimeout = 10.0,
        float $inactivityTimeout = 300.0,
        float $transferTimeout = 900.0,
        int $maxResponseBytes = 32 * 1024 * 1024,
        private readonly float $firstEventTimeout = 240.0,
        private readonly float $eventTimeout = 120.0,
        private readonly string $name = 'OpenAI',
        array $headers = [],
        private readonly bool $xai = false,
        ?\Closure $bearer = null,
    ) {
        if ($apiKey === '' && $bearer === null) {
            throw new \InvalidArgumentException($name . ' API key must not be empty');
        }
        $named = $headers !== [];
        $this->transport = new HttpTransport($http, $apiKey === '' ? null : $apiKey, $baseUrl, $named ? ClientIdentity::PROJECT_NAME : null, $named ? ClientIdentity::PROJECT_URL : null, $connectTimeout, $inactivityTimeout, $transferTimeout, $maxResponseBytes, $headers, $bearer);
    }

    /**
     * Grok by the owner's SuperGrok subscription: the same API of xAI, with the access token of the sign-in instead of a
     * key; the token is asked at each request, so a refreshed one goes at once.
     *
     * spec: packages/llm/BRIEF.md#xai
     *
     * ref: references/hermes-agent/hermes_cli/providers.py@e96221fa:L36-L37 (xai-oauth) — `codex_responses` at api.x.ai
     *      with the bearer token of the sign-in
     *
     * @param \Closure(?Cancellation): string $token
     */
    public static function grok(HttpClient $http, \Closure $token, string $version): self
    {
        return new self($http, '', self::XAI_URL, name: 'SuperGrok', headers: ClientIdentity::headers($version), xai: true, bearer: $token);
    }

    /**
     * Grok of xAI by a key: the same Responses API at `https://api.x.ai/v1`. The agent names itself, as Hermes does;
     * the cache key of the conversation goes in the body, where xAI reads it.
     *
     * spec: packages/llm/BRIEF.md#xai
     *
     * ref: references/hermes-agent/plugins/model-providers/xai/__init__.py@e96221fa:L7-L13 (xai) — `codex_responses`
     *      at api.x.ai/v1 with the user agent of the agent itself
     * ref: references/hermes-agent/agent/transports/codex.py@e96221fa:L882-L896 — `prompt_cache_key` in the body; the
     *      header `x-grok-conv-id` that pins a backend server is left out: a header per request is not in our transport
     */
    public static function xai(
        HttpClient $http,
        #[\SensitiveParameter]
        string $apiKey,
        string $version,
        string $baseUrl = self::XAI_URL,
    ): self {
        if (\rtrim($baseUrl, '/') !== self::XAI_URL) {
            throw new \InvalidArgumentException('Unknown address of xAI: ' . self::XAI_URL . ' expected');
        }

        return new self($http, \trim($apiKey), self::XAI_URL, name: 'xAI', headers: ClientIdentity::headers($version), xai: true);
    }

    #[\Override]
    public function complete(ChatRequest $request, ?Cancellation $cancellation = null): ChatResponse
    {
        try {
            $response = $this->transport->send('POST', '/responses', ResponsesMapper::toPayload($request, false, $this->xai), 'application/json', $cancellation);

            return ResponsesMapper::toResponse($this->transport->decodeJson($response, $cancellation));
        } catch (LlmException $e) {
            throw EventStream::named($this->name, $e);
        }
    }

    /**
     * @return \Generator<int, StreamEvent, mixed, void>
     */
    #[\Override]
    public function stream(ChatRequest $request, ?Cancellation $cancellation = null): \Generator
    {
        try {
            $response = $this->transport->send('POST', '/responses', ResponsesMapper::toPayload($request, true, $this->xai), 'text/event-stream', $cancellation);
        } catch (LlmException $e) {
            throw EventStream::named($this->name, $e);
        }

        $accumulator = new ResponsesAccumulator();
        foreach (EventStream::events($response, $this->name, $this->firstEventTimeout, $this->eventTimeout, $cancellation) as $data) {
            try {
                $events = $accumulator->push($data);
            } catch (LlmException $e) {
                throw EventStream::named($this->name, $e);
            }
            foreach ($events as $event) {
                yield $event;
            }
            if ($accumulator->finished()) {
                break;
            }
        }

        if (!$accumulator->finished()) {
            throw new LlmException(ErrorKind::Network, $this->name . ': stream ended before the answer was complete');
        }

        yield new StreamEnd($accumulator->response());
    }
}
