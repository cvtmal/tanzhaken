<?php

declare(strict_types=1);

namespace App\Payments\Service;

final readonly class PassPrice
{
    /**
     * @param int $amount cents
     */
    public function __construct(
        public int $lessons,
        public int $amount,
        public string $currency,
    ) {
    }
}
