<?php

declare(strict_types=1);

namespace Mercurius\Llm\OpenRouter;

use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\TranscriptionResult;
use Mercurius\Llm\Usage;

/**
 * Text from speech by the speech-to-text models of OpenRouter (`POST /audio/transcriptions`). Unlike OpenAI's
 * endpoint of the same name it takes JSON, not a form: the audio as base64 with its format; the answer brings the text
 * and the cost.
 *
 * spec: packages/llm/BRIEF.md#речь
 */
final class TranscriptionClient
{
    /** the formats OpenRouter names; a voice message of Telegram is ogg (opus) */
    public const FORMATS = ['wav', 'mp3', 'flac', 'm4a', 'ogg', 'webm', 'aac', 'mp4'];

    private readonly HttpTransport $transport;

    public function __construct(
        HttpClient $http,
        #[\SensitiveParameter]
        string $apiKey,
        string $baseUrl = OpenRouterClient::DEFAULT_BASE_URL,
        ?string $appName = null,
        ?string $appUrl = null,
    ) {
        if ($apiKey === '') {
            throw new \InvalidArgumentException('OpenRouter API key must not be empty');
        }
        $this->transport = new HttpTransport($http, $apiKey, $baseUrl, $appName, $appUrl, 10.0, 180.0, 300.0, 4 * 1024 * 1024);
    }

    /**
     * @param string $fileName its extension names the format of the audio
     * @throws LlmException
     */
    public function transcribe(string $model, string $audio, string $fileName, ?string $language = null, ?Cancellation $cancellation = null): TranscriptionResult
    {
        $data = $this->transport->decodeJson($this->transport->send('POST', '/audio/transcriptions', self::payload($model, $audio, $fileName, $language), 'application/json', $cancellation), $cancellation);
        $text = \trim(Json::string($data, 'text') ?? '');
        if ($text === '') {
            throw new LlmException(ErrorKind::Unknown, 'OpenRouter: the speech-to-text model returned no text');
        }
        $usage = Json::object($data, 'usage');

        return new TranscriptionResult(
            $text,
            $model,
            new Usage(Json::int($usage, 'input_tokens') ?? 0, Json::int($usage, 'output_tokens') ?? 0, costUsd: Json::float($usage, 'cost')),
            Json::float($usage, 'seconds'),
        );
    }

    /** @return array<string, mixed> */
    public static function payload(string $model, string $audio, string $fileName, ?string $language = null): array
    {
        $ext = \strtolower(\pathinfo($fileName, \PATHINFO_EXTENSION));
        $format = match ($ext) {
            'oga', 'opus' => 'ogg',
            'mpga', 'mpeg' => 'mp3',
            default => \in_array($ext, self::FORMATS, true) ? $ext : 'ogg',
        };
        $payload = ['model' => $model, 'input_audio' => ['data' => \base64_encode($audio), 'format' => $format]];
        if ($language !== null && \preg_match('~^[a-z]{2}$~', $language) === 1) {
            $payload['language'] = $language;
        }

        return $payload;
    }
}
