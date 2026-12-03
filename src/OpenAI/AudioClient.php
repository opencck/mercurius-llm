<?php

declare(strict_types=1);

namespace Mercurius\Llm\OpenAI;

use Amp\ByteStream\BufferException;
use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\OpenRouter\HttpTransport;
use Mercurius\Llm\OpenRouter\SpeechClient;
use Mercurius\Llm\SpeechRequest;
use Mercurius\Llm\SpeechResult;

/**
 * Speech of a provider that gives the speech API of OpenAI (`POST /audio/speech`). A text longer than the model takes
 * in one request is said in parts, cut by sentences; the parts in WAV are joined into one file.
 *
 * spec: packages/llm/BRIEF.md#медиа-совместимых-провайдеров
 *
 * ref: references/hermes-agent/tools/tts_tool_openai.py@e96221fa:L113-L130 (_openai_speech_create_with_format_fallback) — the body of the speech API of OpenAI (model, input,
 *      voice, response_format); the parts and their joining are ours: Groq Orpheus takes 200 characters
 */
final class AudioClient
{
    private readonly HttpTransport $transport;

    public function __construct(
        HttpClient $http,
        #[\SensitiveParameter]
        string $apiKey,
        string $baseUrl,
        private readonly string $provider,
        int $maxAudioBytes = 25 * 1024 * 1024,
    ) {
        $this->transport = new HttpTransport($http, $apiKey, \rtrim($baseUrl, '/'), null, null, 10.0, 120.0, 300.0, $maxAudioBytes);
    }

    /**
     * @param string $format the response_format to ask for (wav, mp3, …)
     * @param ?int $limit characters of one request; null — the whole text at once
     * @throws LlmException when a part gives no audio, or several parts are not WAV
     */
    public function speak(SpeechRequest $request, string $format = 'mp3', ?int $limit = null, ?Cancellation $cancellation = null): SpeechResult
    {
        $parts = $limit === null ? [$request->text] : self::split($request->text, $limit);
        $sounds = [];
        $mime = 'application/octet-stream';
        foreach ($parts as $part) {
            $payload = ['model' => $request->model, 'input' => $part, 'response_format' => $format];
            if ($request->voice !== null && $request->voice !== '') {
                $payload['voice'] = $request->voice;
            }
            if ($request->instructions !== null && \trim($request->instructions) !== '') {
                $payload['instructions'] = $request->instructions;
            }
            $response = $this->transport->send('POST', '/audio/speech', $payload, 'audio/*', $cancellation);
            try {
                $bytes = $response->getBody()->buffer($cancellation, $this->transport->maxResponseBytes);
            } catch (BufferException) {
                throw new LlmException(ErrorKind::Unknown, \sprintf('%s: the speech is larger than %d MB', $this->provider, \intdiv($this->transport->maxResponseBytes, 1024 * 1024)));
            }
            [$sound, $mime] = SpeechClient::audio($bytes, \strtolower($response->getHeader('content-type') ?? ''), $format);
            $sounds[] = $sound;
        }
        if (\count($sounds) > 1) {
            if ($mime !== 'audio/wav' && $mime !== 'audio/x-wav' && $mime !== 'audio/wave') {
                throw new LlmException(ErrorKind::Unknown, \sprintf('%s: speech in several parts is joined only in WAV, the model gave %s', $this->provider, $mime));
            }

            return new SpeechResult(self::joinWav($sounds), 'audio/wav', $request->model, $request->voice);
        }

        return new SpeechResult($sounds[0] ?? '', $mime, $request->model, $request->voice);
    }

    /**
     * The text in parts of at most $limit characters: by sentences, a longer sentence by words, a longer word by
     * characters. Spaces between the parts are dropped; nothing else is.
     *
     * @return list<string>
     */
    public static function split(string $text, int $limit): array
    {
        $limit = \max(1, $limit);
        $pieces = [];
        foreach (\preg_split('/(?<=[.!?…;])\s+/u', \trim($text)) ?: [] as $sentence) {
            if (\mb_strlen($sentence) <= $limit) {
                $pieces[] = $sentence;
                continue;
            }
            foreach (\preg_split('/\s+/u', $sentence) ?: [] as $word) {
                foreach (\mb_strlen($word) <= $limit ? [$word] : \mb_str_split($word, $limit) as $chunk) {
                    $pieces[] = $chunk;
                }
            }
        }
        $parts = [];
        $current = '';
        foreach ($pieces as $piece) {
            if ($piece === '') {
                continue;
            }
            $joined = $current === '' ? $piece : $current . ' ' . $piece;
            if (\mb_strlen($joined) <= $limit) {
                $current = $joined;
                continue;
            }
            $parts[] = $current;
            $current = $piece;
        }
        if ($current !== '') {
            $parts[] = $current;
        }

        return $parts;
    }

    /**
     * WAV files of one format as one: the chunks of the first before its data, then the data of all, sizes counted anew.
     *
     * @param list<string> $parts
     * @throws LlmException when a part is not WAV
     */
    public static function joinWav(array $parts): string
    {
        $head = null;
        $data = '';
        foreach ($parts as $part) {
            [$before, $samples] = self::wavParts($part);
            $head ??= $before;
            $data .= $samples;
        }
        $head ??= '';

        return 'RIFF' . \pack('V', 4 + \strlen($head) + 8 + \strlen($data)) . 'WAVE' . $head . 'data' . \pack('V', \strlen($data)) . $data;
    }

    /**
     * The chunks before the data and the data of a WAV file.
     *
     * @return array{string, string}
     * @throws LlmException
     */
    private static function wavParts(string $wav): array
    {
        if (\strlen($wav) < 12 || \substr($wav, 0, 4) !== 'RIFF' || \substr($wav, 8, 4) !== 'WAVE') {
            throw new LlmException(ErrorKind::Unknown, 'A part of the speech is not WAV');
        }
        $offset = 12;
        $before = '';
        while ($offset + 8 <= \strlen($wav)) {
            $id = \substr($wav, $offset, 4);
            /** @var array<int, int>|false $unpacked */
            $unpacked = \unpack('V', \substr($wav, $offset + 4, 4));
            $size = $unpacked === false ? 0 : ($unpacked[1] ?? 0);
            if ($id === 'data') {
                // a stream that did not know its length says 0 or more than it has: the rest of the file is the data
                $length = $size > 0 && $offset + 8 + $size <= \strlen($wav) ? $size : \strlen($wav) - $offset - 8;

                return [$before, \substr($wav, $offset + 8, $length)];
            }
            $chunk = \substr($wav, $offset, 8 + $size + ($size % 2));
            $before .= $chunk;
            $offset += \strlen($chunk);
        }

        throw new LlmException(ErrorKind::Unknown, 'A part of the speech has no data');
    }
}
