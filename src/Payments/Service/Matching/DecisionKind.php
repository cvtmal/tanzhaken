<?php

declare(strict_types=1);

namespace App\Payments\Service\Matching;

enum DecisionKind
{
    case Credit;
    case Review;
    case AlreadyImported;
    case Other;
}
