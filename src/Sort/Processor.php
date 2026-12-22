<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\DoctrineSortBundle\Sort;

use ChamberOrchestra\DoctrineSortBundle\Exception\RuntimeException;
use ChamberOrchestra\DoctrineSortBundle\Sort\Orm\ChangeSet;
use ChamberOrchestra\DoctrineSortBundle\Sort\Orm\Pair;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\ClassMetadata;
use Ds\Seq;

readonly class Processor
{
    /**
     * @param Seq<Pair> $vector
     */
    public function setCorrectOrder(EntityManagerInterface $em, ChangeSet $set, Seq $vector): void
    {
        if ($vector->isEmpty()) {
            return;
        }

        $uow = $em->getUnitOfWork();
        $meta = $set->getClassMetadata();
        $field = $set->getConfiguration()->getSortField();
        $idField = $meta->getIdentifier()[0];

        if ($set->getConfiguration()->isBulk() && $this->canBulkUpdate($em, $meta, $idField)) {
            [$vector, $bulk] = $this->splitBulk($em, $meta, $vector);
            $this->bulkUpdate($em, $meta, $field, $idField, $bulk);
            if ($vector->isEmpty()) {
                return;
            }
        }

        $entities = $this->loadEntities($em, $meta, $idField, $field, $vector);

        /** @var Pair $pair */
        foreach ($vector as $pair) {
            if (!isset($entities[$pair->id])) {
                throw new RuntimeException(\sprintf('Could not find entity %s with id %s', $meta->getName(), $pair->id));
            }

            $entity = $entities[$pair->id];

            $meta->setFieldValue($entity, $field, $pair->order);
            $uow->recomputeSingleEntityChangeSet($meta, $entity);
        }
    }

    /**
     * Bulk statements are written in onFlush, i.e. before Doctrine opens its own transaction, so they are
     * safe only inside a transaction opened by the caller. They bypass the UnitOfWork, so they are used
     * only when nothing could observe the skipped entity updates.
     *
     * @param ClassMetadata<object> $meta
     */
    private function canBulkUpdate(EntityManagerInterface $em, ClassMetadata $meta, string $idField): bool
    {
        if (!$em->getConnection()->isTransactionActive()
            || !$meta->isInheritanceTypeNone()
            || $meta->isVersioned
            || null !== $meta->cache
            || null === $meta->getTypeOfField($idField)
        ) {
            return false;
        }

        foreach ([Events::preUpdate, Events::postUpdate] as $event) {
            if ($meta->hasLifecycleCallbacks($event) || isset($meta->entityListeners[$event]) || $em->getEventManager()->hasListeners($event)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Pairs of entities the UnitOfWork already schedules (inserts, explicit changes) stay on the entity path.
     *
     * @param ClassMetadata<object> $meta
     * @param Seq<Pair>             $vector
     *
     * @return array{0: Seq<Pair>, 1: list<Pair>}
     */
    private function splitBulk(EntityManagerInterface $em, ClassMetadata $meta, Seq $vector): array
    {
        $uow = $em->getUnitOfWork();
        /** @var Seq<Pair> $entityPairs */
        $entityPairs = new Seq();
        $bulk = [];
        /** @var Pair $pair */
        foreach ($vector as $pair) {
            $entity = $uow->tryGetById($pair->id, $meta->rootEntityName);
            if (false !== $entity && $uow->isEntityScheduled($entity)) {
                $entityPairs->push($pair);
            } else {
                $bulk[] = $pair;
            }
        }

        return [$entityPairs, $bulk];
    }

    /**
     * @param ClassMetadata<object> $meta
     * @param list<Pair>            $pairs
     */
    private function bulkUpdate(EntityManagerInterface $em, ClassMetadata $meta, string $field, string $idField, array $pairs): void
    {
        $connection = $em->getConnection();
        $platform = $connection->getDatabasePlatform();
        $quote = $em->getConfiguration()->getQuoteStrategy();
        $table = $quote->getTableName($meta, $platform);
        $column = $quote->getColumnName($field, $meta, $platform);
        $idColumn = $quote->getColumnName($idField, $meta, $platform);
        $idType = (string) $meta->getTypeOfField($idField);
        $uow = $em->getUnitOfWork();

        foreach (\array_chunk($pairs, 500) as $chunk) {
            $cases = '';
            $ids = [];
            foreach ($chunk as $pair) {
                $cases .= \sprintf(' WHEN ? THEN %d', $pair->order); // int, not user input
                $ids[] = $pair->id;
            }
            $placeholders = \implode(',', \array_fill(0, \count($ids), '?'));
            $connection->executeStatement(
                \sprintf('UPDATE %s SET %s = CASE %s%s END WHERE %s IN (%s)', $table, $column, $idColumn, $cases, $idColumn, $placeholders),
                [...$ids, ...$ids],
                \array_fill(0, \count($ids) * 2, $idType),
            );

            foreach ($chunk as $pair) {
                // keep managed instances in step with the rows, without marking them dirty
                if (false !== $entity = $uow->tryGetById($pair->id, $meta->rootEntityName)) {
                    $meta->setFieldValue($entity, $field, $pair->order);
                    $uow->setOriginalEntityProperty(\spl_object_id($entity), $field, $pair->order);
                }
            }
        }
    }

    /**
     * @param Seq<Pair> $vector
     *
     * @return array<int|string, object>
     */
    private function loadEntities(EntityManagerInterface $em, ClassMetadata $meta, string $idField, string $sortField, Seq $vector): array
    {
        $uow = $em->getUnitOfWork();
        $hasInserts = $uow->hasPendingInsertions();
        /** @var array<int|string, object> $map */
        $map = [];
        $ids = [];
        /** @var Pair $pair */
        foreach ($vector as $pair) {
            // Only new rows have no position in the database. Existing managed
            // rows still need a fresh read after acquiring the group lock.
            if ($hasInserts && false !== ($entity = $uow->tryGetById($pair->id, $meta->rootEntityName))
                && $entity instanceof $meta->name && $uow->isScheduledForInsert($entity)) {
                $map[$pair->id] = $entity;
                continue;
            }
            $ids[] = $pair->id;
        }
        if ([] === $ids) {
            return $map;
        }

        // Batch-load existing entities from database (1 query instead of N)
        $dql = \sprintf('SELECT e, e.%s AS fresh FROM %s e WHERE e.%s IN (:ids)', $sortField, $meta->getName(), $idField);
        /** @var list<array{0: object, fresh: mixed}> $result */
        $result = $em->createQuery($dql)->setParameter('ids', $ids)->getResult();

        foreach ($result as ['0' => $entity, 'fresh' => $fresh]) {
            // a managed instance loaded before the group lock keeps its stale position, and an update that
            // equals the stale value would be skipped: bring unscheduled instances in step with the row
            if (!$uow->isEntityScheduled($entity)) {
                $meta->setFieldValue($entity, $sortField, $fresh);
                $uow->setOriginalEntityProperty(\spl_object_id($entity), $sortField, $fresh);
            }
            $id = $meta->getFieldValue($entity, $idField);
            if ($id instanceof \Stringable) {
                $id = (string) $id;
            } elseif (!\is_int($id) && !\is_string($id)) {
                throw new RuntimeException(\sprintf('Entity identifier must be int, string or Stringable, got "%s".', \get_debug_type($id)));
            }
            $map[$id] = $entity;
        }

        // Newly persisted entities (scheduled for insertion) are not yet in the database.
        // Fall back to the identity map via find() — this is a cheap in-memory lookup.
        foreach ($ids as $id) {
            if (!isset($map[$id])) {
                $entity = $em->find($meta->getName(), $id);
                if (null !== $entity) {
                    $map[$id] = $entity;
                }
            }
        }

        return $map;
    }
}
