<?php

declare(strict_types=1);

namespace App\Payments\Service;

use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Throttles the public payment page (config/packages/rate_limiter_payments.yaml).
 */
final class PaymentThrottle
{
    public function __construct(
        private readonly RateLimiterFactoryInterface $paymentsIpLimiter,
    ) {
    }

    /**
     * Null when the request may proceed, else the moment the client may retry.
     */
    public function allowIp(string $ip): ?\DateTimeImmutable
    {
        $limit = $this->paymentsIpLimiter->create($ip)->consume(1);

        return $limit->isAccepted() ? null : $limit->getRetryAfter();
    }
}
