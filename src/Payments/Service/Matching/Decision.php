<?php

declare(strict_types=1);

namespace App\Payments\Service\Matching;

use App\Payments\Entity\MatchBasis;
use App\Payments\Entity\ReviewReason;

/**
 * What one statement line does. `credits` pairs a seat with the request to pay; a null request asks
 * for a new one (an advance payment with the code of an earlier pass).
 */
final readonly class Decision
{
    /**
     * @param list<array{Seat, RequestFacts|null}> $credits
     */
    private function __construct(
        public DecisionKind $kind,
        public array $credits = [],
        public ?MatchBasis $basis = null,
        public ?ReviewReason $reason = null,
        public ?Seat $suggestion = null,
    ) {
    }

    /**
     * @param list<array{Seat, RequestFacts|null}> $credits
     */
    public static function credit(MatchBasis $basis, array $credits): self
    {
        return new self(DecisionKind::Credit, $credits, $basis);
    }

    public static function review(ReviewReason $reason, ?Seat $suggestion = null): self
    {
        return new self(DecisionKind::Review, reason: $reason, suggestion: $suggestion);
    }

    public static function alreadyImported(): self
    {
        return new self(DecisionKind::AlreadyImported);
    }

    /** Nothing to do with passes; not stored. */
    public static function other(): self
    {
        return new self(DecisionKind::Other);
    }
}
