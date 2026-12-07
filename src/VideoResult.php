<?php

declare(strict_types=1);

namespace Mercurius\Llm;

/**
 * The video a video model made: the file, what it cost when the provider says, and what was asked of the model after
 * the request was fitted to what the model takes. The file is in $bytes, or on the disk at $file.
 */
final class VideoResult
{
    public function __construct(
        public readonly string $bytes,
        public readonly string $mime,
        public readonly string $model,
        public readonly ?float $costUsd,
        /** The job of the provider. */
        public readonly string $jobId,
        public readonly ?int $duration = null,
        public readonly ?string $resolution = null,
        public readonly ?string $aspectRatio = null,
        /** The file of the video on the disk when the client was given a folder: then $bytes is empty; the caller removes it. */
        public readonly ?string $file = null,
    ) {}
}
