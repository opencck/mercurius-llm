<?php

declare(strict_types=1);

namespace Mercurius\Llm;

/**
 * Speech to make from a text by a text-to-speech model: the voice and the format are wishes, fitted to what the model
 * takes before the call.
 */
final class SpeechRequest
{
    public const MAX_TEXT = 10000;

    public function __construct(
        public readonly string $model,
        public readonly string $text,
        /** a voice of the model; null or one it does not have — its first voice */
        public readonly ?string $voice = null,
        /** how to say it: tone, pace, emotion; only some models take it */
        public readonly ?string $instructions = null,
    ) {
        if ($model === '') {
            throw new \InvalidArgumentException('The speech model must not be empty');
        }
        if (\trim($text) === '' || \mb_strlen($text) > self::MAX_TEXT) {
            throw new \InvalidArgumentException(\sprintf('The text to say must have 1 to %d characters', self::MAX_TEXT));
        }
    }
}
