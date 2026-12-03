<?php

declare(strict_types=1);

namespace Mercurius\Llm\Test\Unit;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ImageRequest;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\OpenAI\AudioClient;
use Mercurius\Llm\OpenAI\ImagesClient;
use Mercurius\Llm\SpeechRequest;
use Mercurius\Llm\Test\Support\FakeHttp;

/** spec: packages/llm/BRIEF.md#медиа-совместимых-провайдеров */
final class OpenAIMediaTest extends AsyncTestCase
{
    private const BASE = 'https://api.groq.com/openai/v1';

    private static function wav(string $data, int $rate = 24000): string
    {
        return 'RIFF' . \pack('V', 36 + \strlen($data)) . 'WAVE' . 'fmt ' . \pack('VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16) . 'data' . \pack('V', \strlen($data)) . $data;
    }

    public function testSpeechPostsTheOpenAiForm(): void
    {
        $http = (new FakeHttp())->respond(200, 'MP3', ['content-type' => 'audio/mpeg']);

        $result = (new AudioClient($http->client(), 'gsk', 'https://api.openai.com/v1', 'openai'))
            ->speak(new SpeechRequest('gpt-4o-mini-tts', 'Hello', 'alloy', 'calm'), 'mp3');

        self::assertSame('https://api.openai.com/v1/audio/speech', (string) $http->requests[0]->getUri());
        self::assertSame('Bearer gsk', $http->requests[0]->getHeader('authorization'));
        self::assertSame(['model' => 'gpt-4o-mini-tts', 'input' => 'Hello', 'response_format' => 'mp3', 'voice' => 'alloy', 'instructions' => 'calm'], \json_decode($http->bodies[0], true));
        self::assertSame(['MP3', 'audio/mpeg', 'alloy'], [$result->bytes, $result->mime, $result->voice]);
    }

    public function testLongSpeechIsSplitAndTheWavJoined(): void
    {
        $sentence = \str_repeat('word ', 29) . 'end.'; // 149 characters
        $text = $sentence . ' ' . $sentence . ' ' . $sentence;
        $http = (new FakeHttp())
            ->respond(200, self::wav('AAAA'), ['content-type' => 'audio/wav'])
            ->respond(200, self::wav('BB'), ['content-type' => 'audio/wav'])
            ->respond(200, self::wav('CCCCCC'), ['content-type' => 'audio/wav']);

        $result = (new AudioClient($http->client(), 'gsk', self::BASE, 'groq'))
            ->speak(new SpeechRequest('canopylabs/orpheus-v1-english', $text, 'autumn'), 'wav', 200);

        self::assertCount(3, $http->requests, 'one request per part of at most 200 characters');
        self::assertSame(['model' => 'canopylabs/orpheus-v1-english', 'input' => $sentence, 'response_format' => 'wav', 'voice' => 'autumn'], \json_decode($http->bodies[1], true));
        self::assertSame('audio/wav', $result->mime);
        self::assertSame(self::wav('AAAABBCCCCCC'), $result->bytes, 'one header, the data one after another');
    }

    public function testSplitKeepsEveryCharacter(): void
    {
        $text = 'Short one. ' . \str_repeat('long', 70) . ' tail words here! Last?';
        $parts = AudioClient::split($text, 200);

        foreach ($parts as $part) {
            self::assertLessThanOrEqual(200, \mb_strlen($part));
            self::assertNotSame('', $part);
        }
        self::assertSame(\str_replace(' ', '', $text), \str_replace(' ', '', \implode('', $parts)));
        self::assertSame(['Привет.'], AudioClient::split('Привет.', 200));
    }

    public function testSeveralPartsOfAFormatThatIsNotWavAreAnError(): void
    {
        $http = (new FakeHttp())->respond(200, 'MP3', ['content-type' => 'audio/mpeg'])->respond(200, 'MP3', ['content-type' => 'audio/mpeg']);

        $this->expectException(LlmException::class);
        (new AudioClient($http->client(), 'k', self::BASE, 'groq'))->speak(new SpeechRequest('m', 'One. Two.', 'v'), 'mp3', 5);
    }

    public function testPicturesFromBase64AndFromALink(): void
    {
        $http = (new FakeHttp())->respond(200, \json_encode(['data' => [['b64_json' => \base64_encode('PNG1')]], 'usage' => ['input_tokens' => 12, 'output_tokens' => 4160]], \JSON_THROW_ON_ERROR));
        $result = (new ImagesClient($http->client(), 'xk', 'https://api.x.ai/v1', 'xai'))
            ->generate(new ImageRequest('grok-imagine-image', 'a cat', 1, '16:9'), 'b64_json');

        self::assertSame('https://api.x.ai/v1/images/generations', (string) $http->requests[0]->getUri());
        self::assertSame(['model' => 'grok-imagine-image', 'prompt' => 'a cat', 'n' => 1, 'response_format' => 'b64_json'], \json_decode($http->bodies[0], true));
        self::assertSame('PNG1', $result->images[0]->bytes);
        self::assertSame([12, 4160], [$result->usage->promptTokens(), $result->usage->outputTokens], 'the tokens of the answer count against the limits of a neighbour');

        $http = (new FakeHttp())->respond(200, \json_encode(['data' => [['url' => 'https://cdn.example/x.jpg']]], \JSON_THROW_ON_ERROR));
        $links = (new FakeHttp())->respond(200, 'JPEGDATA', ['content-type' => 'image/jpeg']);
        $result = (new ImagesClient($http->client(), 'zk', 'https://api.z.ai/api/paas/v4', 'zai', links: $links->client()))
            ->generate(new ImageRequest('glm-image', 'a dog'), null);

        self::assertSame(['model' => 'glm-image', 'prompt' => 'a dog', 'n' => 1], \json_decode($http->bodies[0], true), 'a provider of links takes no response_format');
        self::assertCount(1, $http->requests, 'the link is not fetched by the client of the API');
        self::assertSame('https://cdn.example/x.jpg', (string) $links->requests[0]->getUri(), 'but by the client of links (no redirects, no inner addresses)');
        self::assertNull($links->requests[0]->getHeader('authorization'), 'the key does not go to the host of the link');
        self::assertSame(['JPEGDATA', 'image/jpeg'], [$result->images[0]->bytes, $result->images[0]->mime]);
    }

    public function testALinkLargerThanTheLimitIsRefused(): void
    {
        $http = (new FakeHttp())->respond(200, \json_encode(['data' => [['url' => 'https://cdn.example/x.png']]], \JSON_THROW_ON_ERROR));
        $links = (new FakeHttp())->respond(200, \str_repeat('x', 2048), ['content-type' => 'image/png']);

        $this->expectException(LlmException::class);
        (new ImagesClient($http->client(), 'zk', 'https://api.z.ai/api/paas/v4', 'zai', 1024, $links->client()))->generate(new ImageRequest('glm-image', 'a dog'), null);
    }

    public function testNoPictureIsAnError(): void
    {
        $http = (new FakeHttp())->respond(200, '{"data":[]}');

        $this->expectException(LlmException::class);
        (new ImagesClient($http->client(), 'k', 'https://api.openai.com/v1', 'openai'))->generate(new ImageRequest('gpt-image-2', 'x'), 'b64_json');
    }
}
