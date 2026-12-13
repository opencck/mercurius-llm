<?php

declare(strict_types=1);

namespace Mercurius\Llm\Compatible;

use Mercurius\Llm\ClientIdentity;
use Mercurius\Llm\Effort;

/**
 * The providers that speak OpenAI-compatible Chat Completions, taken from the profiles of Hermes: their addresses,
 * the settings of their keys and how their bodies differ. Where Hermes names itself the agent names itself
 * ({@see \Mercurius\Llm\ClientIdentity}).
 *
 * spec: packages/llm/BRIEF.md#совместимые-провайдеры
 */
final class Presets
{
    /** The widest OpenAI-compatible vocabulary. */
    private const OPENAI_COMPAT = ['none', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max'];
    private const THREE = ['low', 'medium', 'high'];

    /** @var array<non-empty-string, Preset>|null */
    private static ?array $all = null;

    /** @return array<non-empty-string, Preset> name => preset */
    public static function all(): array
    {
        if (self::$all !== null) {
            return self::$all;
        }
        $all = [];
        foreach ([
            // ref: references/hermes-agent/plugins/model-providers/ai-gateway/__init__.py@e96221fa:L11-L30 — the
            //      reasoning object of OpenRouter; with no effort set the gateway is asked for medium
            new Preset('vercel', 'AI_GATEWAY_API_KEY', ['https://ai-gateway.vercel.sh/v1'], new Wire(efforts: self::OPENAI_COMPAT, effortShape: Wire::EFFORT_OBJECT, defaultEffort: 'medium')),
            // ref: references/hermes-agent/plugins/model-providers/kilocode/__init__.py@e96221fa:L6-L12 — a gateway in
            //      the format of OpenRouter
            new Preset('kilocode', 'KILOCODE_API_KEY', ['https://api.kilo.ai/api/gateway'], new Wire(efforts: self::OPENAI_COMPAT, effortShape: Wire::EFFORT_OBJECT)),
            // ref: references/hermes-agent/plugins/model-providers/nous/__init__.py@e96221fa:L61-L75 — the inference API
            //      of the Nous Portal by NOUS_API_KEY, the reasoning object, medium when none is asked; the portal tags of
            //      Hermes (product=hermes-agent) are its own name and are not sent
            new Preset('nous', 'NOUS_API_KEY', ['https://inference-api.nousresearch.com/v1'], new Wire(efforts: self::OPENAI_COMPAT, effortShape: Wire::EFFORT_OBJECT, defaultEffort: 'medium')),
            // spec: packages/llm/BRIEF.md#nvidia-nim
            // ref: references/hermes-agent/plugins/model-providers/nvidia/__init__.py@e96221fa:L9-L34 — a tool message
            //      without `name`: ours never has one
            // ref: references/hermes-agent/agent/auxiliary_client.py@e96221fa:L936-L942 (build_nvidia_nim_headers) — the
            //      header of billing attribution, with the name of this agent where Hermes puts its own; the address is
            //      the cloud only, so the header never reaches a NIM of somebody's own
            // The reasoning is billed against the ceiling (live, 2026-12-12: at a ceiling of 20 the whole answer went
            // to the reasoning); a 429 names no time and the model stays closed for about a minute and a half (live:
            // 60 requests at once closed it, the other models went on); the list mixes chat with detectors, guards, translation and solvers and says nothing
            // of what a model does; an id ends with a size the OpenRouter catalog leaves out. A call costs nothing: members
            // of the Developer Program use the API free, with limits of rate (no credits since 2025). The answer names an
            // inner deployment (`private/nvidia/nemotron-3.5-super-120b-a12b`), not the model that was called.
            new Preset(
                'nvidia',
                'NVIDIA_API_KEY',
                ['https://integrate.api.nvidia.com/v1'],
                new Wire(reasoningFloor: 16_000, extras: self::nvidia(...), rateLimitWait: 90.0),
                'NVIDIA_BASE_URL',
                referenceAuthor: 'nvidia',
                skipPattern: '/detector|gliner|pii|calibration|nemoguard|safety|embedqa|nvclip|translate|decider|retriever|parse/i',
                referenceTrim: '/-(?:\\d+(?:\\.\\d+)?[bt]-a\\d+b|e\\d+b)$/',
                headers: ['X-BILLING-INVOKE-ORIGIN' => ClientIdentity::PROJECT_NAME],
                free: true,
                keepsModelName: true,
            ),
            // ref: references/hermes-agent/plugins/model-providers/gmi/__init__.py@e96221fa:L8-L26
            new Preset('gmi', 'GMI_API_KEY', ['https://api.gmi-serving.com/v1'], baseUrlEnv: 'GMI_BASE_URL'),
            // ref: references/hermes-agent/plugins/model-providers/upstage/__init__.py@e96221fa:L20-L57 — Solar's own
            //      default is no reasoning, wrong for an agent: medium when unset
            new Preset('upstage', 'UPSTAGE_API_KEY', ['https://api.upstage.ai/v1'], new Wire(extras: self::upstage(...)), 'UPSTAGE_BASE_URL'),
            // ref: references/hermes-agent/plugins/model-providers/arcee/__init__.py@e96221fa:L6-L11
            new Preset('arcee', 'ARCEEAI_API_KEY', ['https://api.arcee.ai/api/v1'], staticModels: ['trinity-large-thinking', 'trinity-large-preview', 'trinity-mini'], referenceAuthor: 'arcee-ai'),
            // ref: references/hermes-agent/plugins/model-providers/xiaomi/__init__.py@e96221fa:L6-L13 — the list of
            //      models refuses a valid key: the static list of hermes_cli/models_catalog_static.py@e96221fa:L274-L277
            // ref: references/hermes-agent/agent/message_sanitization.py@e96221fa:L721 — a turn with tool calls needs
            //      its reasoning back
            new Preset('xiaomi', 'XIAOMI_API_KEY', ['https://api.xiaomimimo.com/v1'], new Wire(carrier: Wire::CARRIER_PADDED), modelsPath: null, staticModels: [
                'mimo-v2.6-pro', 'mimo-v2.6-flash', 'mimo-v2.6-pro-ultraspeed', 'mimo-v2.5-pro', 'mimo-v2.5', 'mimo-v2-pro', 'mimo-v2-omni', 'mimo-v2-flash',
            ], referenceAuthor: 'xiaomi'),
            // ref: references/hermes-agent/plugins/model-providers/nebius-token-factory/__init__.py@e96221fa:L13-L45 —
            //      the list with `?verbose=true`, the effort only for the reasoning families
            new Preset('nebius', 'NEBIUS_API_KEY', ['https://api.tokenfactory.nebius.com/v1'], new Wire(extras: self::nebius(...)), 'NEBIUS_BASE_URL', modelsPath: '/models?verbose=true'),
            // ref: references/hermes-agent/plugins/model-providers/huggingface/__init__.py@e96221fa:L6-L13
            new Preset('huggingface', 'HF_TOKEN', ['https://router.huggingface.co/v1'], baseUrlEnv: 'HF_BASE_URL'),
            // ref: references/hermes-agent/plugins/model-providers/ollama-cloud/__init__.py@e96221fa:L19-L45 — `none`
            //      is the only off switch, xhigh becomes max
            new Preset('ollama-cloud', 'OLLAMA_API_KEY', ['https://ollama.com/v1'], new Wire(efforts: ['none', 'low', 'medium', 'high', 'max'], overrides: ['xhigh' => 'max'], offAsNone: true)),
            // ref: references/hermes-agent/plugins/model-providers/tencent-tokenhub/__init__.py@e96221fa:L22-L46 — high
            //      when unset; the static list of hermes_cli/models_catalog_static.py@e96221fa:L203
            new Preset('tencent-tokenhub', 'TOKENHUB_API_KEY', ['https://tokenhub.tencentmaas.com/v1', 'https://tokenhub-intl.tencentcloudmaas.com/v1'], new Wire(efforts: self::THREE, defaultEffort: 'high'), 'TOKENHUB_BASE_URL', modelsPath: null, staticModels: ['hy4-preview', 'hy3', 'hy3-preview'], referenceAuthor: 'tencent'),
            // ref: references/hermes-agent/plugins/model-providers/deepinfra/__init__.py@e96221fa:L14-L33 — `none` is the
            //      only off switch, an unset effort is left out
            new Preset('deepinfra', 'DEEPINFRA_API_KEY', ['https://api.deepinfra.com/v1/openai'], new Wire(efforts: self::OPENAI_COMPAT, offAsNone: true), 'DEEPINFRA_BASE_URL'),
            // ref: references/hermes-agent/plugins/model-providers/fireworks/__init__.py@e96221fa:L13-L45 — the effort as
            //      it is; the message schema takes `reasoning_content` only
            new Preset('fireworks', 'FIREWORKS_API_KEY', ['https://api.fireworks.ai/inference/v1'], new Wire(efforts: self::OPENAI_COMPAT, offAsNone: true)),
            // ref: references/hermes-agent/plugins/model-providers/novita/__init__.py@e96221fa:L7-L18
            new Preset('novita', 'NOVITA_API_KEY', ['https://api.novita.ai/openai/v1'], baseUrlEnv: 'NOVITA_BASE_URL'),
            // Groq is not a profile of Hermes: its custom route sends `reasoning_effort: default` for any level (a graded
            // level is 400) and its strict schema refuses a field of reasoning in the history.
            // ref: references/hermes-agent/plugins/model-providers/custom/__init__.py@e96221fa:L78-L81
            // ref: references/hermes-agent/agent/message_sanitization.py@e96221fa:L736-L737 (groq.com: no carrier)
            new Preset('groq', 'GROQ_API_KEY', ['https://api.groq.com/openai/v1'], new Wire(carrier: Wire::CARRIER_NONE, extras: self::groq(...))),
            // ref: references/hermes-agent/plugins/model-providers/deepseek/__init__.py@e96221fa:L19-L45 — thinking is
            //      set every time, or V4 turns it on and then wants the reasoning back
            new Preset('deepseek', 'DEEPSEEK_API_KEY', ['https://api.deepseek.com/v1'], new Wire(carrier: Wire::CARRIER_PADDED, reasoningFloor: 16_000, extras: self::deepseek(...)), referenceAuthor: 'deepseek'),
            // ref: references/hermes-agent/plugins/model-providers/zai/__init__.py@e96221fa:L15-L82 — the thinking
            //      switch from GLM-4.5, the effort of GLM-5.2 and later
            // ref: references/hermes-agent/hermes_cli/auth_zai_kimi.py@e96221fa:L40-L46 — the four addresses: a key of the
            //      API is not a key of the Coding Plan, so the plan is its own provider here
            new Preset('zai', 'ZAI_API_KEY', ['https://api.z.ai/api/paas/v4', 'https://open.bigmodel.cn/api/paas/v4'], new Wire(extras: self::zai(...)), 'ZAI_BASE_URL', referenceAuthor: 'z-ai'),
            new Preset('zai-coding-plan', 'ZAI_CODING_PLAN_API_KEY', ['https://api.z.ai/api/coding/paas/v4', 'https://open.bigmodel.cn/api/coding/paas/v4'], new Wire(extras: self::zai(...)), 'ZAI_CODING_PLAN_BASE_URL', referenceAuthor: 'z-ai'),
            // ref: references/hermes-agent/plugins/model-providers/alibaba/__init__.py@e96221fa:L13-L49 — the server is
            //      asked to keep the reasoning a turn sends back
            // A key of a workspace goes to the address of the workspace (the console of Model Studio, 2026-11-30); the
            // reasoning is billed against the ceiling (checked live the same day).
            new Preset('alibaba', 'DASHSCOPE_API_KEY', ['https://dashscope-intl.aliyuncs.com/compatible-mode/v1', 'https://dashscope.aliyuncs.com/compatible-mode/v1'], new Wire(reasoningFloor: 16_000, extras: self::dashscope(...)), 'DASHSCOPE_BASE_URL', '/^ws-[a-z0-9]{8,40}\.[a-z0-9-]+\.maas\.aliyuncs\.com$/'),
            // ref: references/hermes-agent/plugins/model-providers/alibaba-coding-plan/__init__.py@e96221fa:L22-L41
            new Preset('alibaba-coding-plan', 'ALIBABA_CODING_PLAN_API_KEY', ['https://coding-intl.dashscope.aliyuncs.com/v1', 'https://coding.dashscope.aliyuncs.com/v1'], new Wire(reasoningFloor: 16_000, extras: self::dashscope(...)), 'ALIBABA_CODING_PLAN_BASE_URL'),
            new Preset('alibaba-token-plan', 'ALIBABA_TOKEN_PLAN_API_KEY', ['https://token-plan.ap-southeast-1.maas.aliyuncs.com/compatible-mode/v1', 'https://token-plan.cn-beijing.maas.aliyuncs.com/compatible-mode/v1'], new Wire(reasoningFloor: 16_000, extras: self::dashscope(...)), 'ALIBABA_TOKEN_PLAN_BASE_URL'),
            // ref: references/hermes-agent/plugins/model-providers/stepfun/__init__.py@e96221fa:L6-L12 — the Step Plan;
            //      its list is a part of the platform's
            new Preset('stepfun-plan', 'STEPFUN_API_KEY', ['https://api.stepfun.ai/step_plan/v1', 'https://api.stepfun.com/step_plan/v1'], baseUrlEnv: 'STEPFUN_BASE_URL', referenceAuthor: 'stepfun-ai'),
        ] as $preset) {
            $all[$preset->name] = $preset;
        }

        return self::$all = $all;
    }

    public static function of(string $name): ?Preset
    {
        return self::all()[$name] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function upstage(string $model, ?string $effort): array
    {
        if (\preg_match('/solar-mini(?:[-:.@]|$)|syn-pro/', \strtolower($model)) === 1 || $effort === 'none' || $effort === 'minimal') {
            return [];
        }

        return ['reasoning_effort' => Effort::clamp($effort ?? 'medium', self::THREE)];
    }

    /**
     * @return array<string, mixed>
     */
    private static function nebius(string $model, ?string $effort): array
    {
        $name = \strtolower(\basename($model));
        $reasoning = false;
        foreach (['deepseek-r1', 'deepseek-v4', 'deepseek-reasoner', 'gpt-oss', 'glm-5', 'kimi-k2', 'minimax-m2', 'qwen3'] as $marker) {
            $reasoning = $reasoning || \str_contains($name, $marker);
        }
        if (!$reasoning || $effort === 'none') {
            return [];
        }

        return ['reasoning_effort' => Effort::clamp($effort ?? 'medium', self::THREE) ?? 'medium'];
    }

    /**
     * Every family of the NVIDIA catalog has its own switch of reasoning, and a level outside the list of a model
     * breaks its schema. Nemotron takes `none` (live, 2026-12-12: Super VL, Lightning, Bolt and Nano Omni answered
     * without reasoning); Super and Ultra also take levels. The models of other authors get nothing: GLM ignores the
     * field and Mistral answers 400 «Invalid request» to it.
     *
     * ref: docs/nvidia-nim-chat-nemotron-3-5-super-vl.md:L457-L466 (fetched 2026-12-12) — Super: none, low, high
     * ref: docs/nvidia-nim-chat-nemotron-3-ultra.md:L327-L335 (fetched 2026-12-12) — Ultra: none, medium, high
     *
     * @return array<string, mixed>
     */
    private static function nvidia(string $model, ?string $effort): array
    {
        $m = \strtolower($model);
        if ($effort === null || !\str_starts_with($m, 'nvidia/nemotron')) {
            return [];
        }
        if ($effort === 'none') {
            return ['reasoning_effort' => 'none'];
        }
        $levels = match (true) {
            \str_contains($m, '-super') => ['low', 'high'],
            \str_contains($m, '-ultra') => ['medium', 'high'],
            default => [],
        };
        $level = $levels === [] ? null : Effort::clamp($effort, $levels);

        return $level !== null && \in_array($level, $levels, true) ? ['reasoning_effort' => $level] : [];
    }

    /**
     * GPT-OSS on Groq takes low, medium and high and refuses `default` (live, 2026-11-30: «`reasoning_effort` must be
     * one of `low`, `medium`, or `high`»); the other reasoning models of Groq take only `default`, as Hermes found.
     *
     * @return array<string, mixed>
     */
    private static function groq(string $model, ?string $effort): array
    {
        if ($effort === null || $effort === 'none') {
            return [];
        }

        return ['reasoning_effort' => \str_contains(\strtolower($model), 'gpt-oss') ? Effort::clamp($effort, self::THREE) : 'default'];
    }

    /**
     * ref: references/hermes-agent/agent/reasoning_effort.py@e96221fa:L84-L86 (DEEPSEEK_V4_EFFORTS) and L241-L263
     *      (thinking_toggle_extras, always_emit_toggle) — V3 is left alone
     *
     * @return array<string, mixed>
     */
    private static function deepseek(string $model, ?string $effort): array
    {
        $m = \strtolower($model);
        if (!(\str_starts_with($m, 'deepseek-v') && !\str_starts_with($m, 'deepseek-v3')) && $m !== 'deepseek-flash') {
            return [];
        }
        if ($effort === 'none') {
            return ['thinking' => ['type' => 'disabled']];
        }
        $levels = ['low', 'medium', 'high', 'max'];
        $level = $effort === null ? null : Effort::clamp($effort, $levels, ['xhigh' => 'max']);

        return ['thinking' => ['type' => 'enabled']] + ($level !== null && \in_array($level, $levels, true) ? ['reasoning_effort' => $level] : []);
    }

    /**
     * ref: references/hermes-agent/agent/reasoning_effort.py@e96221fa:L72-L81 (GLM52_EFFORTS, GLM53_EFFORTS)
     *
     * @return array<string, mixed>
     */
    private static function zai(string $model, ?string $effort): array
    {
        $m = \strtolower($model);
        $is53 = self::has($m, ['glm-5.3', 'glm-5-3', 'glm-5p3']);
        $is52 = $is53 || self::has($m, ['glm-5.2', 'glm-5-2', 'glm-5p2']);
        $thinking = \preg_match('/^glm-(\d+)(?:\.(\d+))?/', $m, $v) === 1 && [(int) $v[1], (int) ($v[2] ?? 0)] >= [4, 5];
        if (!$thinking && !$is52) {
            return [];
        }
        $out = [];
        if ($effort !== null) {
            $enabled = $effort !== 'none';
            if (!$enabled && $is53) {
                $enabled = true;
                $out['reasoning_effort'] = 'low';
            }
            $out['thinking'] = $enabled ? ['type' => 'enabled', 'clear_thinking' => false] : ['type' => 'disabled'];
        }
        if ($is52 && $effort !== null && $effort !== 'none') {
            [$levels, $floor] = $is53 ? [['low', 'medium', 'high', 'max'], 'low'] : [['high', 'max'], 'high'];
            $level = Effort::clamp($effort, $levels, ['xhigh' => 'max']);
            $out['reasoning_effort'] = $level !== null && \in_array($level, $levels, true) ? $level : $floor;
        }

        return $out;
    }

    /**
     * ref: references/hermes-agent/agent/reasoning_effort.py@e96221fa:L266-L280 (dashscope_preserve_thinking_extras)
     *
     * @return array<string, mixed>
     */
    private static function dashscope(string $model, ?string $effort): array
    {
        $m = \strtolower($model);
        if (self::has($m, ['qwen3.6', 'qwen3.7', 'qwen3.8', 'kimi-k2.6', 'kimi-k2.7'])) {
            return ['preserve_thinking' => true];
        }

        return \str_starts_with($m, 'glm-5') ? ['clear_thinking' => false] : [];
    }

    /** @param list<string> $tokens */
    private static function has(string $model, array $tokens): bool
    {
        foreach ($tokens as $token) {
            if (\str_contains($model, $token)) {
                return true;
            }
        }

        return false;
    }
}
