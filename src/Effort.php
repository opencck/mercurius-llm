<?php

declare(strict_types=1);

namespace Mercurius\Llm;

/**
 * The ladder of reasoning efforts and how a requested one lands on the levels a provider accepts.
 *
 * ref: references/hermes-agent/agent/reasoning_effort.py@e96221fa:L22-L24 (EFFORT_LADDER), L127-L157 (clamp_effort) —
 *      a vendor's mapping first; a supported level as is; otherwise the nearest weaker level, so a clamp never costs
 *      more; nothing weaker — the weakest supported. `none` is never where an enabled request lands.
 */
final class Effort
{
    public const LADDER = ['none', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max'];

    /**
     * @param list<string> $supported levels the wire accepts; empty — unknown, the request passes as is
     * @param array<string, string> $overrides a vendor's own mapping, e.g. Kimi K3 medium → high
     */
    public static function clamp(?string $effort, array $supported, array $overrides = []): ?string
    {
        $requested = \strtolower(\trim((string) $effort));
        if ($requested === '' || $supported === []) {
            return $effort;
        }
        $known = \array_values(\array_filter($supported, static fn (string $l): bool => \in_array($l, self::LADDER, true)));
        if ($known === [] || \in_array($requested, $known, true)) {
            return $requested;
        }
        if (isset($overrides[$requested]) && \in_array($overrides[$requested], $known, true)) {
            return $overrides[$requested];
        }
        $index = \array_search($requested, self::LADDER, true);
        if ($index === false) {
            return $effort;
        }
        $candidates = \array_values(\array_filter($known, static fn (string $l): bool => $l !== 'none'));
        if ($candidates === []) {
            return $effort;
        }
        $below = \array_values(\array_filter($candidates, static fn (string $l): bool => \array_search($l, self::LADDER, true) < $index));
        $rank = static fn (string $l): int => (int) \array_search($l, self::LADDER, true);
        if ($below !== []) {
            \usort($below, static fn (string $a, string $b): int => $rank($b) <=> $rank($a));

            return $below[0];
        }
        \usort($candidates, static fn (string $a, string $b): int => $rank($a) <=> $rank($b));

        return $candidates[0];
    }
}
