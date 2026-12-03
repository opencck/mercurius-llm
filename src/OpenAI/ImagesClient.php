<?php

declare(strict_types=1);

namespace Mercurius\Llm\OpenAI;

use Amp\ByteStream\BufferException;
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
 * Pictures of a provider that gives the images API of OpenAI (`POST /images/generations`): base64 in the answer, or a
 * link that is downloaded without the key and within a limit of size.
 *
 * spec: packages/llm/BRIEF.md#медиа-совместимых-провайдеров
 *
 * ref: references/hermes-agent/plugins/image_gen/xai/__init__.py@e96221fa:L290-L325 — the images API of xAI in the form of
 *      OpenAI; the link of the answer is fetched here, not handed on
 */
final class ImagesClient
{
    private const MIMES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];

    private readonly HttpTransport $transport;
    private readonly HttpTransport $links;

    public function __construct(
        HttpClient $http,
        #[\SensitiveParameter]
        string $apiKey,
        string $baseUrl,
        private readonly string $provider,
        int $maxBytes = 20 * 1024 * 1024,
        /**
         * The client a link of a picture is fetched with: the caller gives one that follows no redirects and dials no
         * inner address — the link comes from the answer of a provider; null — the client of the API
         */
        ?HttpClient $links = null,
    ) {
        $this->transport = new HttpTransport($http, $apiKey, \rtrim($baseUrl, '/'), null, null, 10.0, 180.0, 300.0, (int) ((float) $maxBytes * 1.4) + 65536);
        $this->links = new HttpTransport($links ?? $http, null, '', null, null, 10.0, 60.0, 120.0, $maxBytes);
    }

    /**
     * @param ?string $format the response_format to ask for (b64_json); null — the provider takes no such field
     * @throws LlmException when no picture comes, or a picture by its link is too large
     */
    public function generate(ImageRequest $request, ?string $format, ?Cancellation $cancellation = null): ImageResult
    {
        $payload = ['model' => $request->model, 'prompt' => $request->prompt, 'n' => $request->count];
        if ($format !== null) {
            $payload['response_format'] = $format;
        }
        $data = $this->transport->decodeJson($this->transport->send('POST', '/images/generations', $payload, 'application/json', $cancellation), $cancellation);

        $images = [];
        foreach (Json::objects($data, 'data') as $entry) {
            $base64 = Json::string($entry, 'b64_json');
            if ($base64 !== null) {
                $bytes = \base64_decode($base64, true);
                if ($bytes !== false && $bytes !== '') {
                    $images[] = MediaPart::image('image/png', $bytes);
                }
                continue;
            }
            $url = Json::string($entry, 'url');
            if ($url !== null && \str_starts_with($url, 'https://')) {
                $images[] = $this->download($url, $cancellation);
            }
        }
        if ($images === []) {
            throw new LlmException(ErrorKind::Unknown, $this->provider . ': the image model returned no picture');
        }

        // the tokens of GPT Image (input_tokens, output_tokens) or of the chat form: the limits of tokens hold them
        $usage = Json::object($data, 'usage');

        return new ImageResult($images, new Usage(
            Json::int($usage, 'input_tokens') ?? Json::int($usage, 'prompt_tokens') ?? 0,
            Json::int($usage, 'output_tokens') ?? Json::int($usage, 'completion_tokens') ?? 0,
        ), $request->model);
    }

    /** @throws LlmException */
    private function download(string $url, ?Cancellation $cancellation): MediaPart
    {
        $response = $this->links->send('GET', $url, null, 'image/*', $cancellation);
        $tooLarge = new LlmException(ErrorKind::Unknown, \sprintf('%s: the picture is larger than %d MB', $this->provider, \max(1, \intdiv($this->links->maxResponseBytes, 1024 * 1024))));
        try {
            $bytes = $response->getBody()->buffer($cancellation, $this->links->maxResponseBytes);
        } catch (BufferException) {
            throw $tooLarge;
        }
        if (\strlen($bytes) > $this->links->maxResponseBytes) {
            throw $tooLarge;
        }
        $mime = \strtolower(\trim(\explode(';', $response->getHeader('content-type') ?? '')[0]));

        return MediaPart::image(\in_array($mime, self::MIMES, true) ? $mime : 'image/png', $bytes);
    }
}
