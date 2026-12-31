<?php

declare(strict_types=1);

namespace App\Payments\Service;

use App\Payments\Service\Code\PaymentCode;
use Symfony\Component\Uid\Uuid;

/**
 * The next pass as the student sees it: public facts only (the label, not the name).
 */
final readonly class PassOffer
{
    /**
     * @param string           $token  the capability of the public payment page of this request (`/p/{token}`)
     * @param PaymentCode|null $code   null when nothing is due
     * @param bool             $isPaid the request is paid or settled: show "thank you", not the code
     */
    public function __construct(
        public Uuid $requestId,
        public string $token,
        public string $teacherName,
        public string $courseName,
        public string $studentLabel,
        public int $lessons,
        public ?PaymentCode $code,
        public bool $isPaid,
    ) {
    }
}
