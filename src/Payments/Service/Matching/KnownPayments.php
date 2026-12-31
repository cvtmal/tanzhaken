<?php

declare(strict_types=1);

namespace App\Payments\Service\Matching;

use App\Account\Entity\Teacher;
use App\Payments\Entity\BankPaymentStatus;
use App\Payments\Entity\ReviewReason;
use App\Payments\Service\Statement\StatementLine;
use Doctrine\DBAL\Connection;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * The stored payments an uploaded file may contain again, or take back.
 */
final class KnownPayments
{
    /** A debit can be returned for 13 months. */
    private const DAYS_AROUND = 400;

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * @param array<int, StatementLine> $lines of the file
     *
     * @return list<KnownPayment> those with an amount of the file, in or out, oldest first
     */
    public function of(Teacher $teacher, array $lines): array
    {
        if ([] === $lines) {
            return [];
        }
        $days = array_map(static fn (StatementLine $line): string => $line->bookedOn->format('Y-m-d'), $lines);
        $utc = new \DateTimeZone('UTC');
        $rows = $this->connection->executeQuery(
            'SELECT p.id, p.booked_on, p.amount, p.currency, p.payer_name, p.payer_iban, p.text, p.bank_reference, p.fingerprint, p.occurrence, p.status, p.reason, i.format
             FROM bank_payment p INNER JOIN statement_import i ON i.id = p.import_id
             WHERE p.teacher_id = :teacher AND p.booked_on BETWEEN :from AND :to ORDER BY p.id',
            [
                'teacher' => $teacher->getId(),
                'from' => (new \DateTimeImmutable(min($days), $utc))->modify('-'.self::DAYS_AROUND.' days')->format('Y-m-d'),
                'to' => (new \DateTimeImmutable(max($days), $utc))->modify('+'.self::DAYS_AROUND.' days')->format('Y-m-d'),
            ],
            ['teacher' => UuidType::NAME],
        );

        $amounts = [];
        foreach ($lines as $line) {
            $amounts[abs($line->amount)] = true;
        }
        $known = [];
        foreach ($rows->iterateAssociative() as $row) {
            if (isset($amounts[abs((int) $row['amount'])])) {
                $known[] = new KnownPayment(
                    Uuid::fromBinary((string) $row['id'])->toRfc4122(), new \DateTimeImmutable((string) $row['booked_on'], $utc), (int) $row['amount'], (string) $row['currency'],
                    $row['payer_name'], $row['payer_iban'], (string) $row['text'], $row['bank_reference'], (string) $row['fingerprint'], (int) $row['occurrence'],
                    BankPaymentStatus::from((string) $row['status']), (string) $row['format'],
                    BankPaymentStatus::Dismissed->value === $row['status'] && ReviewReason::Returned->value === $row['reason'],
                );
            }
        }

        return $known;
    }
}
