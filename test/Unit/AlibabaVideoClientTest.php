<?php

declare(strict_types=1);

namespace Mercurius\Llm\Test\Unit;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\Alibaba\VideoClient;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\MediaPart;
use Mercurius\Llm\Test\Support\FakeHttp;
use Mercurius\Llm\VideoRequest;

/**
 * spec: packages/llm/BRIEF.md#видео
 */
final class AlibabaVideoClientTest extends AsyncTestCase
{
    private const BASE = 'https://ws-abcdefgh12.ap-southeast-1.maas.aliyuncs.com/compatible-mode/v1';

    public function testATaskIsAskedAboutUntilItEndsAndTheVideoIsTakenFromItsLink(): void
    {
        $http = (new FakeHttp())
            ->respond(200, '{"output":{"task_status":"PENDING","task_id":"t-1"},"request_id":"r1"}')
            ->respond(200, '{"output":{"task_status":"RUNNING","task_id":"t-1"}}')
            ->respond(200, '{"output":{"task_status":"SUCCEEDED","task_id":"t-1","video_url":"https://dashscope-result-sgp.oss-ap-southeast-1.aliyuncs.com/v.mp4?Expires=1"},'
                . '"usage":{"output_video_duration":5,"SR":480,"ratio":"16:9"}}')
            ->respond(200, 'MP4DATA', ['content-type' => 'video/mp4']);
        $request = new VideoRequest('wan3.0-video', 'кот гуляет по крыше', 5, '16:9', '480p', MediaPart::image('image/png', 'PNG'), true);

        $result = (new VideoClient($http->client(), 'sk-ali', self::BASE, '3.0', pollEvery: 0))->generate($request);

        $submit = $http->requests[0];
        self::assertSame('https://ws-abcdefgh12.ap-southeast-1.maas.aliyuncs.com/api/v1/services/aigc/video-generation/video-synthesis', (string) $submit->getUri());
        self::assertSame('enable', $submit->getHeader('x-dashscope-async'));
        self::assertSame('Bearer sk-ali', $submit->getHeader('authorization'));
        $body = VideoClient::body($request);
        self::assertJsonStringEqualsJsonString(\json_encode($body, \JSON_THROW_ON_ERROR), $http->bodies[0]);
        self::assertEquals(['resolution' => '480P', 'ratio' => '16:9', 'duration' => 5, 'audio' => true, 'watermark' => false], $body['parameters']);
        self::assertStringContainsString('"media":[{"type":"first_frame","url":"data:image/png;base64,', $http->bodies[0]);
        self::assertSame('https://ws-abcdefgh12.ap-southeast-1.maas.aliyuncs.com/api/v1/tasks/t-1', (string) $http->requests[1]->getUri());
        self::assertNull($http->requests[3]->getHeader('authorization'), 'the key does not go to the link of the file');
        self::assertSame(['MP4DATA', 5, '480p', '16:9'], [$result->bytes, $result->duration, $result->resolution, $result->aspectRatio]);
    }

    public function testAWan2ModelGetsNoSoundAndItsOwnLimits(): void
    {
        $body = VideoClient::body(new VideoRequest('wan2.7-t2v', 'дождь', 40, '2:1', '480p', null, true));

        self::assertSame(['watermark' => false, 'resolution' => '720P', 'ratio' => '16:9', 'duration' => 15], $body['parameters']);
        self::assertArrayNotHasKey('media', $body['input']);
    }

    public function testAQuotaThatEndedIsAMatterOfMoneyAndAFailedTaskSaysWhy(): void
    {
        $quota = (new FakeHttp())->respond(403, '{"code":"AllocationQuota.FreeTierOnly","message":"The free tier of the model has been exhausted.","request_id":"r"}');
        try {
            (new VideoClient($quota->client(), 'sk-ali', self::BASE, pollEvery: 0))->generate(new VideoRequest('wan3.0-video', 'x'));
            self::fail('refused');
        } catch (LlmException $e) {
            self::assertSame(ErrorKind::InsufficientCredits, $e->kind);
            self::assertStringContainsString('free tier', $e->getMessage());
        }

        $failed = (new FakeHttp())
            ->respond(200, '{"output":{"task_status":"PENDING","task_id":"t-2"}}')
            ->respond(200, '{"output":{"task_status":"FAILED","task_id":"t-2","code":"DataInspectionFailed","message":"blocked"}}');
        try {
            (new VideoClient($failed->client(), 'sk-ali', self::BASE, pollEvery: 0))->generate(new VideoRequest('wan3.0-video', 'x'));
            self::fail('failed');
        } catch (LlmException $e) {
            self::assertSame(ErrorKind::ContentFilter, $e->kind);
        }
    }

    /**
     * spec: packages/llm/BRIEF.md#видео — a made video is not lost on a broken download: the link lives a day, it is
     * taken again; with a folder the file goes to the disk, not into memory
     */
    public function testABrokenDownloadIsTakenAgainIntoAFile(): void
    {
        $broken = (static function (): \Generator {
            yield 'MP4';
            throw new \Amp\ByteStream\StreamException('the connection was reset');
        })();
        $http = (new FakeHttp())
            ->respond(200, '{"output":{"task_status":"SUCCEEDED","task_id":"t-4","video_url":"https://x.oss-ap-southeast-1.aliyuncs.com/v.mp4"}}')
            ->respond(200, $broken)
            ->fail(new \Amp\Http\Client\SocketException('closed'))
            ->respond(200, ['MP4', 'DATA']);
        $dir = \sys_get_temp_dir() . '/alibaba-' . \bin2hex(\random_bytes(4));
        \mkdir($dir);

        $result = (new VideoClient($http->client(), 'sk-ali', self::BASE, pollEvery: 0, downloadDir: $dir))->generate(new VideoRequest('wan3.0-video', 'x'));

        self::assertSame('', $result->bytes);
        self::assertNotNull($result->file);
        self::assertSame(\realpath($dir), \realpath(\dirname($result->file)));
        self::assertSame('MP4DATA', \file_get_contents($result->file));
        $left = \glob($dir . '/*');
        self::assertCount(1, $left === false ? [] : $left, 'the broken tries leave no files');
        \unlink($result->file);
        \rmdir($dir);
    }

    public function testADownloadBrokenEveryTimeIsANetworkError(): void
    {
        $http = (new FakeHttp())
            ->respond(200, '{"output":{"task_status":"SUCCEEDED","task_id":"t-5","video_url":"https://x.oss-ap-southeast-1.aliyuncs.com/v.mp4"}}')
            ->fail(new \Amp\Http\Client\SocketException('closed'))
            ->fail(new \Amp\Http\Client\SocketException('closed'))
            ->fail(new \Amp\Http\Client\SocketException('closed'));

        try {
            (new VideoClient($http->client(), 'sk-ali', self::BASE, pollEvery: 0))->generate(new VideoRequest('wan3.0-video', 'x'));
            self::fail('downloaded');
        } catch (LlmException $e) {
            self::assertSame(ErrorKind::Network, $e->kind);
            self::assertCount(4, $http->requests, 'three tries of the link');
        }
    }

    public function testALinkOutsideAlibabaIsNotFollowedAndAnAddressOutsideIsRefused(): void
    {
        $http = (new FakeHttp())
            ->respond(200, '{"output":{"task_status":"SUCCEEDED","task_id":"t-3","video_url":"https://evil.example/aliyuncs.com/v.mp4"}}');
        try {
            (new VideoClient($http->client(), 'sk-ali', self::BASE, pollEvery: 0))->generate(new VideoRequest('wan3.0-video', 'x'));
            self::fail('a link outside');
        } catch (LlmException) {
            self::assertCount(1, $http->requests);
        }

        $this->expectException(\InvalidArgumentException::class);
        new VideoClient((new FakeHttp())->client(), 'sk-ali', 'https://evil.example/v1');
    }
}
