<?php

declare(strict_types=1);

namespace Mercurius\Llm\Anthropic;

use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\ChatResponse;
use Mercurius\Llm\ClientIdentity;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\LlmClient;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\OpenRouter\ErrorClassifier;
use Mercurius\Llm\OpenRouter\EventStream;
use Mercurius\Llm\OpenRouter\HttpTransport;
use Mercurius\Llm\StreamEnd;
use Mercurius\Llm\StreamEvent;

/**
 * Claude through the Anthropic Messages API (`POST /v1/messages`).
 *
 * Plain HTTP over the AMPHP client rather than the official SDK: the SDK's transport blocks the event loop, and the
 * agent's calls must not. The key goes in `x-api-key`, the API version is pinned in `anthropic-version`. That
 * version refuses sampling fields, so the temperature of a request is not sent; the reasoning effort goes in
 * `output_config.effort`. Thinking is returned as reasoning text and not sent back with the history. The API reports
 * no cost: `Usage::$costUsd` stays null and the caller estimates it from prices.
 */
final class AnthropicClient implements LlmClient
{
    public const DEFAULT_BASE_URL = 'https://api.anthropic.com/v1';
    public const API_VERSION = '2026-10-21';

    /**
     * ref: references/hermes-agent/agent/anthropic_endpoints.py@e96221fa:L15 (_MINIMAX_ANTHROPIC_PREFIXES)
     * ref: references/hermes-agent/hermes_cli/models_catalog_static.py@e96221fa:L202 (_MINIMAX_MODELS)
     */
    public const MINIMAX_URLS = ['https://api.minimax.io/anthropic/v1', 'https://api.minimaxi.com/anthropic/v1'];
    public const MINIMAX_MODELS = ['MiniMax-M3', 'MiniMax-M2.7', 'MiniMax-M2.5', 'MiniMax-M2.1', 'MiniMax-M2'];

    /**
     * ref: references/hermes-agent/hermes_cli/providers.py@e96221fa:L65-L67 (tencent-tokenplan) and
     *      hermes_cli/models_catalog_static.py@e96221fa:L203 (_TENCENT_MODELS)
     */
    public const TOKENPLAN_URLS = ['https://api.lkeap.cloud.tencent.com/plan/anthropic/v1'];
    public const TOKENPLAN_MODELS = ['hy4-preview', 'hy3', 'hy3-preview'];

    private readonly HttpTransport $transport;

    /**
     * @param float $connectTimeout Seconds for TCP connect and for the TLS handshake.
     * @param float $inactivityTimeout Maximum silence on the connection, in seconds.
     * @param float $transferTimeout Maximum duration of the whole request including the body, in seconds.
     * @param int $maxResponseBytes Maximum response body size.
     * @param float $firstEventTimeout Seconds a stream may go without its first data event. A stalled stream is a
     *                                   retryable Timeout.
     * @param float $eventTimeout Seconds a stream may go between data events; `ping` events count, as the API sends
     *                              them only while the model works.
     * @param string $name The name the errors are worded with: the same client serves Anthropic, Bedrock and a
     *                     gateway that speaks the Messages API.
     * @param bool $eagerToolInput Ask for the arguments of tool calls as the model writes them; off for an endpoint
     *                             that refuses the field.
     * @param array<non-empty-string, string> $headers Headers of every request: the name of the agent.
     * @param (\Closure(?Cancellation): string)|null $token A token that changes (a sign-in) instead of the key.
     */
    public function __construct(
        HttpClient $http,
        #[\SensitiveParameter]
        string $apiKey,
        string $baseUrl = self::DEFAULT_BASE_URL,
        float $connectTimeout = 10.0,
        float $inactivityTimeout = 300.0,
        float $transferTimeout = 900.0,
        int $maxResponseBytes = 32 * 1024 * 1024,
        private readonly float $firstEventTimeout = 240.0,
        private readonly float $eventTimeout = 120.0,
        private readonly string $name = 'Anthropic',
        private readonly bool $eagerToolInput = true,
        /** The key goes as `Authorization: Bearer`, not `x-api-key` (MiniMax). */
        bool $bearer = false,
        array $headers = [],
        ?\Closure $token = null,
    ) {
        if ($apiKey === '' && $token === null) {
            throw new \InvalidArgumentException($name . ' API key must not be empty');
        }
        $named = $headers !== [];
        $bearer = $bearer || $token !== null;
        $this->transport = new HttpTransport(
            $http,
            $bearer && $apiKey !== '' ? $apiKey : null,
            $baseUrl,
            $named ? ClientIdentity::PROJECT_NAME : null,
            $named ? ClientIdentity::PROJECT_URL : null,
            $connectTimeout,
            $inactivityTimeout,
            $transferTimeout,
            $maxResponseBytes,
            [...($bearer ? [] : ['x-api-key' => $apiKey]), 'anthropic-version' => self::API_VERSION, ...$headers],
            $token,
        );
    }

    /**
     * MiniMax by the owner's Coding Plan: the same Messages API with the token of the sign-in, asked at each request.
     *
     * spec: packages/llm/BRIEF.md#minimax-и-tencent-tokenplan
     *
     * ref: references/hermes-agent/hermes_cli/auth_constants.py@e96221fa:L81-L82 (MINIMAX_OAUTH_*_INFERENCE) — the same
     *      address as the key
     *
     * @param \Closure(?Cancellation): string $token
     */
    public static function minimaxPlan(HttpClient $http, \Closure $token, string $version, string $baseUrl = self::MINIMAX_URLS[0]): self
    {
        if (!\in_array(\rtrim($baseUrl, '/'), self::MINIMAX_URLS, true)) {
            throw new \InvalidArgumentException('Unknown address of MiniMax: ' . \implode(' or ', self::MINIMAX_URLS) . ' expected');
        }

        return new self($http, '', \rtrim($baseUrl, '/'), name: 'MiniMax Coding Plan', eagerToolInput: false, headers: ClientIdentity::headers($version), token: $token);
    }

    /**
     * A provider of other models behind the Messages API: MiniMax (`api.minimax.io/anthropic`, the key as a bearer
     * token, no streamed tool arguments) and the TokenPlan of Tencent. The agent names itself.
     *
     * spec: packages/llm/BRIEF.md#minimax-и-tencent-tokenplan
     *
     * ref: references/hermes-agent/agent/anthropic_endpoints.py@e96221fa:L123-L132 (_requires_bearer_auth) — MiniMax
     *      wants `Authorization: Bearer`
     * ref: references/hermes-agent/agent/anthropic_adapter.py@e96221fa:L232-L234, L351-L363 — MiniMax fails a tool
     *      request with streamed tool arguments
     *
     * @param list<non-empty-string> $known the addresses, the default first; another is refused, the key would go there
     */
    public static function compatible(
        HttpClient $http,
        #[\SensitiveParameter]
        string $apiKey,
        string $version,
        string $name,
        array $known,
        ?string $baseUrl = null,
        bool $bearer = false,
    ): self {
        $baseUrl = $baseUrl === null || \trim($baseUrl) === '' ? $known[0] : \rtrim(\trim($baseUrl), '/');
        if (!\in_array($baseUrl, $known, true)) {
            throw new \InvalidArgumentException(\sprintf('Unknown address of %s: %s expected', $name, \implode(' or ', $known)));
        }

        return new self($http, \trim($apiKey), $baseUrl, name: $name, eagerToolInput: false, bearer: $bearer, headers: ClientIdentity::headers($version));
    }

    /**
     * Claude in Amazon Bedrock: the same Messages API at `https://bedrock-mantle.{region}.api.aws/anthropic`, with a
     * Bedrock API key (a bearer token) in `x-api-key` instead of SigV4 signing, and model ids like
     * `anthropic.claude-opus-5-5`.
     *
     * ref: references/hermes-agent/agent/bedrock_adapter.py@e96221fa:L239-L274 (bedrock_openai_base_url,
     *      resolve_bedrock_bearer_token) — the Mantle host by region and the bearer token of AWS_BEARER_TOKEN_BEDROCK;
     *      hermes also signs with SigV4 through boto3, which needs the AWS SDK and is left out.
     */
    public static function bedrock(
        HttpClient $http,
        #[\SensitiveParameter]
        string $token,
        string $region,
        float $firstEventTimeout = 240.0,
        float $eventTimeout = 120.0,
    ): self {
        // The region becomes a host name: only a region name may go there.
        if (\preg_match('/^[a-z]{2}(-[a-z]+)+-\d{1,2}$/', $region) !== 1) {
            throw new \InvalidArgumentException('Bedrock region must look like us-east-1');
        }

        // An older deployment of a model in Bedrock refuses the field of streamed tool arguments.
        return new self($http, $token, \sprintf('https://bedrock-mantle.%s.api.aws/anthropic/v1', $region), firstEventTimeout: $firstEventTimeout, eventTimeout: $eventTimeout, name: 'Bedrock', eagerToolInput: false);
    }

    #[\Override]
    public function complete(ChatRequest $request, ?Cancellation $cancellation = null): ChatResponse
    {
        try {
            $response = $this->transport->send('POST', '/messages', MessagesMapper::toPayload($request, false), 'application/json', $cancellation);

            return MessagesMapper::toResponse($this->transport->decodeJson($response, $cancellation), ErrorClassifier::requestId($response->getHeader('request-id')), $this->name);
        } catch (LlmException $e) {
            throw $this->named($e);
        }
    }

    /**
     * @return \Generator<int, StreamEvent, mixed, void>
     */
    #[\Override]
    public function stream(ChatRequest $request, ?Cancellation $cancellation = null): \Generator
    {
        try {
            $response = $this->transport->send('POST', '/messages', MessagesMapper::toPayload($request, true, $this->eagerToolInput), 'text/event-stream', $cancellation);
        } catch (LlmException $e) {
            throw $this->named($e);
        }

        $accumulator = new MessagesAccumulator(ErrorClassifier::requestId($response->getHeader('request-id')), $this->name);
        foreach (EventStream::events($response, $this->name, $this->firstEventTimeout, $this->eventTimeout, $cancellation) as $data) {
            foreach ($accumulator->push($data) as $event) {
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

    private function named(LlmException $e): LlmException
    {
        return EventStream::named($this->name, $e);
    }
}
