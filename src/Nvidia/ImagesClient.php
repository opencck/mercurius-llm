<?php

declare(strict_types=1);

namespace Mercurius\Llm\Nvidia;

use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\ImageRequest;
use Mercurius\Llm\ImageResult;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\MediaPart;
use Mercurius\Llm\OpenRouter\HttpTransport;
use Mercurius\Llm\OpenRouter\Json;
use Mercurius\Llm\Usage;

/**
 * Pictures of the models NVIDIA hosts: every model has an address of its own, `POST /v1/genai/<author>/<name>`, and a
 * strict schema — `prompt` and a size, one picture a request; a field it does not know (`seed`, `model`, `n`) is a 422.
 * The answer is `{artifacts: [{base64, finishReason}]}`; no tokens and no price come with it.
 *
 * Hermes draws nothing through NVIDIA: there is no reference for this client.
 *
 * spec: packages/llm/BRIEF.md#nvidia-nim
 *
 * ref: docs/nvidia-nim-image-flux-3-klein.md:L140-L148, L232-L262 (fetched 2026-12-12) — the address, the answer and
 *      the sizes; live (2026-12-12) the address is spelled `flux-3-image-klein`, and `width` with `height` are taken
 */
final class ImagesClient
{
    public const BASE = Api::AI . '/genai';

    /** The sides a model draws, in pixels. */
    private const SIDES = [768, 832, 896, 960, 1024, 1088, 1152, 1216, 1280, 1344];

    private readonly HttpTransport $transport;

    public function __construct(HttpClient $http, #[\SensitiveParameter] string $apiKey, string $version, int $maxBytes = 20 * 1024 * 1024)
    {
        $this->transport = Api::transport($http, $apiKey, self::BASE, $version, 180.0, 300.0, (int) ((float) $maxBytes * 1.4) + 65536);
    }

    /** @throws LlmException */
    public function generate(ImageRequest $request, ?Cancellation $cancellation = null): ImageResult
    {
        $payload = ['prompt' => $request->prompt];
        $size = self::size($request->aspectRatio);
        if ($size !== null) {
            [$payload['width'], $payload['height']] = $size;
        }
        $data = Api::post($this->transport, '/' . Api::path($request->model), $payload, $cancellation);

        $images = [];
        $filtered = false;
        foreach (Json::objects($data, 'artifacts') as $artifact) {
            $filtered = $filtered || \strtoupper(Json::string($artifact, 'finishReason') ?? '') === 'CONTENT_FILTERED';
            $bytes = \base64_decode(Json::string($artifact, 'base64') ?? '', true);
            if ($bytes !== false && $bytes !== '') {
                $images[] = MediaPart::image(\str_starts_with($bytes, "\x89PNG") ? 'image/png' : 'image/jpeg', $bytes);
            }
        }
        if ($images === []) {
            throw $filtered
                ? new LlmException(ErrorKind::ContentFilter, Api::NAME . ': the picture was withheld by the content filter')
                : new LlmException(ErrorKind::Unknown, Api::NAME . ': the image model returned no picture');
        }

        return new ImageResult($images, new Usage(), $request->model);
    }

    /**
     * The size of the model nearest to a ratio: both sides from its list, the nearest ratio first, then the area
     * nearest to a megapixel.
     *
     * @return array{int, int}|null null — the size of the model itself
     */
    public static function size(?string $aspectRatio): ?array
    {
        if ($aspectRatio === null || \preg_match('/^(\d{1,2}):(\d{1,2})$/', $aspectRatio, $parts) !== 1 || (int) $parts[1] === 0 || (int) $parts[2] === 0) {
            return null;
        }
        $ratio = (int) $parts[1] / (int) $parts[2];
        $best = null;
        $bestScore = null;
        foreach (self::SIDES as $width) {
            foreach (self::SIDES as $height) {
                $score = [\round(\abs(\log($width / $height) - \log($ratio)), 3), \abs($width * $height - 1024 * 1024)];
                if ($bestScore === null || $score < $bestScore) {
                    $bestScore = $score;
                    $best = [$width, $height];
                }
            }
        }

        return $best;
    }
}
