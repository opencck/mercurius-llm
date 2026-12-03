<?php

declare(strict_types=1);

namespace Mercurius\Llm\ModelCatalog;

use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\OpenAI\OpenAIClient;
use Mercurius\Llm\OpenRouter\HttpTransport;
use Mercurius\Llm\OpenRouter\Json;

/**
 * The models an OpenAI key can use (`GET /v1/models`), described by the OpenRouter catalog: the OpenAI API lists ids
 * only, while OpenRouter's public catalog has prices, windows, modalities, tool support and benchmark indices for
 * `openai/<id>`. A model the reference does not know (embeddings, speech, images) is left out: without a price and
 * traits nothing could choose it.
 */
final class OpenAICatalog
{
    private const REFERENCE_PREFIX = 'openai/';
    /**
     * Families the OpenAI API serves only through `/v1/responses` or for one purpose: Chat Completions answers them
     * with 400, so they must not be chosen.
     */
    private const NOT_CHAT = '/(codex|-pro(-|$)|search|deep-research|realtime|audio|transcribe|tts|image)/i';

    /** Families that are not text models at all: the Responses API does not serve them either. */
    private const NOT_TEXT = '/(search|deep-research|realtime|audio|transcribe|tts|image)/i';

    /** The models of media by their id: what they output; realtime and chat with audio are not among them. */
    private const MEDIA = [
        'transcription' => '/(?:^whisper-|transcribe)/i',
        'speech' => '/(?:^tts-|-tts(?:-|$))/i',
        'image' => '/(?:^gpt-image|^dall-e|^chatgpt-image)/i',
    ];

    private readonly HttpTransport $transport;

    /** What a model of media of OpenAI outputs; null — not a model of media. */
    private static function mediaOf(string $id): ?string
    {
        if (\str_contains($id, 'realtime')) {
            return null;
        }
        foreach (self::MEDIA as $output => $pattern) {
            if (\preg_match($pattern, $id) === 1) {
                return $output;
            }
        }

        return null;
    }

    public function __construct(
        HttpClient $http,
        #[\SensitiveParameter]
        string $apiKey,
        private readonly OpenRouterCatalog $reference,
        string $baseUrl = OpenAIClient::DEFAULT_BASE_URL,
        float $timeout = 60.0,
        int $maxResponseBytes = 16 * 1024 * 1024,
        /**
         * The models of the Responses API ({@see \Mercurius\Llm\OpenAI\ResponsesClient}): the codex and `-pro`
         * families are kept, and a model that always reasons keeps its tools.
         */
        private readonly bool $responses = false,
    ) {
        $this->transport = new HttpTransport($http, $apiKey, $baseUrl, null, null, \min(10.0, $timeout), $timeout, $timeout, $maxResponseBytes);
    }

    /**
     * @return list<ModelInfo> by the order of the OpenAI list
     * @throws LlmException
     */
    public function fetch(?Cancellation $cancellation = null): array
    {
        $response = $this->transport->send('GET', '/models', null, 'application/json', $cancellation);
        $ids = [];
        foreach (Json::objects($this->transport->decodeJson($response, $cancellation), 'data') as $entry) {
            $id = Json::string($entry, 'id');
            if ($id !== null && $id !== '') {
                $ids[] = $id;
            }
        }
        $known = [];
        foreach ($this->reference->fetch($cancellation) as $model) {
            $known[$model->id] = $model;
        }
        $models = [];
        foreach ($ids as $id) {
            $ref = $known[self::REFERENCE_PREFIX . $id] ?? null;
            // spec: packages/llm/BRIEF.md#медиа-совместимых-провайдеров — transcription, speech and pictures of the key stay
            //       with their output; the price of the reference when it knows the model
            $media = self::mediaOf($id);
            if ($media !== null) {
                $models[] = new ModelInfo($id, $ref->name ?? $id, $ref?->contextLength, $ref?->inputPricePerToken, $ref?->outputPricePerToken, $media === 'transcription' ? ['audio'] : ['text'], [$media]);
                continue;
            }
            if ($ref === null || \preg_match($this->responses ? self::NOT_TEXT : self::NOT_CHAT, $id) === 1) {
                continue;
            }
            // Chat Completions of the OpenAI API take function tools only with reasoning off: a model that always
            // reasons gets no tools there (it would need /v1/responses).
            $parameters = $ref->reasoningMandatory && !$this->responses
                ? \array_values(\array_diff($ref->supportedParameters, ['tools', 'tool_choice']))
                : $ref->supportedParameters;
            $models[] = new ModelInfo(
                $id,
                $ref->name,
                $ref->contextLength,
                $ref->inputPricePerToken,
                $ref->outputPricePerToken,
                $ref->inputModalities,
                $ref->outputModalities,
                $parameters,
                $ref->maxCompletionTokens,
                $ref->cacheReadPricePerToken,
                $ref->cacheWritePricePerToken,
                $ref->intelligenceIndex,
                $ref->codingIndex,
                $ref->agenticIndex,
                $ref->reasoningMandatory,
            );
        }

        return $models;
    }
}
