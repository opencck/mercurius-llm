<?php

declare(strict_types=1);

namespace Mercurius\Llm\Compatible;

/**
 * A provider that speaks OpenAI-compatible Chat Completions, as data: where it lives, which setting holds its key,
 * how its body differs, where its list of models is.
 *
 * spec: packages/llm/BRIEF.md#совместимые-провайдеры
 *
 * ref: references/hermes-agent/providers/base.py@e96221fa:L140-L171 (ProviderProfile: name, env_vars, base_url,
 *      models_url, supports_model_listing) — the same identity and endpoints; aliases live in the table of names
 */
final class Preset
{
    /**
     * @param non-empty-string $name the provider, as in {@see \Mercurius\Llm\Provider\Providers}
     * @param non-empty-string $keyEnv the setting with the key
     * @param list<non-empty-string> $urls the known addresses, the default first; the key goes to no other
     * @param ?non-empty-string $baseUrlEnv the setting that picks one of the addresses
     * @param ?non-empty-string $hostPattern another address is accepted when its host matches (an address of a workspace)
     * @param ?non-empty-string $modelsPath the list of models, under the address; null — the provider lists none
     * @param list<non-empty-string> $staticModels the models when there is no list, or the list refuses the key
     * @param ?non-empty-string $referenceAuthor the author of a bare id in the OpenRouter catalog (`deepseek` for
     *        `deepseek-v4-pro`)
     * @param ?non-empty-string $skipPattern ids of the list no category takes, when the list says nothing of what a
     *        model does (detectors, solvers, translation)
     * @param ?non-empty-string $referenceTrim the end of an id the OpenRouter catalog leaves out (a size:
     *        `-120b-a12b`)
     * @param array<non-empty-string, string> $headers headers the provider wants besides the name of the agent; they
     *        go to the addresses of the preset only
     * @param bool $free the provider charges nothing for a call: the catalog prices are zero, not those of OpenRouter
     * @param bool $keepsModelName the provider answers with an inner name of its deployment: the response keeps the
     *        name the model was called by, so its accounting meets the lists and the catalog
     */
    public function __construct(
        public readonly string $name,
        public readonly string $keyEnv,
        public readonly array $urls,
        public readonly Wire $wire = new Wire(),
        public readonly ?string $baseUrlEnv = null,
        public readonly ?string $hostPattern = null,
        public readonly ?string $modelsPath = '/models',
        public readonly array $staticModels = [],
        public readonly ?string $referenceAuthor = null,
        public readonly ?string $skipPattern = null,
        public readonly ?string $referenceTrim = null,
        public readonly array $headers = [],
        public readonly bool $free = false,
        public readonly bool $keepsModelName = false,
    ) {
        if ($urls === []) {
            throw new \InvalidArgumentException('A preset needs an address');
        }
    }

    /**
     * The address to call: the default, one of the known ones, or one whose host matches the pattern. A different
     * address is refused, since the key would go there.
     *
     * @throws \InvalidArgumentException
     */
    public function address(?string $baseUrl = null): string
    {
        $baseUrl = $baseUrl === null || \trim($baseUrl) === '' ? $this->urls[0] : \rtrim(\trim($baseUrl), '/');
        if (\in_array($baseUrl, $this->urls, true)) {
            return $baseUrl;
        }
        $parts = \parse_url($baseUrl);
        if ($this->hostPattern !== null && \is_array($parts) && ($parts['scheme'] ?? '') === 'https'
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['port']) && !isset($parts['query'])
            && !isset($parts['fragment']) && \preg_match($this->hostPattern, $parts['host'] ?? '') === 1) {
            return $baseUrl;
        }

        throw new \InvalidArgumentException(\sprintf('Unknown address of %s: %s expected', $this->name, \implode(' or ', $this->urls)));
    }
}
