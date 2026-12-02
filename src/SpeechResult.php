<?php

declare(strict_types=1);

namespace Mercurius\Llm;

/**
 * The speech a text-to-speech model made: the file (raw PCM is already wrapped as WAV), the voice it was said with and
 * the generation of the provider. The cost is not in the answer of the audio: the caller counts it by the price.
 */
final class SpeechResult
{
    public function __construct(
        public readonly string $bytes,
        public readonly string $mime,
        public readonly string $model,
        public readonly ?string $voice,
        public readonly ?string $generationId = null,
    ) {}
}
