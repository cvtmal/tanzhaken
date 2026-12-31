<?php

declare(strict_types=1);

namespace App\Payments\Form;

use App\Credits\Form\GrantData;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * One course's own pass; a field left empty means "as usual".
 */
final class CoursePriceData
{
    #[Assert\Range(notInRangeMessage: 'payments.settings.lessons.out_of_range', min: 1, max: GrantData::OTHER_MAX)]
    public ?int $lessons = null;

    public ?string $price = null;

    public function __construct(
        public readonly string $courseName,
    ) {
    }

    #[Assert\Callback]
    public function validatePrice(ExecutionContextInterface $context): void
    {
        if (null !== $this->price && '' !== $this->price && null === Price::cents($this->price)) {
            $context->buildViolation('payments.settings.price.invalid')->atPath('price')->addViolation();
        }
    }
}
