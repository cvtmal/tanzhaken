<?php

declare(strict_types=1);

namespace App\Payments\Service\Code;

enum CodeScheme: string
{
    /** Swiss Payment Standards, QR-bill: accounts in Switzerland and Liechtenstein. */
    case SwissQrBill = 'swiss';
    /** EPC069-12 "GiroCode": SEPA credit transfer in EUR. */
    case GiroCode = 'epc';
}
