<?php

declare(strict_types=1);

namespace Mercurius\Llm\Provider;

use Mercurius\Llm\Compatible\Presets;

/**
 * Which providers give transcription, speech and pictures in the form of the OpenAI API, and where: the address of
 * their text models, or their own for those outside the presets. What each one takes differently stands here too.
 *
 * spec: packages/llm/BRIEF.md#медиа-совместимых-провайдеров
 *
 * ref: references/hermes-agent/tools/transcription_cloud.py@e96221fa:L98-L124 (_transcribe_groq) — Groq Whisper through
 *      the OpenAI form at its own address
 */
final class MediaApis
{
    public const TRANSCRIPTION = 'transcription';
    public const SPEECH = 'speech';
    public const IMAGE = 'image';

    /** provider => the kinds it gives (documentation of the providers, 2026-12-03) */
    private const KINDS = [
        'groq' => [self::TRANSCRIPTION, self::SPEECH],
        'openai' => [self::TRANSCRIPTION, self::SPEECH, self::IMAGE],
        'xai' => [self::IMAGE],
        'deepinfra' => [self::TRANSCRIPTION, self::IMAGE],
        'zai' => [self::TRANSCRIPTION, self::IMAGE],
        'nebius' => [self::IMAGE],
        // spec: packages/llm/BRIEF.md#nvidia-nim — pictures by a form of its own; its speech is gRPC only
        'nvidia' => [self::IMAGE],
    ];

    public const FORM_OPENAI = 'openai';
    public const FORM_NVIDIA = 'nvidia';

    /** The addresses that are not the address of the text models and that no setting of the owner replaces. */
    private const FIXED = [
        'nvidia' => \Mercurius\Llm\Nvidia\ImagesClient::BASE,
    ];

    /** The addresses of the providers that are not compatible presets. */
    private const OWN = [
        'openai' => 'https://api.openai.com/v1',
        'xai' => 'https://api.x.ai/v1',
    ];

    /** Characters of one request of speech: Groq Orpheus takes 200. */
    private const SPEECH_LIMIT = ['groq' => 200];

    /** The format of speech a provider gives: Groq Orpheus only WAV. */
    private const SPEECH_FORMAT = ['groq' => 'wav'];

    /** Providers that give a picture only by a link: no response_format is sent. */
    private const IMAGE_LINK_ONLY = ['zai'];

    public static function supports(string $provider, string $kind): bool
    {
        return \in_array($kind, self::KINDS[$provider] ?? [], true);
    }

    /** @return list<string> the providers that give the kind, in the order of the table */
    public static function providers(string $kind): array
    {
        return \array_keys(\array_filter(self::KINDS, static fn (array $kinds): bool => \in_array($kind, $kinds, true)));
    }

    /** The base of the API without a trailing slash; the owner's address of the provider comes first; null — unknown. */
    public static function address(string $provider, ?string $baseUrl = null): ?string
    {
        if (!isset(self::KINDS[$provider])) {
            return null;
        }
        if (isset(self::FIXED[$provider])) {
            return self::FIXED[$provider];
        }
        if ($baseUrl !== null && \trim($baseUrl) !== '') {
            return \rtrim(\trim($baseUrl), '/');
        }

        return self::OWN[$provider] ?? Presets::of($provider)?->urls[0];
    }

    /** The form of the request of pictures: the images API of OpenAI, or NVIDIA's address of a model. */
    public static function imageForm(string $provider): string
    {
        return $provider === 'nvidia' ? self::FORM_NVIDIA : self::FORM_OPENAI;
    }

    public static function speechLimit(string $provider): ?int
    {
        return self::SPEECH_LIMIT[$provider] ?? null;
    }

    public static function speechFormat(string $provider): string
    {
        return self::SPEECH_FORMAT[$provider] ?? 'mp3';
    }

    /**
     * The voice when none is named: Groq Orpheus refuses a request without one (its voices differ by language), OpenAI
     * takes alloy. Null — the model's own default.
     */
    public static function voice(string $provider, string $model): ?string
    {
        return match ($provider) {
            'groq' => \str_contains($model, 'arabic') ? 'noura' : 'autumn',
            'openai' => 'alloy',
            default => null,
        };
    }

    /**
     * The response_format of pictures to ask for; null — no such field: the provider gives a link (z.ai), or the model
     * refuses it and always gives base64 (GPT Image of OpenAI: «Unknown parameter: 'response_format'», live 2026-12-03).
     */
    public static function imageFormat(string $provider, string $model): ?string
    {
        if (\in_array($provider, self::IMAGE_LINK_ONLY, true) || ($provider === 'openai' && \str_starts_with($model, 'gpt-image'))) {
            return null;
        }

        return 'b64_json';
    }
}
