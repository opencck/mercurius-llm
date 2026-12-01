<?php

declare(strict_types=1);

namespace Mercurius\Llm;

/**
 * A request for a video from a video model: a description, and a picture to start from when the model takes one.
 */
final class VideoRequest
{
    public const MAX_PROMPT = 8_000;

    public function __construct(
        public readonly string $model,
        public readonly string $prompt,
        /** Seconds; null leaves the model's default. */
        public readonly ?int $duration = null,
        /** Such as "16:9"; null leaves the model's default. */
        public readonly ?string $aspectRatio = null,
        /** A tier such as "720p"; null leaves the model's default. */
        public readonly ?string $resolution = null,
        /** The first frame: the video starts from this picture. */
        public readonly ?MediaPart $firstFrame = null,
        /** Sound with the video, where the model makes it; null leaves the model's default. */
        public readonly ?bool $audio = null,
    ) {
        if ($model === '' || \trim($prompt) === '' || \strlen($prompt) > self::MAX_PROMPT) {
            throw new \InvalidArgumentException('A video request needs a model and a prompt of up to 8000 bytes');
        }
        if ($duration !== null && ($duration < 1 || $duration > 120)) {
            throw new \InvalidArgumentException('A video lasts 1 to 120 seconds');
        }
        if ($aspectRatio !== null && \preg_match('/^\d{1,2}:\d{1,2}$/', $aspectRatio) !== 1) {
            throw new \InvalidArgumentException('Aspect ratio is like "16:9"');
        }
        if ($resolution !== null && \preg_match('/^[0-9A-Za-z]{1,8}$/', $resolution) !== 1) {
            throw new \InvalidArgumentException('Resolution is a tier like "720p"');
        }
        if ($firstFrame !== null && !\str_starts_with($firstFrame->mime, 'image/')) {
            throw new \InvalidArgumentException('The first frame is a picture');
        }
    }
}
