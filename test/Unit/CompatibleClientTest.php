<?php

declare(strict_types=1);

namespace Mercurius\Llm\Test\Unit;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\Compatible\CompatibleClient;
use Mercurius\Llm\Compatible\Presets;
use Mercurius\Llm\Effort;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\Message;
use Mercurius\Llm\ModelCatalog\CompatibleCatalog;
use Mercurius\Llm\ModelCatalog\ModelInfo;
use Mercurius\Llm\Provider\Billing;
use Mercurius\Llm\Provider\Providers;
use Mercurius\Llm\MessageRole;
use Mercurius\Llm\Test\Support\FakeHttp;
use Mercurius\Llm\ToolCall;

final class CompatibleClientTest extends AsyncTestCase
{
    /** @return array<array-key, mixed> */
    private static function arrayAt(mixed $data, string|int ...$path): array
    {
        foreach ($path as $key) {
            self::assertIsArray($data);
            self::assertArrayHasKey($key, $data);
            /** @var mixed $data */
            $data = $data[$key];
        }
        self::assertIsArray($data);

        return $data;
    }

    private const OK_BODY = '{"id":"c1","model":"m","choices":[{"index":0,"finish_reason":"stop",'
        . '"message":{"role":"assistant","content":"Hello","reasoning_content":"thought"}}],'
        . '"usage":{"prompt_tokens":32,"completion_tokens":20,"prompt_tokens_details":{"cached_tokens":4},'
        . '"completion_tokens_details":{"reasoning_tokens":12}}}';

    private static function preset(string $name): \Mercurius\Llm\Compatible\Preset
    {
        $preset = Presets::of($name);
        self::assertNotNull($preset, $name);

        return $preset;
    }

    /**
     * @param list<Message> $messages
     * @return array<array-key, mixed>
     */
    private static function payload(string $preset, string $model, ?string $effort, array $messages = [], ?int $maxTokens = 1024, ?float $temperature = null): array
    {
        $http = (new FakeHttp())->respond(200, self::OK_BODY);
        (new CompatibleClient($http->client(), self::preset($preset), 'k-1', '2.0.1'))
            ->complete(new ChatRequest($model, $messages === [] ? [Message::user('Hi')] : $messages, maxTokens: $maxTokens, temperature: $temperature, reasoningEffort: $effort));

        return $http->lastPayload();
    }

    public function testTheAgentNamesItselfAndTheKeyGoesToTheAddressOfThePreset(): void
    {
        $http = (new FakeHttp())->respond(200, self::OK_BODY);
        $response = (new CompatibleClient($http->client(), self::preset('groq'), 'gsk-1', '2.0.1'))
            ->complete(new ChatRequest('qwen/qwen3.8-27b', [Message::user('Hi')]));

        $sent = $http->requests[0];
        self::assertSame('https://api.groq.com/openai/v1/chat/completions', (string) $sent->getUri());
        self::assertSame('Bearer gsk-1', $sent->getHeader('authorization'));
        self::assertSame('Mercurius/2.0.1', $sent->getHeader('user-agent'));
        self::assertSame('https://mercurius.opencck.org', $sent->getHeader('http-referer'));
        self::assertSame('Mercurius', $sent->getHeader('x-title'));
        self::assertSame('Hello', $response->text);
        self::assertSame('thought', $response->reasoning);
        self::assertSame(28, $response->usage->inputTokens);
        self::assertSame(4, $response->usage->cacheReadTokens);
        self::assertSame(12, $response->usage->reasoningTokens);
        self::assertNull($response->usage->costUsd, 'the API reports no cost: the catalog estimates it');
    }

    public function testAnAddressOutsideThePresetIsRefused(): void
    {
        $alibaba = self::preset('alibaba');
        self::assertSame('https://dashscope-intl.aliyuncs.com/compatible-mode/v1', $alibaba->address());
        self::assertSame('https://ws-tpryc0rvixa9kj9v.ap-southeast-1.maas.aliyuncs.com/compatible-mode/v1', $alibaba->address('https://ws-tpryc0rvixa9kj9v.ap-southeast-1.maas.aliyuncs.com/compatible-mode/v1/'));
        foreach ([
            'http://ws-tpryc0rvixa9kj9v.ap-southeast-1.maas.aliyuncs.com/compatible-mode/v1',
            'https://ws-tpryc0rvixa9kj9v.ap-southeast-1.maas.aliyuncs.com.evil.test/v1',
            'https://user@ws-tpryc0rvixa9kj9v.ap-southeast-1.maas.aliyuncs.com/v1',
            'https://ws-a.ap-southeast-1.maas.aliyuncs.com:8443/v1',
            'https://example.com/v1',
        ] as $address) {
            $refused = false;
            try {
                $alibaba->address($address);
            } catch (\InvalidArgumentException) {
                $refused = true;
            }
            self::assertTrue($refused, 'accepted ' . $address);
        }
        $this->expectException(\InvalidArgumentException::class);
        self::preset('groq')->address('https://api.groq.com.evil.test/openai/v1');
    }

    public function testAnEmptyKeyIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CompatibleClient((new FakeHttp())->client(), self::preset('groq'), '  ', '1');
    }

    public function testGroqSendsTheDefaultEffortOnlyAndNoReasoningBack(): void
    {
        $history = [
            Message::user('Hi'),
            new Message(MessageRole::Assistant, '', [new ToolCall('c1', 'f', '{}')], reasoning: 'why'),
            Message::toolResult('c1', 'ok'),
        ];
        $body = self::payload('groq', 'qwen/qwen3.8-27b', 'high', $history, temperature: 0.4);
        self::assertSame('default', $body['reasoning_effort']);
        self::assertSame('high', self::payload('groq', 'openai/gpt-oss-120b', 'max')['reasoning_effort'], 'GPT-OSS takes low, medium and high');
        self::assertSame(0.4, $body['temperature']);
        self::assertSame(1024, $body['max_tokens']);
        self::assertArrayNotHasKey('reasoning_content', self::arrayAt($body, 'messages', 1), 'the strict schema of Groq refuses it');
        self::assertArrayNotHasKey('reasoning_effort', self::payload('groq', 'openai/gpt-oss-120b', 'none'));
    }

    public function testDeepSeekSetsThinkingEveryTimeAndWantsTheReasoningBack(): void
    {
        $history = [
            Message::user('Hi'),
            new Message(MessageRole::Assistant, '', [new ToolCall('c1', 'f', '{}')]),
            Message::toolResult('c1', 'ok'),
        ];
        $body = self::payload('deepseek', 'deepseek-v4-pro', 'xhigh', $history);
        self::assertSame(['type' => 'enabled'], $body['thinking']);
        self::assertSame('max', $body['reasoning_effort']);
        self::assertSame(' ', self::arrayAt($body, 'messages', 1)['reasoning_content'], 'a turn of another provider gets a space');
        self::assertSame(16_000, $body['max_tokens'], 'the thinking is billed against the ceiling');

        self::assertSame(['type' => 'enabled'], self::payload('deepseek', 'deepseek-v4-flash', null)['thinking']);
        $off = self::payload('deepseek', 'deepseek-v4-flash', 'none');
        self::assertSame(['type' => 'disabled'], $off['thinking']);
        self::assertSame(1024, $off['max_tokens']);
        self::assertArrayNotHasKey('thinking', self::payload('deepseek', 'deepseek-v3.2', 'high'), 'V3 is left alone');
    }

    public function testZaiTranslatesTheEffortByTheFamily(): void
    {
        $glm53 = self::payload('zai', 'glm-5.3', 'medium');
        self::assertSame(['type' => 'enabled', 'clear_thinking' => false], $glm53['thinking']);
        self::assertSame('medium', $glm53['reasoning_effort']);

        $glm52 = self::payload('zai', 'glm-5.2', 'low');
        self::assertSame('high', $glm52['reasoning_effort'], 'GLM-5.2 has high and max: below the floor goes to the floor');

        $off53 = self::payload('zai', 'glm-5.3-flash', 'none');
        self::assertSame(['type' => 'enabled', 'clear_thinking' => false], $off53['thinking'], 'GLM-5.3 cannot stop thinking');
        self::assertSame('low', $off53['reasoning_effort']);

        $off47 = self::payload('zai', 'glm-4.7-flash', 'none');
        self::assertSame(['type' => 'disabled'], $off47['thinking']);
        self::assertArrayNotHasKey('reasoning_effort', $off47);
        self::assertArrayNotHasKey('thinking', self::payload('zai', 'glm-4-plus', 'high'), 'before 4.5 there is no thinking');
        self::assertArrayNotHasKey('thinking', self::payload('zai', 'glm-4.7', null), 'an unset effort leaves the default of the server');

        $http = (new FakeHttp())->respond(200, self::OK_BODY);
        (new CompatibleClient($http->client(), self::preset('zai-coding-plan'), 'k', '1'))->complete(new ChatRequest('glm-5.3', [Message::user('Hi')]));
        self::assertSame('https://api.z.ai/api/coding/paas/v4/chat/completions', (string) $http->requests[0]->getUri());
    }

    public function testAlibabaAsksToKeepTheReasoningAndRaisesTheCeiling(): void
    {
        $qwen = self::payload('alibaba', 'qwen3.8-max-0902', 'high', maxTokens: 20);
        self::assertTrue($qwen['preserve_thinking']);
        self::assertSame(16_000, $qwen['max_tokens'], 'live: a ceiling of 20 went to the reasoning entirely');
        self::assertFalse(self::payload('alibaba', 'glm-5.3-prime', null)['clear_thinking']);
        $deepseek = self::payload('alibaba', 'deepseek-v4.1-flash', null);
        self::assertArrayNotHasKey('preserve_thinking', $deepseek);
        self::assertArrayNotHasKey('reasoning_effort', $deepseek);
    }

    public function testTheGenericWireClampsAndShapesTheEffort(): void
    {
        self::assertSame(['effort' => 'medium'], self::payload('vercel', 'openai/gpt-5.6-luna', null)['reasoning'], 'the gateway is asked for medium');
        self::assertSame(['effort' => 'xhigh'], self::payload('kilocode', 'anthropic/claude-opus-5', 'xhigh')['reasoning']);
        self::assertArrayNotHasKey('reasoning', self::payload('kilocode', 'x/y', null));
        self::assertSame(['effort' => 'medium'], self::payload('nous', 'Hermes-5-70B', null)['reasoning'], 'Nous is asked for medium, as Hermes does');
        self::assertSame('https://inference-api.nousresearch.com/v1', \Mercurius\Llm\Compatible\Presets::of('nous')?->urls[0]);
        self::assertSame(\Mercurius\Llm\Provider\Billing::Metered, \Mercurius\Llm\Provider\Providers::billing('nous'), 'a key pays from the credits');
        self::assertSame('max', self::payload('ollama-cloud', 'deepseek-v4', 'xhigh')['reasoning_effort']);
        self::assertSame('none', self::payload('ollama-cloud', 'deepseek-v4', 'none')['reasoning_effort']);
        self::assertSame('high', self::payload('tencent-tokenhub', 'hy4-preview', null)['reasoning_effort']);
        self::assertSame('high', self::payload('tencent-tokenhub', 'hy4-preview', 'max')['reasoning_effort'], 'clamped down, never up');
        self::assertSame('medium', self::payload('upstage', 'solar-pro3', null)['reasoning_effort']);
        self::assertArrayNotHasKey('reasoning_effort', self::payload('upstage', 'solar-mini', 'high'));
        self::assertSame('low', self::payload('nebius', 'Qwen/Qwen3.5-397B-A17B-fast', 'minimal')['reasoning_effort'] ?? 'low');
        self::assertArrayNotHasKey('reasoning_effort', self::payload('nebius', 'meta-llama/Llama-3.3-70B-Instruct', 'high'));
        self::assertArrayNotHasKey('reasoning_effort', self::payload('gmi', 'zai-org/GLM-5.3-Flash', 'high'), 'no effort without a known wire');
    }

    public function testXiaomiPadsTheReasoningOfATurnWithToolCalls(): void
    {
        $body = self::payload('xiaomi', 'mimo-v2.6-pro', null, [
            Message::user('Hi'),
            new Message(MessageRole::Assistant, 'text', [new ToolCall('c1', 'f', '{}')], reasoning: 'mine'),
            Message::toolResult('c1', 'ok'),
            new Message(MessageRole::Assistant, '', [new ToolCall('c2', 'f', '{}')]),
            Message::toolResult('c2', 'ok'),
        ]);
        self::assertSame('mine', self::arrayAt($body, 'messages', 1)['reasoning_content']);
        self::assertSame(' ', self::arrayAt($body, 'messages', 3)['reasoning_content']);
    }

    public function testAFailureNamesTheProvider(): void
    {
        $http = (new FakeHttp())->respond(401, '{"error":"Invalid API key"}');
        try {
            (new CompatibleClient($http->client(), self::preset('gmi'), 'bad', '1'))->complete(new ChatRequest('m', [Message::user('Hi')]));
            self::fail('no error');
        } catch (LlmException $e) {
            self::assertSame(ErrorKind::Auth, $e->kind);
            self::assertStringStartsWith('GMI Cloud', $e->getMessage());
        }
    }

    public function testEffortClampsToTheNearestWeakerLevel(): void
    {
        self::assertSame('high', Effort::clamp('max', ['low', 'medium', 'high']));
        self::assertSame('low', Effort::clamp('minimal', ['low', 'medium', 'high']), 'nothing weaker: the weakest');
        self::assertSame('low', Effort::clamp('minimal', ['none', 'low', 'high']), 'never none for an enabled request');
        self::assertSame('high', Effort::clamp('medium', ['low', 'high', 'max'], ['medium' => 'high']));
        self::assertSame('medium', Effort::clamp('medium', []));
        self::assertNull(Effort::clamp(null, ['low']));
    }

    public function testTheTableOfNamesTurnsAliasesIntoOursAndKnowsTheBilling(): void
    {
        self::assertSame('codex', Providers::canonical('chatgpt'));
        self::assertSame('codex', Providers::canonical('openai-codex'));
        self::assertSame('grok', Providers::canonical('xai_oauth'));
        self::assertSame('qwen', Providers::canonical('Qwen-OAuth'));
        self::assertSame('vercel', Providers::canonical('ai-gateway'));
        self::assertSame('zai', Providers::canonical('glm'));
        self::assertNull(Providers::canonical('my-box'));
        self::assertSame('minimax', Providers::regional('minimax-cn'));
        self::assertTrue(Providers::taken('custom'));
        self::assertTrue(Providers::taken('kimi-coding-cn'));
        self::assertFalse(Providers::taken('my-box'));
        self::assertSame(Billing::Subscription, Providers::billing('codex'));
        self::assertSame(Billing::Metered, Providers::billing('openai'));
        self::assertSame(Billing::Local, Providers::billing('llamacpp'));
        self::assertSame(Billing::Owner, Providers::billing('my-box'));
        $words = Providers::takenWords();
        self::assertSame(\count($words), \count(\array_unique($words)), 'no word means two providers');
        foreach (Presets::all() as $name => $preset) {
            self::assertSame($name, Providers::canonical($name), 'every preset is in the table: ' . $name);
        }
    }

    public function testTheCatalogTakesWhatTheListGivesAndTheRestFromTheReference(): void
    {
        $reference = CompatibleCatalog::indexOf([
            new ModelInfo('qwen/qwen4-max', 'Qwen: Qwen4 Max', 262_144, 0.000001, 0.000004, ['text', 'image'], ['text'], ['tools', 'reasoning']),
            new ModelInfo('moonshotai/kimi-k3.1-pro', 'MoonshotAI: Kimi K3.1 Pro', 1_000_000, 0.000002, 0.000008, ['text'], ['text'], ['tools']),
            new ModelInfo('z-ai/glm-5.3-flash', 'Z.ai: GLM 5.3 Flash', 200_000, 0.0000001, 0.0000004, ['text'], ['text'], ['tools']),
            new ModelInfo('a/dup', 'A', 1000, 0.0, 0.0),
            new ModelInfo('b/dup', 'B', 1000, 0.0, 0.0),
        ]);
        // Alibaba: ids only (the live list of 2026-11-30)
        $alibaba = CompatibleCatalog::parse([
            ['id' => 'qwen4-max', 'object' => 'model', 'owned_by' => 'system'],
            ['id' => 'kimi-k3.1-pro'],
            ['id' => 'qwen-audio-3.1-realtime-flash'],
            ['id' => 'qwen-image-2.1-pro'],
            ['id' => 'mystery-model'],
            ['id' => 'dup'],
        ], $reference);
        self::assertSame(['qwen4-max', 'kimi-k3.1-pro', 'qwen-image-2.1-pro', 'mystery-model', 'dup'], \array_map(static fn (ModelInfo $m): string => $m->id, $alibaba));
        self::assertTrue($alibaba[2]->outputs('image'), 'a model of pictures stays with its output');
        \array_splice($alibaba, 2, 1);
        self::assertSame(262_144, $alibaba[0]->contextLength);
        self::assertSame(0.000001, $alibaba[0]->inputPricePerToken);
        self::assertSame(['text', 'image'], $alibaba[0]->inputModalities);
        self::assertSame(1_000_000, $alibaba[1]->contextLength, 'the slug found the model of another author');
        self::assertSame(CompatibleCatalog::UNKNOWN_WINDOW, $alibaba[2]->contextLength);
        self::assertNull($alibaba[2]->inputPricePerToken, 'an unknown model has no price');
        self::assertTrue($alibaba[2]->supportsTools(), 'and careful features');
        self::assertNull($alibaba[3]->inputPricePerToken, 'two entries with the slug: none is taken');

        // GMI and Groq: the list carries the window, prices and modalities
        $gmi = CompatibleCatalog::parse([
            ['id' => 'zai-org/GLM-5.3-Flash', 'name' => 'ZAI: GLM-5.3 Flash', 'context_length' => 1_048_576, 'is_ready' => true,
                'pricing' => ['prompt' => '0.000000150', 'completion' => '0.000000500', 'input_cache_read' => '0.000000030'],
                'input_modalities' => ['text'], 'output_modalities' => ['text']],
            ['id' => 'not-ready', 'is_ready' => false],
            ['id' => 'canopylabs/orpheus-v1-english', 'context_window' => 4000, 'output_modalities' => ['speech'], 'active' => true],
            ['id' => 'whisper-large-v3', 'output_modalities' => ['transcription']],
            ['id' => 'qwen/qwen3.8-27b', 'context_window' => 131_072, 'max_completion_tokens' => 16_384, 'active' => true],
            ['id' => 'retired', 'active' => false],
        ], $reference);
        self::assertSame(['zai-org/GLM-5.3-Flash', 'canopylabs/orpheus-v1-english', 'whisper-large-v3', 'qwen/qwen3.8-27b'], \array_map(static fn (ModelInfo $m): string => $m->id, $gmi));
        self::assertSame(1_048_576, $gmi[0]->contextLength);
        self::assertSame(0.00000015, $gmi[0]->inputPricePerToken);
        self::assertSame(0.00000003, $gmi[0]->cacheReadPricePerToken);
        self::assertSame(['tools'], $gmi[0]->supportedParameters, 'features from the renamed author');
        self::assertSame(16_384, $gmi[3]->maxCompletionTokens);
        self::assertTrue($gmi[1]->outputs('speech'));
        self::assertTrue($gmi[2]->outputs('transcription'));
    }

    /** spec: packages/llm/BRIEF.md#каталог-совместимого-провайдера — a model of media stays, with what it outputs */
    public function testTheCatalogKeepsModelsOfMediaWithTheirOutput(): void
    {
        $models = CompatibleCatalog::parse([
            ['id' => 'whisper-large-v3', 'active' => true, 'context_window' => 448],
            ['id' => 'whisper-large-v3-turbo'],
            ['id' => 'canopylabs/orpheus-v1-english'],
            ['id' => 'meta-llama/llama-prompt-guard-2-86m'],
            ['id' => 'qwen/qwen3.8-27b'],
            ['id' => 'grok-imagine-image'],
            ['id' => 'cogvideox-3'],
            ['id' => 'text-embedding-3-small'],
            ['id' => 'qwen-audio-3.1-realtime-flash'],
        ], [[], []]);
        $byId = [];
        foreach ($models as $model) {
            $byId[$model->id] = $model;
        }

        self::assertSame(['whisper-large-v3', 'whisper-large-v3-turbo', 'canopylabs/orpheus-v1-english', 'qwen/qwen3.8-27b', 'grok-imagine-image', 'cogvideox-3'], \array_keys($byId));
        self::assertTrue($byId['whisper-large-v3']->outputs('transcription'));
        self::assertSame(['audio'], $byId['whisper-large-v3']->inputModalities, 'speech is heard from audio');
        self::assertFalse($byId['whisper-large-v3']->writesText(), 'a text role does not take it');
        self::assertTrue($byId['canopylabs/orpheus-v1-english']->outputs('speech'));
        self::assertFalse($byId['canopylabs/orpheus-v1-english']->writesText());
        self::assertTrue($byId['grok-imagine-image']->outputs('image'));
        self::assertTrue($byId['cogvideox-3']->outputs('video'));
        self::assertTrue($byId['qwen/qwen3.8-27b']->writesText());
    }

    public function testAProviderWithoutAListUsesItsStaticModels(): void
    {
        $http = new FakeHttp();
        $models = (new CompatibleCatalog($http->client(), self::preset('xiaomi'), 'k', '1', null))->fetch();
        self::assertSame([], $http->requests, 'the list refuses a valid key: it is not asked');
        self::assertSame('mimo-v2.6-pro', $models[0]->id);
    }

    /** spec: packages/llm/BRIEF.md#nvidia-nim — every family of the catalog has its own levels; a stranger gets none */
    public function testNvidiaSendsTheEffortOfTheFamilyOnlyToNemotron(): void
    {
        $super = 'nvidia/nemotron-3.5-super-vl-120b-a12b';
        $ultra = 'nvidia/nemotron-3-ultra-550b-a55b';
        self::assertSame('none', self::payload('nvidia', $super, 'none')['reasoning_effort']);
        self::assertSame('low', self::payload('nvidia', $super, 'minimal')['reasoning_effort']);
        self::assertSame('low', self::payload('nvidia', $super, 'medium')['reasoning_effort'], 'clamped down, never up');
        self::assertSame('high', self::payload('nvidia', $super, 'max')['reasoning_effort']);
        self::assertArrayNotHasKey('reasoning_effort', self::payload('nvidia', $super, null), 'unset: the model keeps its default');
        self::assertSame('medium', self::payload('nvidia', $ultra, 'low')['reasoning_effort'], 'Ultra has no low');
        self::assertSame('high', self::payload('nvidia', $ultra, 'xhigh')['reasoning_effort']);
        self::assertSame('none', self::payload('nvidia', 'nvidia/nemotron-3.5-lightning-30b-a3b', 'none')['reasoning_effort']);
        self::assertArrayNotHasKey('reasoning_effort', self::payload('nvidia', 'nvidia/nemotron-3.5-lightning-30b-a3b', 'high'), 'Lightning has no levels');
        self::assertArrayNotHasKey('reasoning_effort', self::payload('nvidia', 'mistralai/mistral-large-4-1t-a52b', 'none'), 'Mistral refuses the field');
        self::assertArrayNotHasKey('reasoning_effort', self::payload('nvidia', 'z-ai/glm-5.3-flash', 'low'));
    }

    /** spec: packages/llm/BRIEF.md#nvidia-nim — the body holds only what the strict schema knows */
    public function testNvidiaGetsAStrictBodyARaisedCeilingAndTheNameOfTheAgent(): void
    {
        $http = (new FakeHttp())->respond(200, self::OK_BODY);
        $history = [
            Message::user('Weather?'),
            new Message(MessageRole::Assistant, '', [new ToolCall('call-1', 'get_weather', '{"city":"Paris"}')], reasoning: 'I call the tool'),
            Message::toolResult('call-1', 'rain'),
        ];
        (new CompatibleClient($http->client(), self::preset('nvidia'), 'nvapi-1', '2.0.1'))
            ->complete(new ChatRequest('nvidia/nemotron-3.5-super-vl-120b-a12b', $history, maxTokens: 1024, temperature: 0.2, reasoningEffort: 'low'));

        $sent = $http->requests[0];
        self::assertSame('https://integrate.api.nvidia.com/v1/chat/completions', (string) $sent->getUri());
        self::assertSame('Bearer nvapi-1', $sent->getHeader('authorization'));
        self::assertSame('Mercurius', $sent->getHeader('x-billing-invoke-origin'), 'the agent names itself where Hermes names itself');
        $payload = $http->lastPayload();
        self::assertSame([], \array_diff(\array_keys($payload), ['model', 'messages', 'max_tokens', 'temperature', 'reasoning_effort']), 'no field the schema does not know');
        self::assertSame(16_000, $payload['max_tokens'], 'the reasoning is billed against the ceiling');
        $tool = self::arrayAt($payload, 'messages', 2);
        self::assertSame([], \array_diff(\array_keys($tool), ['role', 'content', 'tool_call_id']), 'a tool message carries no name');
        self::assertIsString($tool['content']);

        self::assertSame(1024, self::payload('nvidia', 'nvidia/nemotron-3.5-super-vl-120b-a12b', 'none')['max_tokens'], 'no reasoning: the ceiling stays');
        self::assertSame('nvidia', Providers::canonical('build-nvidia'));
        // the word names the speech module of the host (the provider nemotron of Mercurius), not NVIDIA
        self::assertNotContains('nemotron', Providers::takenWords());
    }

    /** spec: packages/llm/BRIEF.md#nvidia-nim — the list is ids only and mixes chat with everything else */
    public function testTheCatalogOfNvidiaLeavesOutWhatIsNotChatAndFindsTheReferenceByTheShortName(): void
    {
        $preset = self::preset('nvidia');
        $reference = CompatibleCatalog::indexOf([
            new ModelInfo('nvidia/nemotron-3.5-super-vl', 'NVIDIA: Nemotron 3.5 Super VL', 1_048_576, 0.00000015, 0.00000047, ['text', 'image', 'video'], ['text'], ['tools', 'reasoning']),
            new ModelInfo('nvidia/nemotron-3.5-lightning', 'NVIDIA: Nemotron 3.5 Lightning', 1_048_576, 0.00000005, 0.00000016, ['text'], ['text'], ['tools']),
            new ModelInfo('nvidia/nemotron-3-ultra-550b-a55b', 'NVIDIA: Nemotron 3 Ultra', 262_144, 0.0000003, 0.0000012, ['text'], ['text'], ['tools']),
            new ModelInfo('nvidia/nemotron-3-nano-omni-30b-a3b-reasoning:free', 'NVIDIA: Nemotron 3 Nano Omni (free)', 256_000, 0.0, 0.0, ['text', 'audio', 'image', 'video'], ['text'], ['tools']),
            new ModelInfo('minimax/minimax-m3.1-flash', 'MiniMax: M3.1 Flash', 1_048_576, 0.000000075, 0.0000003, ['text', 'image'], ['text'], ['tools']),
            new ModelInfo('stepfun/step-5', 'StepFun: Step 5', 1_048_576, 0.000001, 0.0000027, ['text'], ['text'], ['tools']),
        ]);
        // the live list of 2026-12-12: {id, object, created, owned_by} and nothing else
        $ids = ['bigcode/starcoder2-15b', 'fastino/gliner2-pii', 'minimaxai/minimax-m3.1-flash', 'nvidia/ai-synthetic-video-detector', 'nvidia/cosmos-reason2-8b',
            'nvidia/embed-qa-4', 'nvidia/ising-calibration-1.5-31b', 'nvidia/llama-3.1-nemoguard-8b-topic-control', 'nvidia/llama-3.1-nemotron-safety-guard-8b-v3',
            'nvidia/llama-3.2-nemoretriever-1b-vlm-embed-v1', 'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning', 'nvidia/nemotron-3-ultra-550b-a55b', 'nvidia/nemotron-3.5-bolt-e4b',
            'nvidia/nemotron-3.5-content-safety', 'nvidia/nemotron-3.5-embed-1b', 'nvidia/nemotron-3.5-lightning-30b-a3b', 'nvidia/nemotron-3.5-super-vl-120b-a12b',
            'nvidia/nv-embedqa-mistral-7b-v2', 'nvidia/nvclip', 'nvidia/riva-translate-4b-instruct-v2', 'perplexity-ai/pplx-decider-v1.3', 'snowflake/arctic-embed-l', 'stepfun-ai/step-5-preview'];
        $models = CompatibleCatalog::parse(\array_map(static fn (string $id): array => ['id' => $id, 'object' => 'model', 'owned_by' => 'x'], $ids), $reference, $preset->referenceAuthor, $preset->skipPattern, $preset->referenceTrim);
        $byId = [];
        foreach ($models as $model) {
            $byId[$model->id] = $model;
        }

        self::assertSame([
            'bigcode/starcoder2-15b', 'minimaxai/minimax-m3.1-flash', 'nvidia/cosmos-reason2-8b', 'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning', 'nvidia/nemotron-3-ultra-550b-a55b',
            'nvidia/nemotron-3.5-bolt-e4b', 'nvidia/nemotron-3.5-lightning-30b-a3b', 'nvidia/nemotron-3.5-super-vl-120b-a12b', 'stepfun-ai/step-5-preview',
        ], \array_keys($byId), 'embeddings, guards, detectors, translation and solvers are no models of a category');
        $super = $byId['nvidia/nemotron-3.5-super-vl-120b-a12b'];
        self::assertSame(1_048_576, $super->contextLength, 'the size at the end of the id is dropped for the reference');
        self::assertSame(['text', 'image', 'video'], $super->inputModalities);
        self::assertSame(0.00000015, $super->inputPricePerToken);
        self::assertTrue($super->outputs('text'), 'a model that reads video still writes text');
        self::assertSame(0.00000005, $byId['nvidia/nemotron-3.5-lightning-30b-a3b']->inputPricePerToken);
        self::assertSame(262_144, $byId['nvidia/nemotron-3-ultra-550b-a55b']->contextLength);
        self::assertSame(['text', 'audio', 'image', 'video'], $byId['nvidia/nemotron-3-nano-omni-30b-a3b-reasoning']->inputModalities, 'only the free entry describes it');
        self::assertNull($byId['nvidia/nemotron-3-nano-omni-30b-a3b-reasoning']->inputPricePerToken, 'the price of a free endpoint is not the price here');
        self::assertSame(CompatibleCatalog::UNKNOWN_WINDOW, $byId['nvidia/nemotron-3.5-bolt-e4b']->contextLength, 'no entry: careful features');
        self::assertNull($byId['stepfun-ai/step-5-preview']->inputPricePerToken, 'a preview is not the model without the word');
    }

    /** spec: packages/llm/BRIEF.md#nvidia-nim — the API of NVIDIA is free with limits: a call costs nothing, not an estimate */
    public function testNvidiaIsFreeAndItsCatalogSaysSo(): void
    {
        self::assertSame(Billing::Free, Providers::billing('nvidia'));
        self::assertTrue(self::preset('nvidia')->free);
        self::assertFalse(self::preset('groq')->free);
        $http = (new FakeHttp())->respond(200, '{"object":"list","data":[{"id":"nvidia/nemotron-3.5-super-vl-120b-a12b","object":"model","owned_by":"nvidia"},{"id":"nvidia/nemotron-3.5-content-safety"}]}');
        $models = (new CompatibleCatalog($http->client(), self::preset('nvidia'), 'nvapi-1', '1', null))->fetch();
        self::assertSame(['nvidia/nemotron-3.5-super-vl-120b-a12b'], \array_map(static fn (ModelInfo $m): string => $m->id, $models));
        self::assertSame([0.0, 0.0], [$models[0]->inputPricePerToken, $models[0]->outputPricePerToken], 'free, not unknown');
        self::assertSame(0.0, $models[0]->estimateCost(new \Mercurius\Llm\Usage(1000, 500)));
    }

    /** spec: packages/llm/BRIEF.md#nvidia-nim — NVIDIA answers with an inner name of its deployment; the model keeps ours */
    public function testNvidiaKeepsTheNameTheModelWasCalledBy(): void
    {
        $model = 'nvidia/nemotron-3.5-super-vl-120b-a12b';
        $body = \str_replace('"model":"m"', '"model":"private/nvidia/nemotron-3.5-super-120b-a12b"', self::OK_BODY);
        $http = (new FakeHttp())->respond(200, $body);
        $response = (new CompatibleClient($http->client(), self::preset('nvidia'), 'nvapi-1', '1'))->complete(new ChatRequest($model, [Message::user('Hi')]));
        self::assertSame($model, $response->model);
        self::assertSame('Hello', $response->text);
        self::assertSame(12, $response->usage->reasoningTokens);

        $stream = [
            "data: {\"id\":\"c1\",\"model\":\"private/nvidia/x\",\"choices\":[{\"index\":0,\"delta\":{\"content\":\"Hi\"}}]}\n\n",
            "data: {\"id\":\"c1\",\"model\":\"private/nvidia/x\",\"choices\":[{\"index\":0,\"delta\":{},\"finish_reason\":\"stop\"}],\"usage\":{\"prompt_tokens\":3,\"completion_tokens\":1}}\n\n",
            "data: [DONE]\n\n",
        ];
        $http = (new FakeHttp())->respond(200, $stream, ['content-type' => 'text/event-stream']);
        $end = null;
        foreach ((new CompatibleClient($http->client(), self::preset('nvidia'), 'nvapi-1', '1'))->stream(new ChatRequest($model, [Message::user('Hi')])) as $event) {
            $end = $event instanceof \Mercurius\Llm\StreamEnd ? $event : $end;
        }
        self::assertNotNull($end);
        self::assertSame($model, $end->response->model);
        self::assertSame('Hi', $end->response->text);

        $http = (new FakeHttp())->respond(200, self::OK_BODY);
        self::assertSame('m', (new CompatibleClient($http->client(), self::preset('groq'), 'k', '1'))->complete(new ChatRequest('qwen/x', [Message::user('Hi')]))->model, 'another provider says what served it');
    }

    /** spec: packages/llm/BRIEF.md#nvidia-nim — three shapes of an error body, none of them OpenRouter's */
    public function testTheErrorsOfNvidiaKeepTheirWordsAndTheirKind(): void
    {
        $fail = function (int $status, string $body, string $type = 'application/json'): LlmException {
            $http = (new FakeHttp())->respond($status, $body, ['content-type' => $type]);
            try {
                (new CompatibleClient($http->client(), self::preset('nvidia'), 'nvapi-1', '2.0.1'))->complete(new ChatRequest('nvidia/x', [Message::user('Hi')]));
            } catch (LlmException $e) {
                return $e;
            }
            self::fail('Expected an exception');
        };

        $auth = $fail(403, '{"status":403,"title":"Forbidden","detail":"Authorization failed"}', 'application/problem+json');
        self::assertSame(ErrorKind::Auth, $auth->kind);
        self::assertStringContainsString('Authorization failed', $auth->getMessage());
        $gone = $fail(410, '{"type":"about:blank","title":"Gone","status":410,"detail":"The model \'deepseek-ai/deepseek-v4-pro\' has reached its end of life on 2026-08-07T09:00:00Z and is no longer available."}', 'application/problem+json');
        self::assertSame(ErrorKind::BadRequest, $gone->kind);
        self::assertStringContainsString('end of life', $gone->getMessage());
        $limit = $fail(429, '{"status":429,"title":"Too Many Requests"}', 'application/problem+json');
        self::assertSame(ErrorKind::RateLimited, $limit->kind);
        self::assertSame(90.0, $limit->retryAfter, 'NVIDIA names no time and keeps the model closed: no retry at once');
        self::assertStringContainsString('Too Many Requests', $limit->getMessage());
        $busy = $fail(503, '{"message":"router policy class \"default\" queue max_wait_ms limit reached (current=15000, limit=15000)","type":"Overloaded","code":503}');
        self::assertSame(ErrorKind::Server, $busy->kind);
        self::assertTrue($busy->retryable());
        self::assertStringContainsString('queue max_wait_ms', $busy->getMessage());
        $field = $fail(400, '{"message":"Validation: Unsupported parameter(s): `provider`, `usage`","type":"Bad Request","code":400}');
        self::assertSame(ErrorKind::BadRequest, $field->kind);
        self::assertStringContainsString('Unsupported parameter', $field->getMessage());
        $big = $fail(400, '{"message":"Please make sure your payload is below 26214400 bytes in size","type":"Bad Request","code":400}');
        self::assertSame(ErrorKind::ContextLength, $big->kind, 'a body over the cap is a request too large, not a malformed one');
        $media = $fail(422, '{"error":{"message":"media could not be downloaded"}}');
        self::assertStringContainsString('media could not be downloaded', $media->getMessage());
        $extra = $fail(422, '{"detail":[{"type":"extra_forbidden","loc":["body","seed"],"msg":"Extra inputs are not permitted"}]}');
        self::assertStringContainsString('Extra inputs are not permitted', $extra->getMessage());
        $missing = $fail(404, "404 page not found\n", 'text/plain; charset=utf-8');
        self::assertSame(ErrorKind::BadRequest, $missing->kind);
        self::assertStringNotContainsString('page not found', $missing->getMessage(), 'a body that is no JSON is not echoed');
    }
}
