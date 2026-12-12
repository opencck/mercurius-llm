<?php

declare(strict_types=1);

namespace Mercurius\Llm\Nvidia;

use Mercurius\Llm\Usage;

/** The vectors of the texts of one request, in the order of the texts. */
final class Embeddings
{
    /** @var list<list<float>> */
    public readonly array $vectors;

    /** @param list<list<float>> $vectors */
    public function __construct(array $vectors, public readonly Usage $usage, public readonly string $model)
    {
        $this->vectors = $vectors;
    }
}
