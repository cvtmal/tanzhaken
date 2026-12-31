<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement;

use App\Payments\Exception\UnreadableStatement;

/**
 * Reads an uploaded statement file of any supported kind. The content decides, never the file name.
 */
final class StatementReader
{
    /**
     * @throws UnreadableStatement
     */
    public function read(string $bytes): ParsedStatement
    {
        throw new UnreadableStatement(UnreadableStatement::UNKNOWN_FORMAT, (string) \strlen($bytes));
    }
}
