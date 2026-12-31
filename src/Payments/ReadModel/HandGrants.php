<?php

declare(strict_types=1);

namespace App\Payments\ReadModel;

use App\Account\Entity\Teacher;
use App\Payments\Entity\PassRequest;
use Doctrine\DBAL\Connection;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Passes the teacher added by hand after a student was asked to pay. Money that arrives then may be
 * for the pass that is already there, so nothing may be credited without asking.
 *
 * Both ids are UUIDv7: their order is the order in which the rows were written, whatever effective
 * date the teacher typed. A grant made by this module is linked from pass_request.
 */
final class HandGrants
{
    private const WHERE = ' g.voided_at IS NULL AND g.id > r.id'
        .' AND NOT EXISTS (SELECT 1 FROM pass_request linked WHERE linked.credit_grant_id = g.id)';

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function existsSince(PassRequest $request): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM pass_request r INNER JOIN credit_grant g ON g.enrollment_id = r.enrollment_id WHERE r.id = :request AND'.self::WHERE.' LIMIT 1',
            ['request' => $request->getId()],
            ['request' => UuidType::NAME],
        );
    }

    /**
     * The first hand-made grant after the request; null when there is none.
     */
    public function firstSince(PassRequest $request): ?Uuid
    {
        $id = $this->connection->fetchOne(
            'SELECT g.id FROM pass_request r INNER JOIN credit_grant g ON g.enrollment_id = r.enrollment_id WHERE r.id = :request AND'.self::WHERE.' ORDER BY g.id LIMIT 1',
            ['request' => $request->getId()],
            ['request' => UuidType::NAME],
        );

        return \is_string($id) ? Uuid::fromBinary($id) : null;
    }

    /**
     * The requests of the teacher with a hand-made grant after them.
     *
     * @return array<string, true> keyed by request id (RFC 4122)
     */
    public function requestsWithOne(Teacher $teacher): array
    {
        $ids = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT r.id FROM pass_request r'
            .' INNER JOIN enrollment e ON e.id = r.enrollment_id INNER JOIN course c ON c.id = e.course_id'
            .' INNER JOIN credit_grant g ON g.enrollment_id = r.enrollment_id'
            .' WHERE c.teacher_id = :teacher AND'.self::WHERE,
            ['teacher' => $teacher->getId()],
            ['teacher' => UuidType::NAME],
        );
        $found = [];
        foreach ($ids as $id) {
            $found[Uuid::fromBinary((string) $id)->toRfc4122()] = true;
        }

        return $found;
    }

    /**
     * When each enrollment of the teacher got its last pass, by hand or paid.
     *
     * @return array<string, \DateTimeImmutable> keyed by enrollment id (RFC 4122)
     */
    public function lastAdded(Teacher $teacher): array
    {
        $rows = $this->connection->executeQuery(
            'SELECT g.enrollment_id, MAX(g.granted_at) FROM credit_grant g'
            .' INNER JOIN enrollment e ON e.id = g.enrollment_id INNER JOIN course c ON c.id = e.course_id'
            .' WHERE c.teacher_id = :teacher AND g.voided_at IS NULL GROUP BY g.enrollment_id',
            ['teacher' => $teacher->getId()],
            ['teacher' => UuidType::NAME],
        );
        $last = [];
        foreach ($rows->iterateNumeric() as [$id, $at]) {
            $last[Uuid::fromBinary((string) $id)->toRfc4122()] = new \DateTimeImmutable((string) $at, new \DateTimeZone('UTC'));
        }

        return $last;
    }
}
