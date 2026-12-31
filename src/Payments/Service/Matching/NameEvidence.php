<?php

declare(strict_types=1);

namespace App\Payments\Service\Matching;

/**
 * How a statement line names a student.
 */
enum NameEvidence
{
    /** First and family name side by side in the text. */
    case Text;
    /** The first name in the text and the family name of the payer. */
    case Child;
    /** The student is the payer, or one of two on a joint account: who paid, not for whom. */
    case Payer;
    /** The words are there but may mean something else: never enough for a credit. */
    case Weak;
}
