<?php

declare(strict_types=1);

namespace Mercurius\Llm;

/**
 * The text a speech-to-text model heard, with what the provider says it spent.
 */
final class TranscriptionResult
{
    public function __construct(
        public readonly string $text,
        public readonly string $model,
        public readonly Usage $usage,
        /** seconds of the audio, when the provider says */
        public readonly ?float $seconds = null,
    ) {}
}
