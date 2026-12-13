<?php

declare(strict_types=1);

namespace Mercurius\Llm\ModelCatalog;

use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Mercurius\Llm\Compatible\CompatibleClient;
use Mercurius\Llm\Compatible\Preset;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\OpenRouter\HttpTransport;
use Mercurius\Llm\OpenRouter\Json;

/**
 * The models of a compatible provider: its list (`GET /models`, or the static list of the preset), with the window,
 * prices and modalities the list gives — Groq and GMI give them all, Alibaba only ids — and the rest from the public
 * OpenRouter catalog. A model that answers not with text (speech, images, embeddings, realtime) is left out; a model
 * the reference does not know stays, with careful features and no price.
 *
 * spec: packages/llm/BRIEF.md#каталог-совместимого-провайдера
 *
 * ref: references/hermes-agent/providers/base.py@e96221fa:L537-L611 (fetch_models) — the list under the address or
 *      the models_url of the profile, the curated list when there is none
 */
final class CompatibleCatalog
{
    /** The window of a model nobody describes: the smallest a model for an agent has today. */
    public const UNKNOWN_WINDOW = 32_768;

    /** Organisations of a list whose name differs in the OpenRouter catalog. */
    private const AUTHORS = ['zai-org' => 'z-ai', 'deepseek-ai' => 'deepseek', 'minimaxai' => 'minimax', 'stepfun-ai' => 'stepfun', 'xiaomimimo' => 'xiaomi'];

    /** Ids of models no category takes, when the list says nothing of modalities: embeddings, ranking, guards, live audio. */
    private const SKIP = '/(?:^|[-_\/.])(?:realtime|embed|embedding|rerank|livetranslate|ocr|moderation|guard)(?:$|[-_\/.\d])/i';

    /** What a model of media outputs, by its id, when the list says nothing of modalities: the first that matches. */
    private const MEDIA = [
        'transcription' => '/(?:^|[-_\/.])(?:whisper|asr|stt|transcri\w*)(?:$|[-_\/.\d])/i',
        'speech' => '/(?:^|[-_\/.])(?:tts|orpheus|speech|audio)(?:$|[-_\/.\d])/i',
        'video' => '/(?:^|[-_\/.])(?:video|vidu|cogvideo\w*|t2v|i2v)(?:$|[-_\/.\d])/i',
        'image' => '/(?:^|[-_\/.])(?:image|cogview|flux|sdxl|vision-gen)(?:$|[-_\/.\d])/i',
    ];

    /** The outputs of media a category takes; a list naming only others (embeddings) leaves the model out. */
    private const MEDIA_OUTPUTS = ['transcription', 'speech', 'image', 'video'];

    private readonly ?HttpTransport $transport;

    public function __construct(
        HttpClient $http,
        private readonly Preset $preset,
        #[\SensitiveParameter]
        string $apiKey,
        string $version,
        private readonly ?OpenRouterCatalog $reference,
        ?string $baseUrl = null,
        float $timeout = 60.0,
    ) {
        $this->transport = $preset->modelsPath === null ? null : CompatibleClient::transport($http, $preset, $apiKey, $version, $baseUrl, \min(10.0, $timeout), $timeout, $timeout, 16 * 1024 * 1024);
    }

    /**
     * @return list<ModelInfo> by the order of the list
     * @throws LlmException
     */
    public function fetch(?Cancellation $cancellation = null): array
    {
        $entries = [];
        if ($this->transport !== null && $this->preset->modelsPath !== null) {
            $data = $this->transport->decodeJson($this->transport->send('GET', $this->preset->modelsPath, null, 'application/json', $cancellation), $cancellation);
            $entries = Json::objects($data, 'data');
        }
        if ($entries === []) {
            $entries = \array_map(static fn (string $id): array => ['id' => $id], $this->preset->staticModels);
        }

        $models = self::parse($entries, $this->index($cancellation), $this->preset->referenceAuthor, $this->preset->skipPattern, $this->preset->referenceTrim);

        return $this->preset->free ? \array_map(self::free(...), $models) : $models;
    }

    /** A model of a provider that charges nothing: its window and modalities stay, its prices are zero. */
    private static function free(ModelInfo $m): ModelInfo
    {
        return new ModelInfo(
            $m->id,
            $m->name,
            $m->contextLength,
            0.0,
            0.0,
            $m->inputModalities,
            $m->outputModalities,
            $m->supportedParameters,
            $m->maxCompletionTokens,
            0.0,
            0.0,
            $m->intelligenceIndex,
            $m->codingIndex,
            $m->agenticIndex,
            $m->reasoningMandatory,
        );
    }

    /**
     * @param list<array<array-key, mixed>> $entries
     * @param array{0: array<string, ModelInfo>, 1: array<string, list<ModelInfo>>} $index the reference by id and by slug
     * @param ?non-empty-string $skip ids of the preset no category takes
     * @param ?non-empty-string $trim the end of an id the reference leaves out
     * @return list<ModelInfo>
     */
    public static function parse(array $entries, array $index, ?string $author = null, ?string $skip = null, ?string $trim = null): array
    {
        $models = [];
        $seen = [];
        foreach ($entries as $entry) {
            $id = Json::string($entry, 'id') ?? '';
            if ($id === '' || isset($seen[$id]) || ($entry['active'] ?? true) === false || ($entry['is_ready'] ?? true) === false) {
                continue;
            }
            if ($skip !== null && \preg_match($skip, $id) === 1) {
                continue;
            }
            $ref = self::reference($id, $index, $author, $trim);
            $architecture = Json::object($entry, 'architecture');
            $output = self::strings($entry, 'output_modalities') ?: self::strings($architecture, 'output_modalities');
            $input = self::strings($entry, 'input_modalities') ?: self::strings($architecture, 'input_modalities');
            if ($output === [] && $ref !== null) {
                $output = $ref->outputModalities;
            }
            // spec: packages/llm/BRIEF.md#каталог-совместимого-провайдера — a model of media stays with what it outputs
            if ($output === []) {
                if (\preg_match(self::SKIP, $id) === 1) {
                    continue;
                }
                $media = self::mediaOf($id);
                if ($media !== null) {
                    $output = [$media];
                }
            } elseif (!\in_array('text', $output, true) && \array_intersect($output, self::MEDIA_OUTPUTS) === []) {
                continue;
            }
            $writes = $output === [] || \in_array('text', $output, true);
            if ($writes && \preg_match(self::SKIP, $id) === 1) {
                continue;
            }
            $seen[$id] = true;
            $pricing = Json::object($entry, 'pricing');
            $prompt = self::price($pricing, 'prompt');
            $completion = self::price($pricing, 'completion');
            $context = Json::int($entry, 'context_length') ?? Json::int($entry, 'context_window') ?? Json::int($entry, 'max_model_len');
            $maxOut = Json::int($entry, 'max_completion_tokens') ?? Json::int($entry, 'max_output_length');
            $models[] = new ModelInfo(
                $id,
                Json::string($entry, 'name') ?? $ref->name ?? $id,
                $context !== null && $context > 0 ? $context : ($ref->contextLength ?? self::UNKNOWN_WINDOW),
                $prompt ?? $ref?->inputPricePerToken,
                $completion ?? $ref?->outputPricePerToken,
                $input !== [] ? $input : ($ref->inputModalities ?? ($output === ['transcription'] ? ['audio'] : ['text'])),
                $writes ? ['text'] : $output,
                $writes ? ($ref->supportedParameters ?? ['tools', 'tool_choice']) : [],
                $maxOut !== null && $maxOut > 0 ? $maxOut : $ref?->maxCompletionTokens,
                $prompt !== null ? self::price($pricing, 'input_cache_read') : $ref?->cacheReadPricePerToken,
                $prompt !== null ? self::price($pricing, 'input_cache_write') : $ref?->cacheWritePricePerToken,
                $ref?->intelligenceIndex,
                $ref?->codingIndex,
                $ref?->agenticIndex,
                $ref->reasoningMandatory ?? false,
            );
        }

        return $models;
    }

    /**
     * The OpenRouter catalog by id and by the slug after the author; empty when there is no reference.
     *
     * @param list<ModelInfo> $reference
     * @return array{0: array<string, ModelInfo>, 1: array<string, list<ModelInfo>>}
     */
    public static function indexOf(array $reference): array
    {
        $byId = [];
        $bySlug = [];
        foreach ($reference as $model) {
            $id = \strtolower($model->id);
            $byId[$id] = $model;
            $slash = \strrpos($id, '/');
            $bySlug[$slash === false ? $id : \substr($id, $slash + 1)][] = $model;
        }

        return [$byId, $bySlug];
    }

    /**
     * @return array{0: array<string, ModelInfo>, 1: array<string, list<ModelInfo>>}
     */
    private function index(?Cancellation $cancellation): array
    {
        if ($this->reference === null) {
            return [[], []];
        }
        try {
            return self::indexOf($this->reference->fetch($cancellation));
        } catch (LlmException) {
            // the list stands without the reference: the models stay, without prices
            return [[], []];
        }
    }

    /**
     * The OpenRouter entry of a model: its id as is, its author renamed, the author of the preset for a bare id, the
     * id without the end the reference leaves out, the free entry when it is the only one, or the one entry with the
     * same slug.
     *
     * @param array{0: array<string, ModelInfo>, 1: array<string, list<ModelInfo>>} $index
     * @param ?non-empty-string $trim
     */
    private static function reference(string $id, array $index, ?string $author, ?string $trim = null): ?ModelInfo
    {
        [$byId, $bySlug] = $index;
        $lower = \strtolower($id);
        $slash = \strpos($lower, '/');
        $candidates = [$lower];
        if ($slash !== false) {
            $org = \substr($lower, 0, $slash);
            $candidates[] = (self::AUTHORS[$org] ?? $org) . \substr($lower, $slash);
        } elseif ($author !== null) {
            $candidates[] = $author . '/' . $lower;
        }
        if ($trim !== null) {
            foreach ($candidates as $candidate) {
                $short = \preg_replace($trim, '', $candidate);
                if (\is_string($short) && $short !== '' && $short !== $candidate) {
                    $candidates[] = $short;
                }
            }
        }
        foreach ($candidates as $candidate) {
            if (isset($byId[$candidate])) {
                return $byId[$candidate];
            }
        }
        // a model the reference lists only as a free one: what it reads and its window are still its own, the price of
        // a free endpoint is not
        foreach ($candidates as $candidate) {
            $free = $byId[$candidate . ':free'] ?? null;
            if ($free !== null) {
                return new ModelInfo(
                    $free->id,
                    $free->name,
                    $free->contextLength,
                    null,
                    null,
                    $free->inputModalities,
                    $free->outputModalities,
                    $free->supportedParameters,
                    $free->maxCompletionTokens,
                    null,
                    null,
                    $free->intelligenceIndex,
                    $free->codingIndex,
                    $free->agenticIndex,
                    $free->reasoningMandatory,
                );
            }
        }
        $slug = $slash === false ? $lower : \substr($lower, (int) \strrpos($lower, '/') + 1);
        $same = $bySlug[$slug] ?? [];

        return \count($same) === 1 ? $same[0] : null;
    }

    /** The output of a model of media by its id; null — a model that writes text. */
    private static function mediaOf(string $id): ?string
    {
        foreach (self::MEDIA as $output => $pattern) {
            if (\preg_match($pattern, $id) === 1) {
                return $output;
            }
        }

        return null;
    }

    /**
     * A price per token; prices are strings in these lists.
     *
     * @param array<array-key, mixed> $pricing
     */
    private static function price(array $pricing, string $key): ?float
    {
        /** @var mixed $value */
        $value = $pricing[$key] ?? null;
        if (\is_string($value) && \is_numeric($value)) {
            $value = (float) $value;
        }

        return \is_int($value) || \is_float($value) ? ($value >= 0 ? (float) $value : null) : null;
    }

    /**
     * @param array<array-key, mixed> $data
     * @return list<string>
     */
    private static function strings(array $data, string $key): array
    {
        /** @var mixed $list */
        $list = $data[$key] ?? null;
        if (!\is_array($list)) {
            return [];
        }

        return \array_values(\array_filter($list, static fn (mixed $v): bool => \is_string($v) && $v !== ''));
    }
}
