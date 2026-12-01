<?php

declare(strict_types=1);

namespace Mercurius\Llm;

/**
 * A failed model call.
 *
 * The message contains the provider's error text (truncated) and never the API key or the request body.
 */
final class LlmException extends \RuntimeException
{
    public function __construct(
        public readonly ErrorKind $kind,
        string $message,
        /** HTTP status (or the code of a mid-stream error), when known. */
        public readonly ?int $status = null,
        /** Seconds the provider asked to wait before retrying, when it said so. */
        public readonly ?float $retryAfter = null,
        ?\Throwable $previous = null,
        /**
         * Unix time a used-up limit window reopens, when the provider named it. Such a limit is not a throttle: a
         * retry before that time fails the same way, so the caller decides what to do, not the retry loop.
         */
        public readonly ?int $resetsAt = null,
        /** Provider-side id of the failed request, for support; null when the provider sent none. */
        public readonly ?string $requestId = null,
    ) {
        parent::__construct($message, $status ?? 0, $previous);
    }

    public function retryable(): bool
    {
        return $this->kind->retryable();
    }

    /**
     * Whether a subscription refused because its plan does not include the model (Kimi Code: "Your current subscription
     * does not have access to …"); a window outside the plan, which depends on the length of a request, is not that.
     *
     * GitHub Copilot lists models its plan then refuses with a 400 "The requested model is not supported" (Copilot Free):
     * that model is outside the plan too.
     *
     * spec: packages/llm/BRIEF.md#moonshot-и-kimi-code
     * spec: packages/llm/BRIEF.md#github-copilot
     *
     * ref: references/hermes-labs-plugins/github-copilot/copilot/credentials.py@9ab596a:L565-L570
     *      (_STALE_CREDENTIAL_MARKERS) — the words of the refusal; Hermes takes them for a stale token and exchanges it
     *      again, here the token is fresh (other models of the plan answer with it), so the model is the one refused
     */
    public function modelOutsidePlan(): bool
    {
        if ($this->status === 400) {
            $lower = \strtolower($this->getMessage());

            return \str_contains($lower, 'the requested model is not supported') || \str_contains($lower, 'model_not_supported');
        }

        return $this->status === 403 && OpenRouter\ErrorClassifier::modelOutsidePlan($this->getMessage());
    }
}
