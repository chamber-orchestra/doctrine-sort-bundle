<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use Tests\Fixtures\Entity\BulkSortableEntity;
use Tests\Fixtures\Entity\GroupedSortableEntity;

final class BulkShiftIntegrationTest extends IntegrationTestCase
{
    private const SIZE = 30;

    public function testInsertAtFrontShiftsInOneStatementAndKeepsContract(): void
    {
        $em = $this->seed();
        $this->resetQueryLog();

        $em->wrapInTransaction(static function () use ($em): void {
            $em->persist(new BulkSortableEntity(100, 'a', 1));
            $em->flush();
        });

        self::assertLessThan(5, $this->updateCount(), 'shift must not be one UPDATE per row');
        $this->assertOrder($em, [100, ...\range(1, self::SIZE)]);
    }

    public function testMoveToFrontAndDeleteAreBulkToo(): void
    {
        $em = $this->seed();
        $this->resetQueryLog();

        $em->wrapInTransaction(static function () use ($em): void {
            $em->find(BulkSortableEntity::class, self::SIZE)->setSortOrder(1);
            $em->flush();
        });
        $em->wrapInTransaction(static function () use ($em): void {
            $em->remove($em->find(BulkSortableEntity::class, 1));
            $em->flush();
        });

        self::assertLessThan(10, $this->updateCount());
        $this->assertOrder($em, [self::SIZE, ...\range(2, self::SIZE - 1)]);
    }

    public function testBulkReorderNeedsFarFewerUpdatesThanTheDefaultMode(): void
    {
        $em = $this->getEntityManager();
        for ($i = 1; $i <= self::SIZE; ++$i) {
            $em->persist(new GroupedSortableEntity($i, 'a'));
        }
        $em->flush();
        $em->clear();
        $this->resetQueryLog();

        $em->wrapInTransaction(static function () use ($em): void {
            $em->find(GroupedSortableEntity::class, self::SIZE)->setSortOrder(1);
            $em->flush();
        });

        // default mode: one UPDATE per row whose position changes (the moved row and all it displaced)
        self::assertSame(self::SIZE, $this->updateCount());

        $em = $this->seed();
        $em->clear();
        $this->resetQueryLog();
        $em->wrapInTransaction(static function () use ($em): void {
            $em->find(BulkSortableEntity::class, self::SIZE)->setSortOrder(1);
            $em->flush();
        });

        // bulk mode: the moved row plus a constant number of set-based shifts, whatever the group size
        self::assertSame(2, $this->updateCount());
    }

    public function testLoadedCleanEntitiesAreSynchronisedWithoutDirtyState(): void
    {
        $em = $this->seed();
        $loaded = $em->find(BulkSortableEntity::class, 5);
        self::assertSame(5, $loaded->getSortOrder());

        $em->wrapInTransaction(static function () use ($em): void {
            $em->persist(new BulkSortableEntity(100, 'a', 1));
            $em->flush();
        });

        self::assertSame(6, $loaded->getSortOrder());
        self::assertSame([], $em->getUnitOfWork()->getEntityChangeSet($loaded));
        $this->resetQueryLog();
        $em->flush();
        self::assertSame(0, $this->updateCount());
    }

    public function testOtherGroupsAreUntouched(): void
    {
        $em = $this->seed();
        $em->persist(new BulkSortableEntity(200, 'b', 1));
        $em->persist(new BulkSortableEntity(201, 'b', 2));
        $em->flush();

        $em->wrapInTransaction(static function () use ($em): void {
            $em->persist(new BulkSortableEntity(100, 'a', 1));
            $em->flush();
        });
        $em->clear();

        self::assertSame(1, $em->find(BulkSortableEntity::class, 200)->getSortOrder());
        self::assertSame(2, $em->find(BulkSortableEntity::class, 201)->getSortOrder());
    }

    public function testOutsideTransactionFallsBackToEntityUpdates(): void
    {
        $em = $this->seed();

        $em->persist(new BulkSortableEntity(100, 'a', 1));
        $em->flush();

        $this->assertOrder($em, [100, ...\range(1, self::SIZE)]);
    }

    public function testPreUpdateListenersStillSeeShiftedEntities(): void
    {
        $em = $this->seed();
        $seen = [];
        $em->getEventManager()->addEventListener(Events::preUpdate, new class($seen) {
            public function __construct(public array &$seen)
            {
            }

            public function preUpdate(PreUpdateEventArgs $args): void
            {
                $this->seen[] = $args->getObject()->getId();
            }
        });

        $em->wrapInTransaction(static function () use ($em): void {
            $em->persist(new BulkSortableEntity(100, 'a', 1));
            $em->flush();
        });

        self::assertCount(self::SIZE, $seen);
        $this->assertOrder($em, [100, ...\range(1, self::SIZE)]);
    }

    private function seed(): EntityManagerInterface
    {
        $em = $this->getEntityManager();
        for ($i = 1; $i <= self::SIZE; ++$i) {
            $em->persist(new BulkSortableEntity($i, 'a'));
        }
        $em->flush();

        return $em;
    }

    /**
     * @param list<int> $ids expected ids ordered by position
     */
    private function assertOrder(EntityManagerInterface $em, array $ids): void
    {
        $table = $em->getClassMetadata(BulkSortableEntity::class)->getTableName();
        $rows = $em->getConnection()->fetchAllAssociative(\sprintf("SELECT id, sortOrder AS pos FROM %s WHERE category = 'a' ORDER BY sortOrder", $table));

        self::assertSame($ids, \array_map('intval', \array_column($rows, 'id')));
        self::assertSame(\range(1, \count($ids)), \array_map('intval', \array_column($rows, 'pos')));
    }

    private function resetQueryLog(): void
    {
        self::getContainer()->get('doctrine.debug_data_holder')->reset();
    }

    private function updateCount(): int
    {
        $queries = self::getContainer()->get('doctrine.debug_data_holder')->getData()['default'] ?? [];

        return \count(\array_filter($queries, static fn (array $q): bool => \str_starts_with(\ltrim($q['sql']), 'UPDATE')));
    }
}
