<?php

declare(strict_types=1);

namespace Mercurius\Llm\Test\Unit;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\ModelCatalog\ModelInfo;
use Mercurius\Llm\ModelCatalog\OpenRouterCatalog;
use Mercurius\Llm\OpenRouter\SpeechClient;
use Mercurius\Llm\OpenRouter\TranscriptionClient;
use Mercurius\Llm\SpeechRequest;
use Mercurius\Llm\Test\Support\FakeHttp;

/**
 * spec: packages/llm/BRIEF.md#речь
 */
final class SpeechClientTest extends AsyncTestCase
{
    /** the card of HeyGen Voice Turbo as OpenRouter gives it: ten voices, raw PCM only */
    private const HEYGEN = ['id' => 'heygen/heygen-voice-1-turbo', 'output_modalities' => [['type' => 'speech', 'supported_parameters' => [
        'voice' => ['type' => 'enum', 'values' => ['nadine', 'tabitha', 'bram']],
        'response_format' => ['type' => 'enum', 'values' => ['pcm']],
    ]]]];

    public function testAVariantIsFittedByTheCardOfItsModelAndRawPcmBecomesWav(): void
    {
        $pcm = \str_repeat("\x01\x00", 441);
        $http = (new FakeHttp())
            ->respond(200, \json_encode(self::HEYGEN, \JSON_THROW_ON_ERROR))
            ->respond(200, $pcm, ['content-type' => 'audio/pcm;rate=44100;channels=1', 'x-generation-id' => 'gen-tts-1']);

        $result = (new SpeechClient($http->client(), 'sk-or', appName: 'Mercurius'))
            ->generate(new SpeechRequest('heygen/heygen-voice-1-turbo:free', 'Привет', 'robot'));

        self::assertSame('https://openrouter.ai/api/v1/audio/speech/models/heygen/heygen-voice-1-turbo', (string) $http->requests[0]->getUri(), 'the variant :free has the card of its model');
        self::assertSame('https://openrouter.ai/api/v1/audio/speech', (string) $http->requests[1]->getUri());
        self::assertSame(['model' => 'heygen/heygen-voice-1-turbo:free', 'input' => 'Привет', 'voice' => 'nadine', 'response_format' => 'pcm'], \json_decode($http->bodies[1], true), 'a voice the model has not — its first one; the only format it gives');
        self::assertSame(['audio/wav', 'nadine', 'gen-tts-1'], [$result->mime, $result->voice, $result->generationId]);
        self::assertSame('RIFF', \substr($result->bytes, 0, 4));
        self::assertSame(44 + 882, \strlen($result->bytes));
        self::assertSame([1 => 44100], \unpack('V', \substr($result->bytes, 24, 4)), 'the rate of the content type');
    }

    public function testACompressedFormatIsTakenFirstAndANamedVoiceKept(): void
    {
        $parameters = ['voice' => ['type' => 'enum', 'values' => ['george', 'sarah']], 'response_format' => ['type' => 'enum', 'values' => ['pcm', 'mp3']]];

        $payload = SpeechClient::payload(new SpeechRequest('elevenlabs/eleven-v3', 'Hi', 'sarah', 'cheerful'), $parameters);

        self::assertSame(['model' => 'elevenlabs/eleven-v3', 'input' => 'Hi', 'voice' => 'sarah', 'response_format' => 'mp3', 'instructions' => 'cheerful'], $payload);
        self::assertSame(['model' => 'x/new', 'input' => 'Hi', 'voice' => 'any'], SpeechClient::payload(new SpeechRequest('x/new', 'Hi', 'any'), []), 'an unknown model goes as asked');
        self::assertSame(['MP3', 'audio/mpeg'], SpeechClient::audio('MP3', 'audio/mpeg', 'mp3'));
    }

    public function testAnAnswerWithoutAudioIsAnError(): void
    {
        $this->expectException(LlmException::class);
        SpeechClient::audio('{"error":1}', 'application/json', 'mp3');
    }

    public function testSpeechIsHeardFromBase64InJsonWithItsCost(): void
    {
        $http = (new FakeHttp())->respond(200, '{"text":" Купи молока. ","usage":{"seconds":2.5,"input_tokens":10,"output_tokens":4,"cost":0.0003}}');

        $heard = (new TranscriptionClient($http->client(), 'sk-or'))->transcribe('openai/whisper-1', 'OGG', 'voice-1.oga');

        self::assertSame('https://openrouter.ai/api/v1/audio/transcriptions', (string) $http->requests[0]->getUri());
        self::assertSame(['model' => 'openai/whisper-1', 'input_audio' => ['data' => \base64_encode('OGG'), 'format' => 'ogg']], \json_decode($http->bodies[0], true));
        self::assertSame(['Купи молока.', 0.0003, 2.5, 10], [$heard->text, $heard->usage->costUsd, $heard->seconds, $heard->usage->inputTokens]);
    }

    public function testTheCatalogOfEveryOutputTellsWhatAModelMakes(): void
    {
        $http = (new FakeHttp())->respond(200, '{"data":[{"id":"heygen/heygen-voice-1-turbo:free","name":"HeyGen","architecture":{"input_modalities":["text"],"output_modalities":["speech"]}},{"id":"a/chat","architecture":{"output_modalities":["text"]}}]}');

        $models = (new OpenRouterCatalog($http->client()))->fetch(everyOutput: true);

        self::assertSame('https://openrouter.ai/api/v1/models?output_modalities=all', (string) $http->requests[0]->getUri());
        self::assertSame([false, true, true], [$models[0]->writesText(), $models[0]->outputs('speech'), $models[1]->writesText()]);
        self::assertTrue((new ModelInfo('x', 'x', null, null, null))->writesText(), 'a catalog that does not say means text');
    }
}
