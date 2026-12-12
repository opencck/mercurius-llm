<?php

declare(strict_types=1);

namespace Mercurius\Llm\Compatible;

use Mercurius\Llm\Effort;

/**
 * What a provider speaking OpenAI-compatible Chat Completions wants in the body, as data: how the effort goes, which
 * field carries the reasoning of a turn back, whether a temperature is taken. A vendor whose rules are not data has a
 * hook that builds its fields itself.
 *
 * spec: packages/llm/BRIEF.md#совместимые-провайдеры
 *
 * ref: references/hermes-agent/providers/base.py@e96221fa:L253-L262 (fixed_temperature, default_max_tokens) and
 *      L364 (build_api_kwargs_extras) — the quirks of a request kept in the profile
 * ref: references/hermes-agent/agent/message_sanitization.py@e96221fa:L715-L750 (_REASONING_ECHO_RULES,
 *      _REASONING_CARRIER_ROUTES) — which field a route reads the reasoning from, and where a turn with tool calls
 *      without it is refused
 */
final class Wire
{
    /** The reasoning of a turn does not go back: strict schemas refuse an unknown field. */
    public const CARRIER_NONE = 'none';
    /** `reasoning_content` goes back when there is some. */
    public const CARRIER_CONTENT = 'content';
    /** `reasoning_content` must go back on a turn with tool calls: a space stands in when there is none. */
    public const CARRIER_PADDED = 'padded';

    /** `reasoning_effort` at the top of the body. */
    public const EFFORT_FIELD = 'field';
    /** `reasoning: {effort}`, the shape of OpenRouter and the gateways that copy it. */
    public const EFFORT_OBJECT = 'object';

    /**
     * @param self::CARRIER_* $carrier
     * @param list<string> $efforts the levels the wire takes; empty — no effort is sent
     * @param array<string, string> $overrides the vendor's own rounding, e.g. xhigh → max
     * @param self::EFFORT_* $effortShape
     * @param bool $offAsNone `none` turns reasoning off with `reasoning_effort: none`; otherwise it is left out
     * @param ?string $defaultEffort the level sent when the caller sets none (a wire whose default is too weak)
     * @param int $reasoningFloor the reasoning is billed against the ceiling: a smaller ceiling is raised to this
     * @param (\Closure(string, ?string): array<string, mixed>)|null $extras builds the reasoning fields itself from the
     *        model and the requested effort; the generic effort is then not sent
     * @param ?float $rateLimitWait seconds a model stays closed after a 429 that names no time: the error carries
     *        them, so a retry does not come at once and the caller may go to another model
     */
    public function __construct(
        public readonly string $carrier = self::CARRIER_CONTENT,
        public readonly array $efforts = [],
        public readonly array $overrides = [],
        public readonly string $effortShape = self::EFFORT_FIELD,
        public readonly bool $offAsNone = false,
        public readonly ?string $defaultEffort = null,
        public readonly bool $temperature = true,
        public readonly int $reasoningFloor = 0,
        public readonly ?\Closure $extras = null,
        public readonly ?float $rateLimitWait = null,
    ) {
    }

    /**
     * The fields of the effort for one request.
     *
     * @return array<string, mixed>
     */
    public function reasoning(string $model, ?string $effort): array
    {
        if ($this->extras !== null) {
            return ($this->extras)($model, $effort);
        }
        $effort ??= $this->defaultEffort;
        if ($effort === null || $this->efforts === []) {
            return [];
        }
        if ($effort === 'none') {
            return $this->offAsNone ? ['reasoning_effort' => 'none'] : [];
        }
        $level = Effort::clamp($effort, $this->efforts, $this->overrides);
        if ($level === null || $level === 'none') {
            return [];
        }

        return $this->effortShape === self::EFFORT_OBJECT ? ['reasoning' => ['effort' => $level]] : ['reasoning_effort' => $level];
    }
}
