<?php

declare(strict_types=1);

namespace Mercurius\Llm\Provider;

/**
 * The names of the model providers, the names other agents give them, and how each is paid. One table for every
 * agent that uses the package: a name says who is paid and for what, not the protocol or the way of signing in.
 *
 * - a provider paid by the token is named after the vendor, as in Hermes and models.dev (`deepseek`, `xai`);
 * - a subscription or a plan is named after the product (`codex`, `claude`, `kimi`, `grok`, `qwen`); a plan of a vendor
 *   is `<vendor>-coding-plan`, as in models.dev;
 * - a region is not a provider: no `-cn` names, the address is a setting;
 * - the names of Hermes and models.dev are accepted and turned into ours, unless the word means something else here.
 *
 * spec: packages/llm/BRIEF.md#имена-провайдеров
 *
 * ref: references/hermes-agent/hermes_cli/models_catalog_static.py@e96221fa:L615-L648 (_PROVIDER_ALIASES) — the names
 *      and aliases of Hermes
 * ref: references/hermes-agent/agent/models_dev.py@e96221fa:L112-L133 (PROVIDER_TO_MODELS_DEV) — the ids of models.dev
 */
final class Providers
{
    /**
     * name => [label, billing, aliases]. Reserved names that will never be providers of models are in RESERVED.
     *
     * @var array<non-empty-string, array{0: non-empty-string, 1: Billing, 2: list<non-empty-string>}>
     */
    private const TABLE = [
        'openrouter' => ['OpenRouter', Billing::Metered, []],
        'openai' => ['OpenAI', Billing::Metered, ['openai-api']],
        'codex' => ['ChatGPT / Codex (subscription)', Billing::Subscription, ['chatgpt', 'openai-codex', 'chatgpt-codex']],
        'anthropic' => ['Anthropic', Billing::Metered, []],
        'claude' => ['Claude (subscription)', Billing::Subscription, ['claude-code']],
        'bedrock' => ['Amazon Bedrock', Billing::Metered, ['amazon-bedrock', 'aws-bedrock', 'aws']],
        'gemini' => ['Google Gemini', Billing::Metered, ['google', 'google-gemini', 'google-ai-studio']],
        'vertex' => ['Google Vertex', Billing::Metered, ['google-vertex', 'vertex-ai', 'vertexai']],
        'antigravity' => ['Google Antigravity (subscription)', Billing::Subscription, []],
        'moonshot' => ['Kimi Platform', Billing::Metered, ['moonshotai']],
        'kimi' => ['Kimi Code (subscription)', Billing::Subscription, ['kimi-coding', 'kimi-for-coding']],
        'deepseek' => ['DeepSeek', Billing::Metered, ['deep-seek']],
        'xai' => ['xAI', Billing::Metered, ['x-ai']],
        'grok' => ['SuperGrok / X Premium+ (subscription)', Billing::Subscription, ['xai-oauth', 'grok-oauth', 'supergrok']],
        'zai' => ['Z.AI (GLM)', Billing::Metered, ['z-ai', 'glm', 'zhipu']],
        'zai-coding-plan' => ['Z.AI GLM Coding Plan', Billing::Subscription, ['glm-coding-plan']],
        'alibaba' => ['Alibaba Model Studio', Billing::Metered, ['dashscope', 'aliyun', 'alibaba-cloud']],
        'alibaba-coding-plan' => ['Alibaba Coding Plan', Billing::Subscription, ['alibaba-coding']],
        'alibaba-token-plan' => ['Alibaba Token Plan', Billing::Subscription, []],
        'qwen' => ['Qwen Portal (subscription)', Billing::Subscription, ['qwen-oauth', 'qwen-portal', 'qwen-cli']],
        'minimax' => ['MiniMax', Billing::Metered, []],
        'minimax-coding-plan' => ['MiniMax Coding Plan', Billing::Subscription, ['minimax-oauth', 'minimax-portal']],
        'stepfun' => ['StepFun', Billing::Metered, []],
        'stepfun-plan' => ['StepFun Step Plan', Billing::Subscription, ['stepfun-coding-plan', 'step-plan']],
        'opencode-zen' => ['OpenCode Zen', Billing::Metered, ['opencode', 'zen']],
        'opencode-go' => ['OpenCode Go (subscription)', Billing::Subscription, []],
        'copilot' => ['GitHub Copilot (subscription)', Billing::Subscription, ['github-copilot']],
        'nous' => ['Nous Portal', Billing::Metered, ['nous-portal', 'nousresearch']],
        'vercel' => ['Vercel AI Gateway', Billing::Metered, ['ai-gateway', 'vercel-ai-gateway']],
        'kilocode' => ['Kilo Code', Billing::Metered, ['kilo', 'kilo-code']],
        'nvidia' => ['NVIDIA NIM', Billing::Metered, ['nvidia-nim', 'nim', 'build-nvidia', 'nemotron']],
        'huggingface' => ['Hugging Face', Billing::Metered, ['hf']],
        'fireworks' => ['Fireworks AI', Billing::Metered, ['fireworks-ai']],
        'deepinfra' => ['DeepInfra', Billing::Metered, []],
        'novita' => ['NovitaAI', Billing::Metered, ['novita-ai']],
        'nebius' => ['Nebius Token Factory', Billing::Metered, ['nebius-token-factory']],
        'gmi' => ['GMI Cloud', Billing::Metered, ['gmi-cloud']],
        'upstage' => ['Upstage Solar', Billing::Metered, ['solar']],
        'arcee' => ['Arcee AI', Billing::Metered, ['arcee-ai']],
        'xiaomi' => ['Xiaomi MiMo', Billing::Metered, ['mimo']],
        'ollama-cloud' => ['Ollama Cloud', Billing::Metered, []],
        'tencent-tokenhub' => ['Tencent TokenHub', Billing::Metered, ['tokenhub']],
        'tencent-tokenplan' => ['Tencent TokenPlan', Billing::Subscription, ['tokenplan']],
        'meta' => ['Meta Model API', Billing::Metered, ['meta-ai']],
        'ramp-router' => ['Ramp Router', Billing::Metered, ['ramp']],
        'azure-foundry' => ['Microsoft Foundry', Billing::Metered, ['azure']],
        'commandcode' => ['CommandCode', Billing::Metered, []],
        'groq' => ['Groq', Billing::Metered, []],
        'mistral' => ['Mistral', Billing::Metered, []],
        'togetherai' => ['Together AI', Billing::Metered, ['together']],
        'cerebras' => ['Cerebras', Billing::Metered, []],
        'perplexity' => ['Perplexity', Billing::Metered, []],
        'cohere' => ['Cohere', Billing::Metered, []],
        'llamacpp' => ['llama.cpp (local)', Billing::Local, ['llama-cpp']],
        'lmstudio' => ['LM Studio (local)', Billing::Local, ['lm-studio']],
        'ollama' => ['Ollama (local)', Billing::Local, []],
        'mcp' => ['MCP server', Billing::Owner, []],
        'jev' => ['Jev', Billing::Metered, []],
    ];

    /**
     * Service words of other agents: never the name of a provider, an own address may not take them either.
     *
     * @var list<non-empty-string>
     */
    private const RESERVED = ['custom', 'local', 'auto', 'main', 'moa'];

    /**
     * Regional names of Hermes: a region is a setting here, the word says which one.
     *
     * @var array<non-empty-string, non-empty-string>
     */
    private const REGIONAL = [
        'minimax-cn' => 'minimax',
        'kimi-coding-cn' => 'kimi',
        'kimi-cn' => 'kimi',
        'moonshot-cn' => 'moonshot',
        'alibaba-cn' => 'alibaba',
        'alibaba-coding-plan-cn' => 'alibaba-coding-plan',
        'alibaba-token-plan-cn' => 'alibaba-token-plan',
    ];

    /** @var array<non-empty-string, non-empty-string>|null alias => name */
    private static ?array $aliases = null;

    /**
     * The name of the provider a word means: the word itself, or the provider of its alias. Case and an underscore
     * instead of a dash do not matter. Null — the word names no provider of the table.
     */
    public static function canonical(string $word): ?string
    {
        $word = self::normalize($word);
        if (isset(self::TABLE[$word])) {
            return $word;
        }

        return self::aliases()[$word] ?? null;
    }

    /** The provider a regional name of Hermes stands for; its address is chosen by a setting. */
    public static function regional(string $word): ?string
    {
        return self::REGIONAL[self::normalize($word)] ?? null;
    }

    /** Whether the word is taken: a provider, its alias, a regional name or a service word. */
    public static function taken(string $word): bool
    {
        $word = self::normalize($word);

        return self::canonical($word) !== null || isset(self::REGIONAL[$word]) || \in_array($word, self::RESERVED, true);
    }

    /**
     * How the provider is paid; Owner for a name outside the table (an own address, an MCP server).
     */
    public static function billing(string $name): Billing
    {
        $name = self::canonical($name);

        return $name === null ? Billing::Owner : self::TABLE[$name][1];
    }

    public static function label(string $name): ?string
    {
        $name = self::canonical($name);

        return $name === null ? null : self::TABLE[$name][0];
    }

    /** @return list<non-empty-string> */
    public static function aliasesOf(string $name): array
    {
        $name = self::canonical($name);

        return $name === null ? [] : self::TABLE[$name][2];
    }

    /** @return list<non-empty-string> the names, in the order of the table */
    public static function names(): array
    {
        return \array_keys(self::TABLE);
    }

    /** @return list<non-empty-string> every word that is taken */
    public static function takenWords(): array
    {
        return \array_values(\array_unique([...self::names(), ...\array_keys(self::aliases()), ...\array_keys(self::REGIONAL), ...self::RESERVED]));
    }

    private static function normalize(string $word): string
    {
        return \str_replace('_', '-', \strtolower(\trim($word)));
    }

    /** @return array<non-empty-string, non-empty-string> */
    private static function aliases(): array
    {
        if (self::$aliases === null) {
            $map = [];
            foreach (self::TABLE as $name => [, , $aliases]) {
                foreach ($aliases as $alias) {
                    $map[$alias] = $name;
                }
            }
            self::$aliases = $map;
        }

        return self::$aliases;
    }
}
