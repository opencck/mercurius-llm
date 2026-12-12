<?php

declare(strict_types=1);

namespace Mercurius\Llm\Nvidia;

use Mercurius\Llm\Usage;

/** The passages of one request from the most relevant: the index of a passage and its score (a logit). */
final class Ranking
{
    /** @var list<array{int, float}> */
    public readonly array $order;

    /** @param list<array{int, float}> $order */
    public function __construct(array $order, public readonly Usage $usage, public readonly string $model)
    {
        $this->order = $order;
    }
}
