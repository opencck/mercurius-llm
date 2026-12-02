<?php

declare(strict_types=1);

namespace Mercurius\Llm\OpenRouter;

use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\SpeechRequest;
use Mercurius\Llm\SpeechResult;

/**
 * Speech from the text-to-speech models of OpenRouter (`POST /audio/speech`, the shape of OpenAI's speech API). The
 * request is fitted to what the model takes, read from the public card `GET /audio/speech/models/{id}`: a voice of its
 * list (most models refuse a call without one), a format it gives — a compressed one first; raw PCM, the only format of
 * some models, comes with its rate in the content type and is wrapped as WAV, so any player opens it.
 *
 * spec: packages/llm/BRIEF.md#речь
 *
 * ref: references/hermes-agent/tools/tts_tool_openai.py@e96221fa:L179-L186 (_generate_openai_tts) — model, voice,
 *      input and response_format, instructions only when given; the voice here is one the model lists, not a default
 *      of one provider
 */
final class SpeechClient
{
    /** the formats taken first: compressed ones, then lossless, raw PCM last */
    private const PREFERRED = ['mp3', 'opus', 'aac', 'wav', 'flac', 'pcm'];
    private const MIMES = ['mp3' => 'audio/mpeg', 'mpeg' => 'audio/mpeg', 'opus' => 'audio/ogg', 'ogg' => 'audio/ogg', 'aac' => 'audio/aac', 'wav' => 'audio/wav', 'x-wav' => 'audio/wav', 'wave' => 'audio/wav', 'flac' => 'audio/flac'];

    private readonly HttpTransport $transport;
    private readonly HttpTransport $audio;

    public function __construct(
        HttpClient $http,
        #[\SensitiveParameter]
        string $apiKey,
        string $baseUrl = OpenRouterClient::DEFAULT_BASE_URL,
        ?string $appName = null,
        ?string $appUrl = null,
        int $maxAudioBytes = 30 * 1024 * 1024,
    ) {
        if ($apiKey === '') {
            throw new \InvalidArgumentException('OpenRouter API key must not be empty');
        }
        $this->transport = new HttpTransport($http, $apiKey, $baseUrl, $appName, $appUrl, 10.0, 30.0, 30.0, 1024 * 1024);
        $this->audio = new HttpTransport($http, $apiKey, $baseUrl, $appName, $appUrl, 10.0, 120.0, 300.0, $maxAudioBytes);
    }

    /**
     * @throws LlmException When the model refuses, the answer is no audio or is too large.
     */
    public function generate(SpeechRequest $request, ?Cancellation $cancellation = null): SpeechResult
    {
        $payload = self::payload($request, $this->parameters($request->model, $cancellation));
        $response = $this->audio->send('POST', '/audio/speech', $payload, 'audio/*', $cancellation);
        $type = \strtolower($response->getHeader('content-type') ?? '');
        try {
            $bytes = $response->getBody()->buffer($cancellation, $this->audio->maxResponseBytes);
        } catch (\Amp\ByteStream\BufferException) {
            throw new LlmException(ErrorKind::Unknown, \sprintf('OpenRouter: the speech is larger than %d MB', \intdiv($this->audio->maxResponseBytes, 1024 * 1024)));
        }
        [$bytes, $mime] = self::audio($bytes, $type, $payload['response_format'] ?? null);

        return new SpeechResult($bytes, $mime, $request->model, $payload['voice'] ?? null, $response->getHeader('x-generation-id'));
    }

    /**
     * The body of the call, fitted to the speech parameters of the model; unknown ones — as asked, the API checks them.
     *
     * @param array<array-key, mixed> $parameters `supported_parameters` of the speech output of the model's card
     * @return array<string, string>
     */
    public static function payload(SpeechRequest $request, array $parameters): array
    {
        $payload = ['model' => $request->model, 'input' => $request->text];
        $voices = self::values($parameters, 'voice');
        $voice = $request->voice !== null && $request->voice !== '' && ($voices === [] || \in_array($request->voice, $voices, true)) ? $request->voice : ($voices[0] ?? null);
        if ($voice !== null) {
            $payload['voice'] = $voice;
        }
        $formats = self::values($parameters, 'response_format');
        foreach (self::PREFERRED as $format) {
            if (\in_array($format, $formats, true)) {
                $payload['response_format'] = $format;
                break;
            }
        }
        if ($request->instructions !== null && \trim($request->instructions) !== '') {
            $payload['instructions'] = $request->instructions;
        }

        return $payload;
    }

    /**
     * The file and its type: raw PCM (`audio/pcm;rate=44100;channels=1`, 16-bit little-endian) wrapped as WAV.
     *
     * @return array{string, string}
     * @throws LlmException
     */
    public static function audio(string $bytes, string $contentType, ?string $format): array
    {
        $parts = \array_map('trim', \explode(';', $contentType));
        $mime = $parts[0];
        if ($bytes === '' || \str_starts_with($mime, 'application/json') || \str_starts_with($mime, 'text/')) {
            throw new LlmException(ErrorKind::Unknown, 'OpenRouter: the speech model returned no audio');
        }
        if ($mime === 'audio/pcm' || $mime === 'audio/l16' || ($format === 'pcm' && !\str_starts_with($mime, 'audio/') )) {
            $rate = 24000;
            $channels = 1;
            foreach (\array_slice($parts, 1) as $part) {
                [$name, $value] = \array_map('trim', \explode('=', $part, 2) + [1 => '']);
                if ($name === 'rate' && \ctype_digit($value)) {
                    $rate = \max(8000, \min(192000, (int) $value));
                } elseif ($name === 'channels' && \ctype_digit($value)) {
                    $channels = \max(1, \min(2, (int) $value));
                }
            }
            return [self::wav($bytes, $rate, $channels), 'audio/wav'];
        }
        $sub = \explode('/', $mime)[1] ?? '';
        if (\str_starts_with($mime, 'audio/')) {
            return [$bytes, self::MIMES[$sub] ?? $mime];
        }

        return [$bytes, self::MIMES[$format ?? ''] ?? 'audio/mpeg'];
    }

    /** 16-bit PCM in a RIFF/WAVE container. */
    public static function wav(string $pcm, int $rate, int $channels): string
    {
        $pcm = \strlen($pcm) % 2 === 1 ? \substr($pcm, 0, -1) : $pcm;
        $block = $channels * 2;

        return 'RIFF' . \pack('V', 36 + \strlen($pcm)) . 'WAVE'
            . 'fmt ' . \pack('VvvVVvv', 16, 1, $channels, $rate, $rate * $block, $block, 16)
            . 'data' . \pack('V', \strlen($pcm)) . $pcm;
    }

    /**
     * The speech parameters of the model from its public card; empty — unknown or the card is not there. A variant
     * (`:free`) has the card of its model.
     *
     * @return array<array-key, mixed>
     */
    private function parameters(string $model, ?Cancellation $cancellation): array
    {
        $id = (string) \preg_replace('~:[a-z0-9_-]+$~', '', $model);
        if (\preg_match('~^[A-Za-z0-9._-]+/[A-Za-z0-9._-]+$~', $id) !== 1) {
            return [];
        }
        try {
            $card = $this->transport->decodeJson($this->transport->send('GET', '/audio/speech/models/' . $id, null, 'application/json', $cancellation), $cancellation);
        } catch (LlmException) {
            return [];
        }
        $card = Json::has($card, 'data') ? Json::object($card, 'data') : $card;
        foreach (Json::objects($card, 'output_modalities') as $output) {
            if (Json::string($output, 'type') === 'speech') {
                return Json::object($output, 'supported_parameters');
            }
        }

        return [];
    }

    /**
     * @param array<array-key, mixed> $parameters
     * @return list<string> the values of an enum parameter; empty — any or unknown
     */
    private static function values(array $parameters, string $name): array
    {
        $parameter = Json::object($parameters, $name);

        return Json::string($parameter, 'type') === 'enum' ? Json::strings($parameter, 'values') : [];
    }
}
