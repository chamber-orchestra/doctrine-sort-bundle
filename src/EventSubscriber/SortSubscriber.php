<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\DoctrineSortBundle\EventSubscriber;

use ChamberOrchestra\DoctrineSortBundle\Exception\RuntimeException;
use ChamberOrchestra\DoctrineSortBundle\Mapping\Configuration\SortConfiguration;
use ChamberOrchestra\DoctrineSortBundle\Sort\Collector;
use ChamberOrchestra\DoctrineSortBundle\Sort\Lock\GroupLocker;
use ChamberOrchestra\DoctrineSortBundle\Sort\Orm\ChangeSetMap;
use ChamberOrchestra\DoctrineSortBundle\Sort\Orm\Helper\DiffHelper;
use ChamberOrchestra\DoctrineSortBundle\Sort\Processor;
use ChamberOrchestra\DoctrineSortBundle\Sort\RepositoryFactory;
use ChamberOrchestra\DoctrineSortBundle\Sort\Sorter;
use ChamberOrchestra\MetadataBundle\EventSubscriber\AbstractDoctrineListener;
use ChamberOrchestra\MetadataBundle\Helper\MetadataArgs;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\Persistence\Event\ManagerEventArgs;
use Doctrine\Persistence\ObjectManager;

#[AsDoctrineListener(Events::onFlush)]
#[AsDoctrineListener(Events::postFlush)]
class SortSubscriber extends AbstractDoctrineListener
{
    /**
     * @var array<int, Collector>
     */
    private array $collectors = [];
    /**
     * @var array<int, ChangeSetMap>
     */
    private array $changeSetMaps = [];
    /**
     * @var array<int, DiffHelper>
     */
    private array $diffHelpers = [];
    /**
     * @var array<int, Sorter>
     */
    private array $sorters = [];
    /**
     * @var array<int, RepositoryFactory>
     */
    private array $repositoryFactory = [];

    public function __construct(
        private readonly Processor $processor = new Processor(),
        private readonly GroupLocker $locker = new GroupLocker(),
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        // a previous flush of this manager may have failed before postFlush: drop its leftovers
        $this->clearState($em);
        $collector = null;
        $map = null;

        try {
            // Snapshot queue membership once. Reuse the same lazy MetadataArgs for
            // both reads and the collector, never the database rows across a lock.
            $insertions = $this->getScheduledEntityInsertions($em, SortConfiguration::class);
            $updates = $this->getScheduledEntityUpdates($em, SortConfiguration::class);
            $deletions = $this->getScheduledEntityDeletions($em, SortConfiguration::class);
            if ([] === $insertions && [] === $updates && [] === $deletions) {
                return;
            }
            if ($em->getConnection()->isTransactionActive()) {
                $diff = $this->getDiffHelper($em);
                if ([] !== $updates) {
                    $updates = \array_filter($updates, $diff->hasChangedFields(...));
                }
                if ([] !== $insertions || [] !== $updates || [] !== $deletions) {
                    $this->lockGroups($em, $diff, $insertions, $updates, $deletions);
                }
            }
            foreach ($insertions as $arg) {
                ($collector ??= $this->getCollector($args))->addInsertion($map ??= $this->getChangeSetMap($args), $arg);
            }
            foreach ($updates as $arg) {
                ($collector ??= $this->getCollector($args))->addUpdateIfNeeded($map ??= $this->getChangeSetMap($args), $arg);
            }
            foreach ($deletions as $arg) {
                ($collector ??= $this->getCollector($args))->addDeletion($map ??= $this->getChangeSetMap($args), $arg);
            }

            if (null !== $map) {
                $this->recover($map, $args);
            }
        } catch (\Throwable $e) {
            $this->clearState($em);
            throw $e;
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        if (null !== $cache = $args->getObjectManager()->getCache()) {
            foreach ($this->getChangeSetMap($args) as $changeSet) {
                foreach ($changeSet->getConfiguration()->getEvictCacheCollections() as $collection) {
                    $cache->evictCollectionRegion($collection[0], $collection[1]);
                }
                foreach ($changeSet->getConfiguration()->getEvictCacheRegions() as $region) {
                    $cache->evictQueryRegion($region);
                }
            }
        }

        $this->clearState($args->getObjectManager());
    }

    /**
     * Entities are usually loaded before the locks are taken, so their loaded group may be stale. Peek
     * at the database state, lock the complete set of groups in one stable order, then re-read under the
     * locks: a group that moved in between cannot be locked in order any more, so the flush is refused
     * (before any position is written) and the whole operation must be retried.
     *
     * @param MetadataArgs[] $insertions
     * @param MetadataArgs[] $updates
     * @param MetadataArgs[] $deletions
     */
    private function lockGroups(EntityManagerInterface $em, DiffHelper $diff, array $insertions, array $updates, array $deletions): void
    {
        $diff->refreshAll($this->scheduledRefreshes($updates, $deletions, true));
        $this->locker->lock($em, $this->scheduledGroups($em, $diff, $insertions, $updates, $deletions));
        if ($diff->refreshAll($this->scheduledRefreshes($updates, $deletions, false))) {
            throw new RuntimeException('A sorted entity changed its group while the sort groups were being locked; retry the whole transaction.');
        }
    }

    /**
     * @param MetadataArgs[] $updates
     * @param MetadataArgs[] $deletions
     *
     * @return \Generator<MetadataArgs>
     */
    private function scheduledRefreshes(array $updates, array $deletions, bool $peek): \Generator
    {
        foreach ([$updates, $deletions] as $scheduled) {
            foreach ($scheduled as $arg) {
                /** @var SortConfiguration $config */
                $config = $arg->configuration;
                // Ungrouped entities need only the read under the lock.
                if (!$peek || [] !== $config->getGroupingFields()) {
                    yield $arg;
                }
            }
        }
    }

    /**
     * @param MetadataArgs[] $insertions
     * @param MetadataArgs[] $updates
     * @param MetadataArgs[] $deletions
     *
     * @return \Generator<array{0: string, 1: string, 2: array<string, mixed>}>
     */
    private function scheduledGroups(EntityManagerInterface $em, DiffHelper $diff, array $insertions, array $updates, array $deletions): \Generator
    {
        foreach ([[$insertions, false, true], [$updates, true, true], [$deletions, true, false]] as [$scheduled, $old, $new]) {
            foreach ($scheduled as $arg) {
                /** @var SortConfiguration $config */
                $config = $arg->configuration;
                $table = $em->getClassMetadata($arg->getClassMetadata()->rootEntityName)->getTableName();
                [$oldCondition, $newCondition] = $diff->getGroupingFieldChangeSet($arg);
                if ($old) {
                    yield [$table, $config->getSortField(), $oldCondition];
                }
                if ($new) {
                    yield [$table, $config->getSortField(), $newCondition];
                }
            }
        }
    }

    private function clearState(ObjectManager $em): void
    {
        $id = \spl_object_id($em);
        unset($this->diffHelpers[$id], $this->changeSetMaps[$id], $this->sorters[$id], $this->collectors[$id], $this->repositoryFactory[$id]);
    }

    private function recover(ChangeSetMap $map, ManagerEventArgs $args): void
    {
        foreach ($map as $set) {
            $this->processor->setCorrectOrder(
                $args->getObjectManager(),
                $set,
                $this->getSorter($args)->sort($set)
            );
        }
    }

    private function getRepositoryFactory(ObjectManager $em): RepositoryFactory
    {
        return $this->repositoryFactory[\spl_object_id($em)] ??= new RepositoryFactory($em);
    }

    private function getCollector(ManagerEventArgs $args): Collector
    {
        return $this->collectors[\spl_object_id($em = $args->getObjectManager())] ??= new Collector(
            $this->getRepositoryFactory($em),
            $this->getDiffHelper($em),
        );
    }

    private function getDiffHelper(EntityManagerInterface|ObjectManager $em): DiffHelper
    {
        \assert($em instanceof EntityManagerInterface);

        return $this->diffHelpers[\spl_object_id($em)] ??= new DiffHelper($em);
    }

    private function getChangeSetMap(ManagerEventArgs $args): ChangeSetMap
    {
        return $this->changeSetMaps[\spl_object_id($args->getObjectManager())] ??= new ChangeSetMap();
    }

    private function getSorter(ManagerEventArgs $args): Sorter
    {
        return $this->sorters[\spl_object_id($args->getObjectManager())] ??= new Sorter($this->getRepositoryFactory($args->getObjectManager()));
    }
}
