<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\Facts;

/**
 * Thrown by Fact::fromArray() with every problem found. The message is the
 * English text ("id: problem; problem"); problems holds them for translation.
 */
final class InvalidFact extends \InvalidArgumentException
{
    /**
     * @param list<FactProblem> $problems
     */
    public function __construct(public readonly ?string $factId, public readonly array $problems)
    {
        parent::__construct(
            ($factId !== null ? $factId . ': ' : '')
            . implode('; ', array_map(static fn (FactProblem $problem): string => $problem->message(), $problems))
        );
    }
}
