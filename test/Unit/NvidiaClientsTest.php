<?php

declare(strict_types=1);

namespace Mercurius\Llm\Test\Unit;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\ImageRequest;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\Nvidia\ImagesClient;
use Mercurius\Llm\Nvidia\RetrievalClient;
use Mercurius\Llm\Provider\MediaApis;
use Mercurius\Llm\Test\Support\FakeHttp;

/** spec: packages/llm/BRIEF.md#nvidia-nim */
final class NvidiaClientsTest extends AsyncTestCase
{
    public function testAPictureGoesToTheAddressOfItsModelAndComesBackAsBytes(): void
    {
        $http = (new FakeHttp())->respond(200, \json_encode(['artifacts' => [['base64' => \base64_encode("\xFF\xD8\xFFJPEG"), 'finishReason' => 'SUCCESS', 'seed' => 7]]], \JSON_THROW_ON_ERROR));
        $result = (new ImagesClient($http->client(), 'nvapi-1', '2.0.1'))
            ->generate(new ImageRequest('black-forest-labs/flux-3-image-klein', 'a red apple', 1, '16:9'));

        $sent = $http->requests[0];
        self::assertSame('https://ai.api.nvidia.com/v1/genai/black-forest-labs/flux-3-image-klein', (string) $sent->getUri());
        self::assertSame('Bearer nvapi-1', $sent->getHeader('authorization'));
        self::assertSame('Mercurius/2.0.1', $sent->getHeader('user-agent'));
        self::assertSame('Mercurius', $sent->getHeader('x-billing-invoke-origin'));
        self::assertSame(['prompt' => 'a red apple', 'width' => 1344, 'height' => 768], \json_decode($http->bodies[0], true), 'the schema refuses every field it does not know');
        self::assertSame(["\xFF\xD8\xFFJPEG", 'image/jpeg'], [$result->images[0]->bytes, $result->images[0]->mime]);
        self::assertSame('black-forest-labs/flux-3-image-klein', $result->model);

        $http = (new FakeHttp())->respond(200, \json_encode(['artifacts' => [['base64' => \base64_encode("\x89PNG\r\n\x1A\n...")]]], \JSON_THROW_ON_ERROR));
        $result = (new ImagesClient($http->client(), 'nvapi-1', '2.0.1'))->generate(new ImageRequest('black-forest-labs/flux-3-image-klein', 'a red apple'));
        self::assertSame(['prompt' => 'a red apple'], \json_decode($http->bodies[0], true), 'no ratio: the size of the model');
        self::assertSame('image/png', $result->images[0]->mime);
    }

    public function testTheSizeOfAPictureIsTheNearestOfTheModel(): void
    {
        self::assertSame([1024, 1024], ImagesClient::size('1:1'));
        self::assertSame([768, 1344], ImagesClient::size('9:16'));
        self::assertSame([1280, 960], ImagesClient::size('4:3'), 'the exact ratio first');
        self::assertSame([1344, 896], ImagesClient::size('3:2'));
        self::assertSame([1344, 768], ImagesClient::size('21:9'), 'wider than the model draws: its widest');
        self::assertNull(ImagesClient::size('auto'));
        self::assertNull(ImagesClient::size(null));
    }

    public function testAModelThatIsNoPathOfTwoPartsIsRefusedBeforeTheNetwork(): void
    {
        foreach (['flux', '../v1/chat/completions', 'a/b/c', 'a/..', 'a/b?x=1', 'a/b#c', 'A/b c', 'a/%2e%2e'] as $model) {
            $http = new FakeHttp();
            try {
                (new ImagesClient($http->client(), 'nvapi-1', '2.0.1'))->generate(new ImageRequest($model, 'x'));
                self::fail('Expected an exception: ' . $model);
            } catch (LlmException $e) {
                self::assertSame(ErrorKind::BadRequest, $e->kind, $model);
            }
            self::assertSame([], $http->requests, $model);
        }
    }

    public function testAnAnswerWithoutAPictureAndAFilteredOneAreErrors(): void
    {
        $http = (new FakeHttp())->respond(200, '{"artifacts":[{"base64":"","finishReason":"CONTENT_FILTERED"}]}');
        try {
            (new ImagesClient($http->client(), 'nvapi-1', '2.0.1'))->generate(new ImageRequest('black-forest-labs/flux-3-image-klein', 'x'));
            self::fail('Expected an exception');
        } catch (LlmException $e) {
            self::assertSame(ErrorKind::ContentFilter, $e->kind);
        }

        $http = (new FakeHttp())->respond(422, '{"detail":[{"type":"extra_forbidden","loc":["body","seed"],"msg":"Extra inputs are not permitted"}]}');
        try {
            (new ImagesClient($http->client(), 'nvapi-1', '2.0.1'))->generate(new ImageRequest('black-forest-labs/flux-3-image-klein', 'x'));
            self::fail('Expected an exception');
        } catch (LlmException $e) {
            self::assertStringContainsString('Extra inputs are not permitted', $e->getMessage());
            self::assertStringNotContainsString('nvapi-1', $e->getMessage());
        }
    }

    public function testNvidiaDrawsThroughItsOwnForm(): void
    {
        self::assertTrue(MediaApis::supports('nvidia', MediaApis::IMAGE));
        self::assertFalse(MediaApis::supports('nvidia', MediaApis::SPEECH), 'its speech is gRPC only');
        self::assertFalse(MediaApis::supports('nvidia', MediaApis::TRANSCRIPTION));
        self::assertSame(MediaApis::FORM_NVIDIA, MediaApis::imageForm('nvidia'));
        self::assertSame(MediaApis::FORM_OPENAI, MediaApis::imageForm('xai'));
        self::assertSame(ImagesClient::BASE, MediaApis::address('nvidia'));
        self::assertSame(ImagesClient::BASE, MediaApis::address('nvidia', 'https://nim.example/v1'), 'the address of pictures is not the address of chat: never the owner\'s');
    }

    public function testEmbeddingsNameWhatTheTextIs(): void
    {
        $http = (new FakeHttp())->respond(200, '{"object":"list","data":[{"index":1,"embedding":[0.5,-0.25],"object":"embedding"},{"index":0,"embedding":[1,0],"object":"embedding"}],"model":"nvidia/nemotron-3.5-embed-1b","usage":{"prompt_tokens":9,"total_tokens":9}}');
        $result = (new RetrievalClient($http->client(), 'nvapi-1', '2.0.1'))->embed('nvidia/nemotron-3.5-embed-1b', ['first', 'second'], RetrievalClient::PASSAGE, 256);

        self::assertSame('https://integrate.api.nvidia.com/v1/embeddings', (string) $http->requests[0]->getUri());
        self::assertSame('Mercurius', $http->requests[0]->getHeader('x-billing-invoke-origin'));
        self::assertSame(
            ['model' => 'nvidia/nemotron-3.5-embed-1b', 'input' => ['first', 'second'], 'input_type' => 'passage', 'encoding_format' => 'float', 'dimensions' => 256],
            \json_decode($http->bodies[0], true),
        );
        self::assertSame([[1.0, 0.0], [0.5, -0.25]], $result->vectors, 'in the order of the texts, not of the answer');
        self::assertSame(9, $result->usage->promptTokens());

        $this->expectException(\InvalidArgumentException::class);
        (new RetrievalClient((new FakeHttp())->client(), 'nvapi-1', '2.0.1'))->embed('nvidia/nemotron-3.5-embed-1b', ['x'], 'document');
    }

    public function testEmbeddingsThatDoNotAnswerEveryTextAreAnError(): void
    {
        $http = (new FakeHttp())->respond(200, '{"data":[{"index":0,"embedding":[1,0]}]}');
        $this->expectException(LlmException::class);
        (new RetrievalClient($http->client(), 'nvapi-1', '2.0.1'))->embed('nvidia/nemotron-3.5-embed-1b', ['first', 'second'], RetrievalClient::QUERY);
    }

    public function testRerankingGoesToTheAddressOfItsModelAndGivesTheOrder(): void
    {
        $http = (new FakeHttp())->respond(200, '{"rankings":[{"index":2,"logit":4.5},{"index":0,"logit":-1.25},{"index":9,"logit":0}],"usage":{"prompt_tokens":40,"total_tokens":40}}');
        $result = (new RetrievalClient($http->client(), 'nvapi-1', '2.0.1'))->rerank('nvidia/nemotron-3.5-rerank-1b', 'capital of France', ['Berlin', 'Rome', 'Paris']);

        self::assertSame('https://ai.api.nvidia.com/v1/retrieval/nvidia/nemotron-3.5-rerank-1b/reranking', (string) $http->requests[0]->getUri());
        self::assertSame(
            ['model' => 'nvidia/nemotron-3.5-rerank-1b', 'query' => ['text' => 'capital of France'], 'passages' => [['text' => 'Berlin'], ['text' => 'Rome'], ['text' => 'Paris']]],
            \json_decode($http->bodies[0], true),
        );
        self::assertSame([[2, 4.5], [0, -1.25]], $result->order, 'an index outside the passages is dropped');
        self::assertSame(40, $result->usage->promptTokens());

        $http = new FakeHttp();
        try {
            (new RetrievalClient($http->client(), 'nvapi-1', '2.0.1'))->rerank('../../v1/chat/completions', 'q', ['a']);
            self::fail('Expected an exception');
        } catch (LlmException $e) {
            self::assertSame(ErrorKind::BadRequest, $e->kind);
        }
        self::assertSame([], $http->requests);
    }

    public function testTheLimitsOfOneRequestOfRetrievalHold(): void
    {
        $client = new RetrievalClient((new FakeHttp())->client(), 'nvapi-1', '2.0.1');
        foreach ([
            static fn (): object => $client->embed('m/x', [], RetrievalClient::QUERY),
            static fn (): object => $client->embed('m/x', \array_fill(0, RetrievalClient::MAX_TEXTS + 1, 'x'), RetrievalClient::QUERY),
            static fn (): object => $client->embed('m/x', [''], RetrievalClient::QUERY),
            static fn (): object => $client->embed('m/x', ['x'], RetrievalClient::QUERY, 0),
            static fn (): object => $client->rerank('m/x', '', ['a']),
            static fn (): object => $client->rerank('m/x', 'q', []),
            static fn (): object => $client->rerank('m/x', 'q', [\str_repeat('x', RetrievalClient::MAX_TEXT_BYTES + 1)]),
        ] as $n => $call) {
            $refused = false;
            try {
                $call();
            } catch (\InvalidArgumentException) {
                $refused = true;
            }
            self::assertTrue($refused, 'refused before the network: ' . $n);
        }
    }
}
