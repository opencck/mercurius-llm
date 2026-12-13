<?php

declare(strict_types=1);

namespace Mercurius\Llm\Provider;

/**
 * Who pays for a call of a provider's model and how.
 *
 * spec: packages/llm/BRIEF.md#имена-провайдеров
 */
enum Billing: string
{
    /** Every call costs money: the price comes from the catalog or from the answer. */
    case Metered = 'metered';
    /** A subscription or a plan paid ahead: a call costs nothing, but windows and quotas apply. */
    case Subscription = 'subscription';
    /**
     * Free access with limits of the provider (the NVIDIA API catalog for members of its Developer Program): a call
     * costs nothing, the limit is the rate, and the terms of the provider say what it may serve.
     */
    case Free = 'free';
    /** The owner's own hardware: a call costs nothing, memory and speed are the limit. */
    case Local = 'local';
    /** The owner says how it is paid (an own address, a provider of an MCP server); unknown until said. */
    case Owner = 'owner';
}
