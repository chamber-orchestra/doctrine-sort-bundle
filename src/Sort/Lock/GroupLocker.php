<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\DoctrineSortBundle\Sort\Lock;

use ChamberOrchestra\DoctrineSortBundle\Exception\RuntimeException;
use ChamberOrchestra\DoctrineSortBundle\Sort\Util\Utils;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\Mapping\MappingException;

/**
 * Serialises concurrent position changes of one sort group with PostgreSQL transaction-level
 * advisory locks. The locks are released by the caller's COMMIT/ROLLBACK, so they cover reading
 * MAX/ranges, calculation, writing and commit. Only effective when the caller has already opened
 * the transaction (EntityManager::wrapInTransaction()); a flush outside a transaction cannot be
 * protected, because Doctrine begins its own transaction after onFlush has read the positions.
 */
class GroupLocker
{
    /**
     * @param iterable<array{0: string, 1: string, 2: array<string, mixed>}> $groups [table, sort field, condition]
     */
    public function lock(EntityManagerInterface $em, iterable $groups): void
    {
        $connection = $em->getConnection();
        if (!$connection->isTransactionActive() || !$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            return;
        }

        $objectKey = $this->objectKey($em);
        $keys = [];
        foreach ($groups as [$table, $field, $condition]) {
            $name = \sprintf('chamber_sort:%s:%s:%s', $table, $field, Utils::hash($condition, $objectKey));
            /** @var array{1: int} $unpacked */
            $unpacked = \unpack('q', \substr(\hash('xxh128', $name, true), 0, 8));
            $keys[$unpacked[1]] = true;
        }
        if ([] === $keys) {
            return;
        }

        $this->assertReadCommitted($connection);

        // one global order for every process, otherwise two transactions touching two groups deadlock
        \ksort($keys, \SORT_NUMERIC);
        foreach (\array_keys($keys) as $key) {
            $connection->executeQuery('SELECT pg_advisory_xact_lock(?)', [$key], [ParameterType::INTEGER]);
        }
    }

    private function assertReadCommitted(Connection $connection): void
    {
        $level = $connection->fetchOne('SHOW transaction_isolation');
        $level = \is_string($level) ? \strtolower($level) : '';
        if ('read committed' !== $level) {
            throw new RuntimeException(\sprintf('Sort groups can be locked only in READ COMMITTED transactions, got "%s": the snapshot would be taken before the lock is granted.', $level));
        }
    }

    /**
     * @return \Closure(object): string
     */
    private function objectKey(EntityManagerInterface $em): \Closure
    {
        return static function (object $object) use ($em): string {
            // resolves proxies to the real class; an unmapped object has no cross-process identity, so no lock key either
            try {
                $meta = $em->getClassMetadata($object::class);
            } catch (MappingException $e) {
                throw new RuntimeException(\sprintf('Cannot lock a sort group keyed by "%s": it is not a managed entity.', $object::class), 0, $e);
            }
            $id = $em->getUnitOfWork()->getSingleIdentifierValue($object);

            // an entity without an identifier yet is invisible to other processes
            return null === $id
                ? 'new:'.\spl_object_id($object)
                : $meta->rootEntityName.'#'.($id instanceof \Stringable || \is_scalar($id) ? (string) $id : \serialize($id));
        };
    }
}
