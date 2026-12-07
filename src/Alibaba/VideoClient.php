<?php

declare(strict_types=1);

namespace Mercurius\Llm\Alibaba;

use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\Request;
use Mercurius\Llm\ClientIdentity;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\OpenRouter\Json;
use Mercurius\Llm\VideoRequest;
use Mercurius\Llm\VideoResult;

use function Amp\delay;

/**
 * Videos from the Wan models of Alibaba Model Studio: a task (`POST /api/v1/services/aigc/video-generation/video-synthesis`
 * with `X-DashScope-Async: enable`), asked about until it ends (`GET /api/v1/tasks/{id}`), the file taken from the link
 * of the answer (`output.video_url`, a signed link that lives 24 hours). The host is the one of the key — the address
 * of the workspace or the general one of the region; the link is taken only over HTTPS on aliyuncs.com, without the key.
 *
 * The body is the one of Wan 3.0 (`input.media` with a `first_frame`, `parameters.resolution` as `720P`, `ratio`,
 * `duration`, `audio`); a Wan 2.x model takes the same `resolution`, `ratio` and `duration`, without `audio`.
 *
 * spec: packages/llm/BRIEF.md#видео
 */
final class VideoClient
{
    private const SUBMIT = '/api/v1/services/aigc/video-generation/video-synthesis';
    private const FINAL = ['SUCCEEDED', 'FAILED', 'CANCELED', 'UNKNOWN'];
    private const RATIOS = ['21:9', '16:9', '4:3', '1:1', '3:4', '9:16'];
    private const DOWNLOAD_TRIES = 3;

    private readonly string $origin;

    /**
     * @param string $baseUrl the address of the key: its scheme and host are taken (`…/compatible-mode/v1` works)
     * @param float $pollEvery seconds between the questions about a task (Alibaba advises about 15)
     * @param int $maxVideoBytes the largest video taken into memory
     * @param ?string $downloadDir a folder for the file of the video: it goes there by the stream, not into memory, up to
     *        $maxFileBytes; the file is the caller's to remove
     */
    public function __construct(
        private readonly HttpClient $http,
        #[\SensitiveParameter]
        private readonly string $apiKey,
        string $baseUrl,
        private readonly string $version = 'dev',
        private readonly float $pollEvery = 15.0,
        private readonly float $deadline = 900.0,
        private readonly int $maxVideoBytes = 30 * 1024 * 1024,
        private readonly ?string $downloadDir = null,
        private readonly int $maxFileBytes = 2 * 1024 * 1024 * 1024,
    ) {
        $parts = \parse_url($baseUrl);
        $host = \is_array($parts) ? \strtolower($parts['host'] ?? '') : '';
        if ($apiKey === '' || !\is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || !self::alibaba($host)) {
            throw new \InvalidArgumentException('An Alibaba key and an https address on aliyuncs.com are needed');
        }
        $this->origin = 'https://' . $host;
    }

    /**
     * @throws LlmException When the task is refused, fails, takes too long or brings no video.
     */
    public function generate(VideoRequest $request, ?Cancellation $cancellation = null): VideoResult
    {
        $body = self::body($request);
        $task = $this->call('POST', self::SUBMIT, $body, $cancellation);
        $id = Json::string(Json::object($task, 'output'), 'task_id') ?? '';
        if (\preg_match('/^[A-Za-z0-9-]{1,128}$/', $id) !== 1) {
            throw new LlmException(ErrorKind::Unknown, 'Alibaba: the video task has no id');
        }
        $output = Json::object($task, 'output');
        $status = \strtoupper(Json::string($output, 'task_status') ?? '');
        $until = \microtime(true) + $this->deadline;
        while (!\in_array($status, self::FINAL, true)) {
            if (\microtime(true) >= $until) {
                throw new LlmException(ErrorKind::Timeout, \sprintf('Alibaba: the video task %s did not end in %d s (status %s)', $id, (int) $this->deadline, $status ?: 'unknown'));
            }
            if ($this->pollEvery > 0) {
                delay($this->pollEvery, cancellation: $cancellation);
            }
            $task = $this->call('GET', '/api/v1/tasks/' . $id, null, $cancellation);
            $output = Json::object($task, 'output');
            $status = \strtoupper(Json::string($output, 'task_status') ?? '');
        }
        if ($status !== 'SUCCEEDED') {
            $code = Json::string($output, 'code') ?? '';
            throw new LlmException(self::kind($code, 400), \sprintf('Alibaba: the video task ended %s: %s %s', $status, $code, \mb_substr(Json::string($output, 'message') ?? '', 0, 300)));
        }
        [$bytes, $file] = $this->download(Json::string($output, 'video_url') ?? '', $cancellation);
        $usage = Json::object($task, 'usage');
        $sr = Json::int($usage, 'SR');
        /** @var mixed $asked */
        $asked = $body['parameters']['duration'] ?? null;

        return new VideoResult(
            $bytes,
            'video/mp4',
            $request->model,
            null,
            $id,
            Json::int($usage, 'output_video_duration') ?? Json::int($usage, 'duration') ?? (\is_int($asked) ? $asked : null),
            $sr !== null ? $sr . 'p' : null,
            Json::string($usage, 'ratio'),
            $file,
        );
    }

    /**
     * The body of a task: the prompt, the first frame as a data: URL, the parameters the model takes.
     *
     * @return array{model: string, input: array<string, mixed>, parameters: array<string, mixed>}
     */
    public static function body(VideoRequest $request): array
    {
        $wan3 = \str_starts_with(\strtolower($request->model), 'wan3');
        $input = ['prompt' => $request->prompt];
        if ($request->firstFrame !== null) {
            $input['media'] = [['type' => 'first_frame', 'url' => $request->firstFrame->dataUrl()]];
        }
        $parameters = ['watermark' => false];
        if ($request->resolution !== null) {
            $height = (int) $request->resolution;
            $parameters['resolution'] = $height <= 480 && $wan3 ? '480P' : ($height <= 720 ? '720P' : '1080P');
        }
        if ($request->aspectRatio !== null) {
            $parameters['ratio'] = \in_array($request->aspectRatio, self::RATIOS, true) ? $request->aspectRatio : '16:9';
        }
        if ($request->duration !== null) {
            $parameters['duration'] = \max(2, \min($wan3 ? 30 : 15, $request->duration));
        }
        if ($request->audio !== null && $wan3) {
            $parameters['audio'] = $request->audio;
        }

        return ['model' => $request->model, 'input' => $input, 'parameters' => $parameters];
    }

    /**
     * @param 'GET'|'POST' $method
     * @param array<string, mixed>|null $json
     * @return array<array-key, mixed>
     */
    private function call(string $method, string $path, ?array $json, ?Cancellation $cancellation): array
    {
        $request = new Request($this->origin . $path, $method);
        $request->setHeader('authorization', 'Bearer ' . $this->apiKey);
        $request->setHeader('accept', 'application/json');
        foreach (ClientIdentity::headers($this->version) as $name => $value) {
            $request->setHeader($name, $value);
        }
        if ($json !== null) {
            $request->setHeader('content-type', 'application/json');
            $request->setHeader('x-dashscope-async', 'enable');
            $request->setBody(\json_encode($json, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
        }
        $request->setTransferTimeout(60);
        $request->setBodySizeLimit(1024 * 1024);
        try {
            $response = $this->http->request($request, $cancellation);
            $text = $response->getBody()->buffer($cancellation, 1024 * 1024);
        } catch (\Amp\CancelledException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new LlmException(ErrorKind::Network, 'Alibaba is not reachable: ' . (new \ReflectionClass($e))->getShortName());
        }
        try {
            /** @var mixed $data */
            $data = \json_decode($text, true, 32, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $data = [];
        }
        $data = \is_array($data) ? $data : [];
        $status = $response->getStatus();
        if ($status < 200 || $status >= 300) {
            $code = Json::string($data, 'code') ?? '';
            throw new LlmException(self::kind($code, $status), \sprintf('Alibaba (%d): %s %s', $status, $code, \mb_substr(Json::string($data, 'message') ?? '', 0, 300)), $status);
        }

        return $data;
    }

    /**
     * The file of the link of a finished task: HTTPS on aliyuncs.com, without the key. The video is made and paid for by
     * then, and the link lives a day: a broken download is tried again, not given up.
     *
     * spec: packages/llm/BRIEF.md#видео — the link is taken up to three times; with a folder the file goes to the disk
     * ref: references/hermes-agent/plugins/video_gen/xai/__init__.py@e96221fa:L287-L296 — hermes gives back the link
     *      and downloads nothing; here the file is taken, so its tries are ours
     *
     * @return array{string, ?string} the bytes, or '' and the path of the file in the folder
     */
    private function download(string $url, ?Cancellation $cancellation): array
    {
        $parts = \parse_url($url);
        $host = \is_array($parts) ? \strtolower($parts['host'] ?? '') : '';
        if (!\is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || !self::alibaba($host)) {
            throw new LlmException(ErrorKind::Unknown, 'Alibaba: the task gave no link to a video on aliyuncs.com');
        }
        $last = new LlmException(ErrorKind::Network, 'Alibaba: the video was not downloaded');
        for ($try = 1; $try <= self::DOWNLOAD_TRIES; $try++) {
            if ($try > 1 && $this->pollEvery > 0) {
                delay(\min(5.0, $this->pollEvery), cancellation: $cancellation);
            }
            try {
                return $this->downloadOnce($url, $cancellation);
            } catch (LlmException $e) {
                if ($e->kind !== ErrorKind::Network) {
                    throw $e;
                }
                $last = $e;
            }
        }
        throw $last;
    }

    /** @return array{string, ?string} */
    private function downloadOnce(string $url, ?Cancellation $cancellation): array
    {
        $limit = $this->downloadDir === null ? $this->maxVideoBytes : $this->maxFileBytes;
        $request = new Request($url, 'GET');
        // a slow link of a big file: the whole transfer may be long, a pause of a minute is not
        $request->setTransferTimeout($this->downloadDir === null ? 600 : 3600);
        $request->setInactivityTimeout(60);
        $request->setBodySizeLimit($limit);
        $file = null;
        if ($this->downloadDir !== null) {
            $file = \tempnam($this->downloadDir, 'video-');
            if ($file === false) {
                throw new LlmException(ErrorKind::Unknown, 'Alibaba: no room for the file of the video');
            }
        }
        $kept = false;
        try {
            $response = $this->http->request($request, $cancellation);
            $status = $response->getStatus();
            if ($status !== 200) {
                $response->getBody()->close();
                throw new LlmException($status >= 500 ? ErrorKind::Network : ErrorKind::Unknown, \sprintf('Alibaba: the video was not downloaded (HTTP %d)', $status));
            }
            if ($file === null) {
                $bytes = $response->getBody()->buffer($cancellation, $limit);
                if ($bytes === '') {
                    throw new LlmException(ErrorKind::Unknown, 'Alibaba: the video was not downloaded (empty)');
                }
                return [$bytes, null];
            }
            $handle = \fopen($file, 'wb');
            if ($handle === false) {
                throw new LlmException(ErrorKind::Unknown, 'Alibaba: no room for the file of the video');
            }
            $out = new \Amp\ByteStream\WritableResourceStream($handle);
            try {
                \Amp\ByteStream\pipe($response->getBody(), $out, $cancellation);
            } finally {
                $out->close();
            }
            if ((int) \filesize($file) === 0) {
                throw new LlmException(ErrorKind::Unknown, 'Alibaba: the video was not downloaded (empty)');
            }
            $kept = true;
            return ['', $file];
        } catch (LlmException $e) {
            throw $e;
        } catch (\Amp\CancelledException $e) {
            throw $e;
        } catch (\Amp\ByteStream\BufferException | \Amp\Http\Client\ParseException) {
            throw new LlmException(ErrorKind::Unknown, \sprintf('Alibaba: the video is larger than %d MB', \intdiv($limit, 1024 * 1024)));
        } catch (\Throwable $e) {
            throw new LlmException(ErrorKind::Network, 'Alibaba: the video was not downloaded: ' . (new \ReflectionClass($e))->getShortName());
        } finally {
            if ($file !== null && !$kept) {
                @\unlink($file);
            }
        }
    }

    private static function alibaba(string $host): bool
    {
        return $host === 'aliyuncs.com' || \str_ends_with($host, '.aliyuncs.com');
    }

    /** An error of Alibaba by its code: a used-up or unpaid quota is a matter of money, not of the request. */
    private static function kind(string $code, int $status): ErrorKind
    {
        return match (true) {
            \str_contains($code, 'Arrearage'), \str_contains($code, 'FreeTier'), \str_contains($code, 'AllocationQuota'), \str_contains($code, 'BudgetLimit') => ErrorKind::InsufficientCredits,
            $status === 401, $code === 'InvalidApiKey' => ErrorKind::Auth,
            $code === 'DataInspectionFailed' => ErrorKind::ContentFilter,
            $status === 429 => ErrorKind::RateLimited,
            $status >= 500 => ErrorKind::Server,
            default => ErrorKind::BadRequest,
        };
    }
}
