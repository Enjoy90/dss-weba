<?php

namespace App\Services\Customers;

/**
 * The category of one customer on one day: the order history it was worked out from, the calculated category,
 * and the manual override if there is one (PRD 7.10).
 */
final class CustomerCategory
{
    public function __construct(
        public readonly int $orders,
        public readonly int $pairs,
        public readonly int $orderScore,
        public readonly int $pairScore,
        public readonly int $calculated,
        public readonly ?int $override,
        public readonly ?string $overrideReason,
    ) {}

    /**
     * The category used for criterion C2: the override when there is one, otherwise the calculated one.
     */
    public function level(): int
    {
        return $this->override ?? $this->calculated;
    }

    public function isOverridden(): bool
    {
        return $this->override !== null;
    }
}
