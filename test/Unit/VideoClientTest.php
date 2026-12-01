<?php

declare(strict_types=1);

namespace Mercurius\Llm\Test\Unit;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\MediaPart;
use Mercurius\Llm\OpenRouter\VideoClient;
use Mercurius\Llm\Test\Support\FakeHttp;
use Mercurius\Llm\VideoRequest;

/**
 * spec: packages/llm/BRIEF.md#видео
 */
final class VideoClientTest extends AsyncTestCase
{
    private const WAN_ENTRY = ['id' => 'alibaba/wan-3.0', 'supported_durations' => [2, 3, 4, 5, 6, 8, 10], 'supported_resolutions' => ['480p', '720p', '1080p'],
        'supported_aspect_ratios' => ['16:9', '1:1', '9:16'], 'supported_frame_images' => ['first_frame', 'last_frame'], 'generate_audio' => true, 'seed' => true];

    public function testAJobIsAskedAboutUntilItEndsAndTheFileIsTakenWithTheKey(): void
    {
        $http = (new FakeHttp())
            ->respond(200, \json_encode(['data' => [self::WAN_ENTRY]], \JSON_THROW_ON_ERROR))
            ->respond(202, '{"id":"gen-vid-1-abc","status":"pending","polling_url":"https://openrouter.ai/api/v1/videos/gen-vid-1-abc"}')
            ->respond(200, '{"id":"gen-vid-1-abc","status":"in_progress"}')
            ->respond(200, '{"id":"gen-vid-1-abc","status":"completed","usage":{"cost":0.5},"unsigned_urls":["https://evil.example/x.mp4"]}')
            ->respond(200, 'MP4DATA', ['content-type' => 'video/mp4']);
        $request = new VideoRequest('alibaba/wan-3.0', 'кот гуляет по крыше', 7, '4:3', '768p', MediaPart::image('image/png', 'PNG'), true);

        $result = (new VideoClient($http->client(), 'sk-or', appName: 'Mercurius', pollEvery: 0))->generate($request);

        self::assertSame('https://openrouter.ai/api/v1/videos/models', (string) $http->requests[0]->getUri());
        self::assertSame('https://openrouter.ai/api/v1/videos', (string) $http->requests[1]->getUri());
        $payload = VideoClient::payload($request, self::WAN_ENTRY);
        self::assertJsonStringEqualsJsonString(\json_encode($payload, \JSON_THROW_ON_ERROR), $http->bodies[1]);
        self::assertSame(6, $payload['duration'], 'the nearest duration the model takes');
        self::assertSame('720p', $payload['resolution'], 'the nearest height');
        self::assertSame('1:1', $payload['aspect_ratio'], 'the nearest ratio');
        self::assertTrue($payload['generate_audio']);
        self::assertStringContainsString('"frame_type":"first_frame"', $http->bodies[1]);
        self::assertStringContainsString('"url":"data:image/png;base64,', $http->bodies[1]);
        self::assertSame('https://openrouter.ai/api/v1/videos/gen-vid-1-abc/content', (string) $http->requests[4]->getUri(), 'the file comes from OpenRouter, not from a link of the answer');
        self::assertSame('Bearer sk-or', $http->requests[4]->getHeader('authorization'));
        self::assertSame(['MP4DATA', 'video/mp4', 0.5, 6, '720p'], [$result->bytes, $result->mime, $result->costUsd, $result->duration, $result->resolution]);
    }

    public function testWhatTheModelDoesNotTakeIsNotSent(): void
    {
        $entry = ['supported_durations' => [5, 10], 'supported_frame_images' => null, 'generate_audio' => false];
        $payload = VideoClient::payload(new VideoRequest('minimax/hailuo-3', 'дождь', 7, null, null, MediaPart::image('image/png', 'P'), true), $entry);

        self::assertSame(['model' => 'minimax/hailuo-3', 'prompt' => 'дождь', 'duration' => 5], $payload);
        self::assertSame(['model' => 'x/new', 'prompt' => 'дождь', 'duration' => 7], VideoClient::payload(new VideoRequest('x/new', 'дождь', 7), []), 'an unknown model goes as asked');
    }

    public function testAFailedJobAndAJobWithoutAVideoAreErrors(): void
    {
        $failed = (new FakeHttp())
            ->respond(200, '{"data":[]}')
            ->respond(200, '{"id":"j1","status":"failed","error":"content policy"}');
        try {
            (new VideoClient($failed->client(), 'sk-or', pollEvery: 0))->generate(new VideoRequest('m/v', 'x'));
            self::fail('a failed job');
        } catch (LlmException $e) {
            self::assertStringContainsString('content policy', $e->getMessage());
        }

        $html = (new FakeHttp())
            ->respond(200, '{"data":[]}')
            ->respond(200, '{"id":"j2","status":"completed"}')
            ->respond(200, '<html>', ['content-type' => 'text/html']);
        try {
            (new VideoClient($html->client(), 'sk-or', pollEvery: 0))->generate(new VideoRequest('m/v', 'x'));
            self::fail('not a video');
        } catch (LlmException $e) {
            self::assertSame(ErrorKind::Unknown, $e->kind);
        }

        $slow = (new FakeHttp())
            ->respond(200, '{"data":[]}')
            ->respond(200, '{"id":"j3","status":"pending"}');
        try {
            (new VideoClient($slow->client(), 'sk-or', pollEvery: 0, deadline: 0.0))->generate(new VideoRequest('m/v', 'x'));
            self::fail('too long');
        } catch (LlmException $e) {
            self::assertSame(ErrorKind::Timeout, $e->kind);
        }
    }

    public function testARefusedJobKeepsTheWordsOfOpenRouter(): void
    {
        $http = (new FakeHttp())
            ->respond(200, '{"data":[]}')
            ->respond(402, '{"error":{"code":402,"message":"Insufficient credits"}}');
        try {
            (new VideoClient($http->client(), 'sk-or', pollEvery: 0))->generate(new VideoRequest('m/v', 'x'));
            self::fail('refused');
        } catch (LlmException $e) {
            self::assertSame(ErrorKind::InsufficientCredits, $e->kind);
        }
    }
}
