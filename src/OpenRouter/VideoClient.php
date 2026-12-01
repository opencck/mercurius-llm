<?php

declare(strict_types=1);

namespace Mercurius\Llm\OpenRouter;

use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\VideoRequest;
use Mercurius\Llm\VideoResult;

use function Amp\delay;

/**
 * Videos from the video models of OpenRouter: a job (`POST /videos`), asked about until it ends (`GET /videos/{id}`),
 * the file taken from OpenRouter with the key (`GET /videos/{id}/content`). The request is fitted to what the model
 * takes, read from the public list `GET /videos/models`: the nearest duration, resolution and aspect ratio, no sound
 * or first frame where the model has none — the API refuses a value the model does not take.
 *
 * spec: packages/llm/BRIEF.md#видео
 *
 * ref: references/hermes-agent/plugins/video_gen/openrouter/__init__.py@e96221fa:L73-L148 (_nearest, _build_payload)
 *      — the request fitted to the live limits of the model; L256-L278 (_poll, _save_completed_video) — asked about
 *      until a final status, the file only from the configured address, never from a link of the answer
 */
final class VideoClient
{
    public const DONE = 'completed';
    private const FINAL = ['completed', 'failed', 'cancelled', 'canceled', 'expired'];
    private const HEIGHTS = ['480p' => 480, '540p' => 540, '720p' => 720, '768p' => 768, '1080p' => 1080, '1K' => 1024, '2K' => 1440, '4K' => 2160];

    private readonly HttpTransport $transport;
    private readonly HttpTransport $files;

    /**
     * @param float $pollEvery seconds between the questions about a job (10–30 by the docs of OpenRouter)
     * @param float $deadline seconds a job may take
     * @param int $maxVideoBytes the largest file taken
     */
    public function __construct(
        HttpClient $http,
        #[\SensitiveParameter]
        string $apiKey,
        string $baseUrl = OpenRouterClient::DEFAULT_BASE_URL,
        ?string $appName = null,
        ?string $appUrl = null,
        private readonly float $pollEvery = 10.0,
        private readonly float $deadline = 900.0,
        int $maxVideoBytes = 30 * 1024 * 1024,
    ) {
        if ($apiKey === '') {
            throw new \InvalidArgumentException('OpenRouter API key must not be empty');
        }
        $this->transport = new HttpTransport($http, $apiKey, $baseUrl, $appName, $appUrl, 10.0, 60.0, 60.0, 2 * 1024 * 1024);
        $this->files = new HttpTransport($http, $apiKey, $baseUrl, $appName, $appUrl, 10.0, 120.0, 600.0, $maxVideoBytes);
    }

    /**
     * @throws LlmException When the job is refused, fails, takes too long or brings no video.
     */
    public function generate(VideoRequest $request, ?Cancellation $cancellation = null): VideoResult
    {
        $payload = self::payload($request, $this->entry($request->model, $cancellation));
        $job = $this->transport->decodeJson($this->transport->send('POST', '/videos', $payload, 'application/json', $cancellation), $cancellation);
        $id = Json::string($job, 'id') ?? '';
        if (\preg_match('/^[A-Za-z0-9_.-]{1,128}$/', $id) !== 1) {
            throw new LlmException(ErrorKind::Unknown, 'OpenRouter: the video job has no id');
        }
        $status = \strtolower(Json::string($job, 'status') ?? '');
        $until = \microtime(true) + $this->deadline;
        while (!\in_array($status, self::FINAL, true)) {
            if (\microtime(true) >= $until) {
                throw new LlmException(ErrorKind::Timeout, \sprintf('OpenRouter: the video job %s did not end in %d s (status %s)', $id, (int) $this->deadline, $status ?: 'unknown'));
            }
            if ($this->pollEvery > 0) {
                delay($this->pollEvery, cancellation: $cancellation);
            }
            $job = $this->transport->decodeJson($this->transport->send('GET', '/videos/' . $id, null, 'application/json', $cancellation), $cancellation);
            $status = \strtolower(Json::string($job, 'status') ?? '');
        }
        if ($status !== self::DONE) {
            throw new LlmException(ErrorKind::BadRequest, \sprintf('OpenRouter: the video job ended %s: %s', $status, \mb_substr(Json::string($job, 'error') ?? '', 0, 300)));
        }
        $response = $this->files->send('GET', '/videos/' . $id . '/content', null, 'video/*', $cancellation);
        $mime = \strtolower(\trim(\explode(';', $response->getHeader('content-type') ?? '')[0]));
        try {
            $bytes = $response->getBody()->buffer($cancellation, $this->files->maxResponseBytes);
        } catch (\Amp\ByteStream\BufferException) {
            throw new LlmException(ErrorKind::Unknown, \sprintf('OpenRouter: the video is larger than %d MB', \intdiv($this->files->maxResponseBytes, 1024 * 1024)));
        }
        if ($bytes === '' || !\str_starts_with($mime, 'video/')) {
            throw new LlmException(ErrorKind::Unknown, 'OpenRouter: the job brought no video');
        }

        return new VideoResult(
            $bytes,
            $mime,
            $request->model,
            Json::float(Json::object($job, 'usage'), 'cost'),
            $id,
            isset($payload['duration']) && \is_int($payload['duration']) ? $payload['duration'] : null,
            isset($payload['resolution']) && \is_string($payload['resolution']) ? $payload['resolution'] : null,
            isset($payload['aspect_ratio']) && \is_string($payload['aspect_ratio']) ? $payload['aspect_ratio'] : null,
        );
    }

    /**
     * The body of a job, fitted to the model's entry of the list; an unknown model goes as asked, the API checks it.
     *
     * @param array<array-key, mixed> $entry
     * @return array<string, mixed>
     */
    public static function payload(VideoRequest $request, array $entry): array
    {
        $payload = ['model' => $request->model, 'prompt' => $request->prompt];
        if ($request->aspectRatio !== null) {
            $payload['aspect_ratio'] = self::nearestRatio($request->aspectRatio, self::strings($entry, 'supported_aspect_ratios'));
        }
        if ($request->resolution !== null) {
            $payload['resolution'] = self::nearestHeight($request->resolution, self::strings($entry, 'supported_resolutions'));
        }
        if ($request->duration !== null) {
            $payload['duration'] = self::nearestDuration($request->duration, self::ints($entry, 'supported_durations'));
        }
        if ($request->firstFrame !== null && ($entry === [] || \in_array('first_frame', self::strings($entry, 'supported_frame_images'), true))) {
            $payload['frame_images'] = [['type' => 'image_url', 'image_url' => ['url' => $request->firstFrame->dataUrl()], 'frame_type' => 'first_frame']];
        }
        if ($request->audio !== null && ($entry['generate_audio'] ?? false) === true) {
            $payload['generate_audio'] = $request->audio;
        }

        return $payload;
    }

    /**
     * The entry of the model in the public list of video models; empty — unknown or the list is not there.
     *
     * @return array<array-key, mixed>
     */
    private function entry(string $model, ?Cancellation $cancellation): array
    {
        try {
            $list = $this->transport->decodeJson($this->transport->send('GET', '/videos/models', null, 'application/json', $cancellation), $cancellation);
        } catch (LlmException) {
            return [];
        }
        foreach (Json::objects($list, 'data') as $entry) {
            if (Json::string($entry, 'id') === $model) {
                return $entry;
            }
        }

        return [];
    }

    /** @param list<int> $supported */
    private static function nearestDuration(int $asked, array $supported): int
    {
        $supported = \array_values(\array_filter($supported, static fn(int $d): bool => $d > 0));
        if ($supported === [] || \in_array($asked, $supported, true)) {
            return $asked;
        }
        \usort($supported, static fn(int $a, int $b): int => [\abs($a - $asked), $a] <=> [\abs($b - $asked), $b]);

        return $supported[0];
    }

    /** @param list<string> $supported */
    private static function nearestHeight(string $asked, array $supported): string
    {
        if ($supported === [] || \in_array($asked, $supported, true)) {
            return $asked;
        }
        $target = self::HEIGHTS[$asked] ?? null;
        $known = \array_values(\array_filter($supported, static fn(string $s): bool => isset(self::HEIGHTS[$s])));
        if ($target === null || $known === []) {
            return $supported[0];
        }
        \usort($known, static fn(string $a, string $b): int => \abs(self::HEIGHTS[$a] - $target) <=> \abs(self::HEIGHTS[$b] - $target));

        return $known[0];
    }

    /** @param list<string> $supported */
    private static function nearestRatio(string $asked, array $supported): string
    {
        if ($supported === [] || \in_array($asked, $supported, true)) {
            return $asked;
        }
        $ratio = static function (string $r): ?float {
            $parts = \explode(':', $r);
            return \count($parts) === 2 && (float) $parts[1] > 0 ? (float) $parts[0] / (float) $parts[1] : null;
        };
        $target = $ratio($asked);
        $known = \array_values(\array_filter($supported, static fn(string $s): bool => $ratio($s) !== null));
        if ($target === null || $known === []) {
            return $supported[0];
        }
        \usort($known, static fn(string $a, string $b): int => \abs((float) $ratio($a) - $target) <=> \abs((float) $ratio($b) - $target));

        return $known[0];
    }

    /**
     * @param array<array-key, mixed> $entry
     * @return list<string>
     */
    private static function strings(array $entry, string $key): array
    {
        /** @var mixed $list */
        $list = $entry[$key] ?? null;

        return \is_array($list) ? \array_values(\array_filter($list, 'is_string')) : [];
    }

    /**
     * @param array<array-key, mixed> $entry
     * @return list<int>
     */
    private static function ints(array $entry, string $key): array
    {
        /** @var mixed $list */
        $list = $entry[$key] ?? null;

        return \is_array($list) ? \array_values(\array_filter($list, 'is_int')) : [];
    }
}
