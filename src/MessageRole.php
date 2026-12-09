<?php

declare(strict_types=1);

namespace Mercurius\Llm;

/**
 * The role of a message: who wrote it in a conversation (not the role of a model, not the role of a member).
 *
 * spec: packages/llm/BRIEF.md#как-устроено
 */
enum MessageRole: string
{
    case System = 'system';
    case User = 'user';
    case Assistant = 'assistant';
    case Tool = 'tool';
}
