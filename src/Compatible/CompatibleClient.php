<?php

declare(strict_types=1);

namespace Mercurius\Llm\Compatible;

use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\ChatResponse;
use Mercurius\Llm\ClientIdentity;
use Mercurius\Llm\LlmClient;
use Mercurius\Llm\OpenRouter\ChatCompletions;
use Mercurius\Llm\OpenRouter\Dialect;
use Mercurius\Llm\OpenRouter\HttpTransport;
use Mercurius\Llm\Provider\Providers;
use Mercurius\Llm\StreamEnd;
use Mercurius\Llm\StreamEvent;

/**
 * A provider of {@see Presets}: OpenAI-compatible Chat Completions at its address, with the body of its wire. The
 * agent names itself ({@see ClientIdentity}); the API reports no cost, so the caller estimates it from the catalog.
 *
 * spec: packages/llm/BRIEF.md#совместимые-провайдеры
 */
final class CompatibleClient implements LlmClient
{
    private readonly ChatCompletions $completions;

    private readonly bool $keepsName;

    /**
     * @param string $version of the agent, for the user agent
     * @param ?string $baseUrl one of the addresses of the preset; null — its default
     * @param array<non-empty-string, string> $headers headers of the provider besides the name of the agent (the editor of Copilot)
     * @throws \InvalidArgumentException an empty key or an address the preset does not know
     */
    public function __construct(
        HttpClient $http,
        Preset $preset,
        #[\SensitiveParameter]
        string $apiKey,
        string $version,
        ?string $baseUrl = null,
        float $connectTimeout = 10.0,
        float $inactivityTimeout = 300.0,
        float $transferTimeout = 900.0,
        int $maxResponseBytes = 32 * 1024 * 1024,
        array $headers = [],
    ) {
        $this->completions = new ChatCompletions(
            self::transport($http, $preset, $apiKey, $version, $baseUrl, $connectTimeout, $inactivityTimeout, $transferTimeout, $maxResponseBytes, $headers),
            Dialect::Compatible,
            Providers::label($preset->name) ?? $preset->name,
            wire: $preset->wire,
        );
        $this->keepsName = $preset->keepsModelName;
    }

    /**
     * The transport of a preset: its address, the key and the name of the agent.
     *
     * @param array<non-empty-string, string> $headers
     * @internal
     */
    public static function transport(
        HttpClient $http,
        Preset $preset,
        #[\SensitiveParameter]
        string $apiKey,
        string $version,
        ?string $baseUrl = null,
        float $connectTimeout = 10.0,
        float $inactivityTimeout = 300.0,
        float $transferTimeout = 900.0,
        int $maxResponseBytes = 32 * 1024 * 1024,
        array $headers = [],
    ): HttpTransport {
        if (\trim($apiKey) === '') {
            throw new \InvalidArgumentException($preset->name . ': the API key must not be empty');
        }

        return new HttpTransport($http, \trim($apiKey), $preset->address($baseUrl), ClientIdentity::PROJECT_NAME, ClientIdentity::PROJECT_URL, $connectTimeout, $inactivityTimeout, $transferTimeout, $maxResponseBytes, [...$preset->headers, ...$headers, ...ClientIdentity::headers($version)]);
    }

    #[\Override]
    public function complete(ChatRequest $request, ?Cancellation $cancellation = null): ChatResponse
    {
        return $this->named($this->completions->complete($request, $cancellation), $request);
    }

    /**
     * @return \Generator<int, StreamEvent, mixed, void>
     */
    #[\Override]
    public function stream(ChatRequest $request, ?Cancellation $cancellation = null): \Generator
    {
        foreach ($this->completions->stream($request, $cancellation) as $event) {
            yield $event instanceof StreamEnd ? new StreamEnd($this->named($event->response, $request)) : $event;
        }
    }

    /** A provider that answers with an inner name of its deployment: the response keeps the name it was called by. */
    private function named(ChatResponse $response, ChatRequest $request): ChatResponse
    {
        if (!$this->keepsName || $response->model === $request->model) {
            return $response;
        }

        return new ChatResponse(
            $response->text,
            $response->toolCalls,
            $response->finishReason,
            $response->usage,
            $request->model,
            $response->id,
            $response->reasoning,
            $response->requestId,
            $response->refusalCategory,
            $response->refusalExplanation,
        );
    }
}
