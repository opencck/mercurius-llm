<?php

declare(strict_types=1);

namespace Mercurius\Llm\ModelCatalog;

use Mercurius\Llm\OpenRouter\Json;

/**
 * The models of a GitHub Copilot account (`GET /models` of its API): the chat models only — `capabilities.type` chat,
 * an endpoint of chat, not hidden from the picker; the window, whether they read images and call tools. A plan pays
 * for them: no price per token.
 *
 * spec: packages/llm/BRIEF.md#github-copilot
 *
 * ref: references/hermes-labs-plugins/github-copilot/copilot/catalog.py@9ab596a:L125-L163
 *      (_copilot_catalog_item_is_text_model, _copilot_text_models) and L270-L276 — the window from
 *      `max_context_window_tokens`, else `max_prompt_tokens`
 */
final class CopilotCatalog
{
    private const CHAT_ENDPOINTS = ['/chat/completions', '/responses', '/v1/messages'];

    /**
     * @param array<array-key, mixed> $data a decoded answer of `/models`
     * @return list<ModelInfo>
     */
    public static function parse(array $data): array
    {
        $models = [];
        $seen = [];
        foreach (Json::objects($data, 'data') as $item) {
            $id = Json::string($item, 'id') ?? '';
            if ($id === '' || isset($seen[$id]) || ($item['model_picker_enabled'] ?? true) === false) {
                continue;
            }
            $capabilities = Json::object($item, 'capabilities');
            $type = \strtolower(Json::string($capabilities, 'type') ?? 'chat');
            /** @var mixed $listed */
            $listed = $item['supported_endpoints'] ?? null;
            $endpoints = \is_array($listed) ? \array_values(\array_filter($listed, 'is_string')) : [];
            if ($type !== 'chat' || ($endpoints !== [] && \array_intersect($endpoints, self::CHAT_ENDPOINTS) === [])) {
                continue;
            }
            $seen[$id] = true;
            $limits = Json::object($capabilities, 'limits');
            $supports = Json::object($capabilities, 'supports');
            $models[] = new ModelInfo(
                $id,
                Json::string($item, 'name') ?? $id,
                Json::int($limits, 'max_context_window_tokens') ?? Json::int($limits, 'max_prompt_tokens') ?? CompatibleCatalog::UNKNOWN_WINDOW,
                0.0,
                0.0,
                ($supports['vision'] ?? false) === true ? ['text', 'image'] : ['text'],
                ['text'],
                ($supports['tool_calls'] ?? true) === false ? [] : ['tools', 'tool_choice'],
                Json::int($limits, 'max_output_tokens'),
                0.0,
                0.0,
            );
        }

        return $models;
    }
}
