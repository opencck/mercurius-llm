<?php

declare(strict_types=1);

namespace Mercurius\Llm\Test\Unit;

use Mercurius\Llm\Provider\MediaApis;
use PHPUnit\Framework\TestCase;

/** spec: packages/llm/BRIEF.md#медиа-совместимых-провайдеров */
final class MediaApisTest extends TestCase
{
    public function testWhichProviderGivesWhichKind(): void
    {
        self::assertTrue(MediaApis::supports('groq', MediaApis::TRANSCRIPTION));
        self::assertTrue(MediaApis::supports('groq', MediaApis::SPEECH));
        self::assertFalse(MediaApis::supports('groq', MediaApis::IMAGE), 'Groq draws nothing');
        self::assertFalse(MediaApis::supports('nope', MediaApis::IMAGE));
        self::assertSame(['openai', 'xai', 'deepinfra', 'zai', 'nebius', 'nvidia'], MediaApis::providers(MediaApis::IMAGE));
        self::assertFalse(MediaApis::supports('gemini', MediaApis::IMAGE), 'its image models are not the ones of images/generations: not until checked live');
        self::assertSame(['groq', 'openai', 'deepinfra', 'zai'], MediaApis::providers(MediaApis::TRANSCRIPTION));
        self::assertSame(['groq', 'openai'], MediaApis::providers(MediaApis::SPEECH));
    }

    public function testTheAddressIsThePresetsOrItsOwnOrTheOwners(): void
    {
        self::assertSame('https://api.groq.com/openai/v1', MediaApis::address('groq'));
        self::assertSame('https://api.openai.com/v1', MediaApis::address('openai'));
        self::assertSame('https://api.x.ai/v1', MediaApis::address('xai'));
        self::assertSame('https://open.bigmodel.cn/api/paas/v4', MediaApis::address('zai', 'https://open.bigmodel.cn/api/paas/v4/'));
        self::assertNull(MediaApis::address('nope'));
    }

    public function testTheQuirksOfEachProvider(): void
    {
        self::assertSame(200, MediaApis::speechLimit('groq'));
        self::assertNull(MediaApis::speechLimit('openai'));
        self::assertSame('wav', MediaApis::speechFormat('groq'));
        self::assertSame('mp3', MediaApis::speechFormat('openai'));
        self::assertNull(MediaApis::imageFormat('zai', 'glm-image'), 'z.ai gives a link only');
        self::assertSame('b64_json', MediaApis::imageFormat('deepinfra', 'black-forest-labs/FLUX-1-schnell'));
        self::assertSame('b64_json', MediaApis::imageFormat('openai', 'dall-e-3'));
        self::assertNull(MediaApis::imageFormat('openai', 'gpt-image-2'), 'GPT Image refuses the field and always gives base64 (live, 2026-12-03)');
        self::assertSame('autumn', MediaApis::voice('groq', 'canopylabs/orpheus-v1-english'), 'Orpheus refuses a request without a voice');
        self::assertSame('noura', MediaApis::voice('groq', 'canopylabs/orpheus-arabic-saudi'));
        self::assertSame('alloy', MediaApis::voice('openai', 'gpt-4o-mini-tts'));
        self::assertNull(MediaApis::voice('nope', 'x'));
    }
}
