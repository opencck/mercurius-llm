<?php

declare(strict_types=1);

namespace Mercurius\Llm\Nvidia;

use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Mercurius\Llm\ClientIdentity;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\OpenRouter\EventStream;
use Mercurius\Llm\OpenRouter\HttpTransport;

/**
 * What the clients of NVIDIA outside chat share: the two hosts of the cloud, the headers of the agent and the check of
 * a model that becomes a part of the address.
 *
 * spec: packages/llm/BRIEF.md#nvidia-nim
 *
 * @internal
 */
final class Api
{
    /** The host of chat and embeddings. */
    public const INTEGRATE = 'https://integrate.api.nvidia.com/v1';

    /** The host of the models that have an address of their own: pictures and reranking. */
    public const AI = 'https://ai.api.nvidia.com/v1';

    public const NAME = 'NVIDIA NIM';

    /**
     * ref: references/hermes-agent/agent/auxiliary_client.py@e96221fa:L936-L942 (build_nvidia_nim_headers) — the header
     *      of billing attribution, with the name of this agent
     */
    public static function transport(HttpClient $http, #[\SensitiveParameter] string $apiKey, string $base, string $version, float $inactivity, float $transfer, int $maxBytes): HttpTransport
    {
        if ($apiKey === '') {
            throw new \InvalidArgumentException('NVIDIA API key must not be empty');
        }

        return new HttpTransport($http, $apiKey, $base, ClientIdentity::PROJECT_NAME, ClientIdentity::PROJECT_URL, 10.0, $inactivity, $transfer, $maxBytes, [
            'X-BILLING-INVOKE-ORIGIN' => ClientIdentity::PROJECT_NAME,
            ...ClientIdentity::headers($version),
        ]);
    }

    /**
     * A model that goes into the address is `author/name` of plain characters: nothing of it can lead the request to
     * another path of the host.
     *
     * @throws LlmException
     */
    public static function path(string $model): string
    {
        if (\preg_match('~^[a-z0-9][a-z0-9_-]*(?:\.[a-z0-9_-]+)*/[a-z0-9][a-z0-9_-]*(?:\.[a-z0-9_-]+)*$~', $model) !== 1 || \strlen($model) > 128) {
            throw new LlmException(ErrorKind::BadRequest, self::NAME . ': a model is named as author/name');
        }

        return $model;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<array-key, mixed>
     * @throws LlmException
     */
    public static function post(HttpTransport $transport, string $path, array $payload, ?Cancellation $cancellation): array
    {
        try {
            return $transport->decodeJson($transport->send('POST', $path, $payload, 'application/json', $cancellation), $cancellation);
        } catch (LlmException $e) {
            throw EventStream::named(self::NAME, $e);
        }
    }
}
