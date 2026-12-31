<?php

declare(strict_types=1);

namespace App\Payments\ReadModel;

use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\ClockInterface;

/**
 * How well renewals work across all teachers. Counts only: no teacher, student or payer.
 */
final class PilotFigures
{
    /** A renewal counts as quick when it is paid this many days after its code appeared. */
    public const QUICK_DAYS = 7;

    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * - teachers: with payments switched on;
     * - codes: asked for more than QUICK_DAYS ago, so that each had its full time (replaced ones left out);
     * - quick: of those, paid or settled within QUICK_DAYS; the bank's booking day counts, not the upload;
     * - automatic, by_teacher, waiting: payments the app credited, the teacher credited, nobody answered yet;
     * - undone: credits a teacher took back, each a possible wrong credit.
     *
     * @return array{teachers: int, codes: int, quick: int, automatic: int, by_teacher: int, waiting: int, undone: int}
     */
    public function current(): array
    {
        $figures = [
            'teachers' => $this->count('SELECT COUNT(*) FROM payment_profile WHERE enabled = 1'),
            'codes' => 0,
            'quick' => 0,
            'automatic' => $this->count("SELECT COUNT(*) FROM bank_payment WHERE status = 'credited' AND basis <> 'teacher'"),
            'by_teacher' => $this->count("SELECT COUNT(*) FROM bank_payment WHERE status = 'credited' AND basis = 'teacher'"),
            'waiting' => $this->count("SELECT COUNT(*) FROM bank_payment WHERE status = 'review'"),
            'undone' => $this->count("SELECT COUNT(*) FROM audit_event WHERE action = 'bank_payment.undone'"),
        ];

        $rows = $this->connection->iterateAssociative(
            "SELECT r.created_at, COALESCE(p.booked_on, r.closed_at) AS paid_at
             FROM pass_request r LEFT JOIN bank_payment p ON p.id = r.payment_id
             WHERE r.status <> 'replaced' AND r.created_at < :before",
            ['before' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->modify('-'.self::QUICK_DAYS.' days')->format('Y-m-d H:i:s')],
        );
        foreach ($rows as ['created_at' => $askedAt, 'paid_at' => $paidAt]) {
            \assert(\is_string($askedAt));
            ++$figures['codes'];
            if (\is_string($paidAt) && substr($paidAt, 0, 10) <= new \DateTimeImmutable($askedAt)->modify('+'.self::QUICK_DAYS.' days')->format('Y-m-d')) {
                ++$figures['quick'];
            }
        }

        return $figures;
    }

    private function count(string $sql): int
    {
        $count = $this->connection->fetchOne($sql);

        return is_numeric($count) ? (int) $count : 0;
    }
}
