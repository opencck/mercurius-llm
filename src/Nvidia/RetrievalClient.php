<?php

declare(strict_types=1);

namespace Mercurius\Llm\Nvidia;

use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\OpenRouter\HttpTransport;
use Mercurius\Llm\OpenRouter\Json;
use Mercurius\Llm\Usage;

/**
 * Embeddings and reranking of the models NVIDIA hosts. Embeddings go by the form of OpenAI at the host of chat, with one
 * field of their own: `input_type` says whether a text is a query or a passage, and a request without it is a 400.
 * Reranking has an address of its model at the other host and a form of its own.
 *
 * Hermes takes neither from NVIDIA: there is no reference for this client.
 *
 * spec: packages/llm/BRIEF.md#nvidia-nim
 *
 * ref: docs/nvidia-nim-embed-nemotron-3.md:L70-L86 (fetched 2026-12-12) — `input_type` and `encoding_format`; live
 *      (2026-12-12) `dimensions` is taken too
 * ref: docs/nvidia-nim-rerank-llama-nemotron.md:L37, L159-L220 (fetched 2026-12-12) — the address of a model,
 *      `{model, query: {text}, passages: [{text}]}` and `{rankings: [{index, logit}]}`
 */
final class RetrievalClient
{
    public const QUERY = 'query';
    public const PASSAGE = 'passage';

    /** Texts of one request and bytes of one text: a caller cuts a longer list into requests. */
    public const MAX_TEXTS = 96;
    public const MAX_TEXT_BYTES = 32_000;

    private const MAX_RESPONSE_BYTES = 32 * 1024 * 1024;

    private readonly HttpTransport $embeddings;
    private readonly HttpTransport $reranking;

    public function __construct(HttpClient $http, #[\SensitiveParameter] string $apiKey, string $version)
    {
        $this->embeddings = Api::transport($http, $apiKey, Api::INTEGRATE, $version, 60.0, 120.0, self::MAX_RESPONSE_BYTES);
        $this->reranking = Api::transport($http, $apiKey, Api::AI . '/retrieval', $version, 60.0, 120.0, self::MAX_RESPONSE_BYTES);
    }

    /**
     * @param list<string> $texts
     * @param self::QUERY|self::PASSAGE|string $inputType
     * @param ?int $dimensions a shorter vector, where the model gives one
     * @throws LlmException
     */
    public function embed(string $model, array $texts, string $inputType, ?int $dimensions = null, ?Cancellation $cancellation = null): Embeddings
    {
        self::check($texts);
        if (!\in_array($inputType, [self::QUERY, self::PASSAGE], true)) {
            throw new \InvalidArgumentException('A text to embed is a query or a passage');
        }
        if ($model === '' || ($dimensions !== null && ($dimensions < 1 || $dimensions > 8192))) {
            throw new \InvalidArgumentException('Embeddings need a model and 1 to 8192 dimensions');
        }
        $payload = ['model' => $model, 'input' => $texts, 'input_type' => $inputType, 'encoding_format' => 'float'];
        if ($dimensions !== null) {
            $payload['dimensions'] = $dimensions;
        }
        $data = Api::post($this->embeddings, '/embeddings', $payload, $cancellation);

        $vectors = [];
        foreach (Json::objects($data, 'data') as $entry) {
            $index = Json::int($entry, 'index');
            $values = $entry['embedding'] ?? null;
            if ($index === null || $index < 0 || $index >= \count($texts) || !\is_array($values) || $values === []) {
                continue;
            }
            $vector = [];
            /** @var mixed $value */
            foreach ($values as $value) {
                if (!\is_int($value) && !\is_float($value)) {
                    continue 2;
                }
                $vector[] = (float) $value;
            }
            $vectors[$index] = $vector;
        }
        if (\count($vectors) !== \count($texts)) {
            throw new LlmException(ErrorKind::Unknown, Api::NAME . ': the embedding model did not answer every text');
        }
        \ksort($vectors);

        return new Embeddings(\array_values($vectors), self::usage($data), $model);
    }

    /**
     * @param list<string> $passages
     * @throws LlmException
     */
    public function rerank(string $model, string $query, array $passages, ?Cancellation $cancellation = null): Ranking
    {
        self::check($passages);
        self::check([$query]);
        $path = '/' . Api::path($model) . '/reranking';
        $payload = [
            'model' => $model,
            'query' => ['text' => $query],
            'passages' => \array_map(static fn (string $text): array => ['text' => $text], $passages),
        ];
        $data = Api::post($this->reranking, $path, $payload, $cancellation);

        $order = [];
        $seen = [];
        foreach (Json::objects($data, 'rankings') as $entry) {
            $index = Json::int($entry, 'index');
            $logit = Json::float($entry, 'logit');
            if ($index === null || $logit === null || $index < 0 || $index >= \count($passages) || isset($seen[$index])) {
                continue;
            }
            $seen[$index] = true;
            $order[] = [$index, $logit];
        }
        if ($order === []) {
            throw new LlmException(ErrorKind::Unknown, Api::NAME . ': the reranking model returned no order');
        }

        return new Ranking($order, self::usage($data), $model);
    }

    /** @param array<array-key, mixed> $texts */
    private static function check(array $texts): void
    {
        if ($texts === [] || \count($texts) > self::MAX_TEXTS || !\array_is_list($texts)) {
            throw new \InvalidArgumentException(\sprintf('One request takes 1 to %d texts', self::MAX_TEXTS));
        }
        foreach ($texts as $text) {
            if (!\is_string($text) || \trim($text) === '' || \strlen($text) > self::MAX_TEXT_BYTES) {
                throw new \InvalidArgumentException(\sprintf('A text is not empty and up to %d bytes', self::MAX_TEXT_BYTES));
            }
        }
    }

    /** @param array<array-key, mixed> $data */
    private static function usage(array $data): Usage
    {
        $usage = Json::object($data, 'usage');

        return new Usage(Json::int($usage, 'prompt_tokens') ?? Json::int($usage, 'total_tokens') ?? 0, 0);
    }
}
