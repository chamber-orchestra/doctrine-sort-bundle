<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\Concurrency;

use ChamberOrchestra\DoctrineSortBundle\Exception\RuntimeException;
use ChamberOrchestra\DoctrineSortBundle\Sort\Lock\GroupLocker;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\Entity\CachedChildSortableEntity;
use Tests\Fixtures\Entity\CachedParentEntity;
use Tests\Fixtures\Entity\SimpleSortableEntity;
use Tests\Fixtures\Entity\TypedChildSortableEntity;
use Tests\Fixtures\Entity\TypedParentEntity;
use Tests\Fixtures\Type\TypedId;
use Tests\Integrational\IntegrationTestCase;

/**
 * Two real PostgreSQL connections: this process holds an open transaction while a
 * child process runs a competing operation in its own connection.
 */
final class ConcurrentSortTest extends IntegrationTestCase
{
    /** @var resource|null */
    private $process;
    /** @var resource[] */
    private array $pipes = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->getEntityManager()->getConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('Concurrency tests need PostgreSQL (set SORT_TEST_DB_URL).');
        }
    }

    protected function tearDown(): void
    {
        if (\is_resource($this->process)) {
            \proc_terminate($this->process);
            \proc_close($this->process);
        }
        $this->process = null;
        $connection = $this->getEntityManager()->getConnection();
        while ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
        parent::tearDown();
    }

    public function testConcurrentInsertsGetDistinctPositions(): void
    {
        $em = $this->getEntityManager();
        $em->persist(new SimpleSortableEntity(1));
        $em->persist(new SimpleSortableEntity(2));
        $em->flush();

        $em->getConnection()->beginTransaction();
        $em->persist(new SimpleSortableEntity(10));
        $em->flush();

        $this->startWorker(['op' => 'insert', 'id' => 11]);
        $this->assertWorkerBlockedOnLock($em->getConnection());

        $em->getConnection()->commit();
        $this->finishWorker();

        self::assertSame([1, 2, 10, 11], $this->idsByPosition());
    }

    public function testConcurrentReordersKeepBothMoves(): void
    {
        $em = $this->getEntityManager();
        foreach ([1, 2, 3, 4, 5] as $id) {
            $em->persist(new SimpleSortableEntity($id));
        }
        $em->flush();

        $em->getConnection()->beginTransaction();
        $em->find(SimpleSortableEntity::class, 5)->setSortOrder(1);
        $em->flush();

        $this->startWorker(['op' => 'move', 'id' => 1, 'pos' => 5]);
        $this->assertWorkerBlockedOnLock($em->getConnection());

        $em->getConnection()->commit();
        $this->finishWorker();

        // serial order: 5 moved to the front, then 1 moved to the end
        self::assertSame([5, 2, 3, 4, 1], $this->idsByPosition());
    }

    public function testUpdateOfNonSortableFieldDoesNotWaitForTheGroupLock(): void
    {
        $em = $this->getEntityManager();
        foreach ([1, 2, 3, 4] as $id) {
            $em->persist(new SimpleSortableEntity($id));
        }
        $em->flush();

        $em->getConnection()->beginTransaction();
        $em->find(SimpleSortableEntity::class, 2)->setSortOrder(1);
        $em->flush();

        // the group lock is held here; a title-only update of a row that is not shifted must not queue behind it
        $this->startWorker(['op' => 'title', 'id' => 4]);
        $this->finishWorker();

        $em->getConnection()->commit();
        self::assertSame([2, 1, 3, 4], $this->idsByPosition());
    }

    public function testGroupKeyedByUnmanagedObjectIsRefused(): void
    {
        $em = $this->getEntityManager();
        $em->getConnection()->beginTransaction();

        $this->expectException(RuntimeException::class);
        new GroupLocker()->lock($em, [['t', 'sortOrder', ['parent' => new \stdClass()]]]);
    }

    public function testStaleLoadedEntityIsMovedFromItsCurrentDatabaseState(): void
    {
        $em1 = $this->getEntityManager();
        foreach ([1, 2, 3, 4, 5, 6] as $id) {
            $em1->persist(new SimpleSortableEntity($id));
        }
        $em1->flush();

        $em2 = new EntityManager(DriverManager::getConnection($em1->getConnection()->getParams()), $em1->getConfiguration(), $em1->getEventManager());
        try {
            // EM2 loads everything before EM1 changes the order
            $stale = [];
            foreach ($em2->getRepository(SimpleSortableEntity::class)->findAll() as $entity) {
                $stale[$entity->getId()] = $entity;
            }

            $em1->wrapInTransaction(static function () use ($em1): void {
                $em1->find(SimpleSortableEntity::class, 5)->setSortOrder(4);
                $em1->flush();
            });

            $em2->wrapInTransaction(static function () use ($em2, $stale): void {
                $stale[2]->setSortOrder(5);
                $em2->flush();
            });

            // serial order: 5 to 4 -> 1,2,3,5,4,6; then 2 to 5 -> 1,3,5,4,2,6
            self::assertSame([1, 3, 5, 4, 2, 6], $this->idsByPosition());
        } finally {
            $em2->getConnection()->close();
        }
    }

    public function testStaleAssociationGroupIsReadFromTheDatabase(): void
    {
        $em1 = $this->getEntityManager();
        [$a, $b] = [new CachedParentEntity(1), new CachedParentEntity(2)];
        $em1->persist($a);
        $em1->persist($b);
        foreach ([[1, $a], [2, $a], [3, $a], [4, $b]] as [$id, $parent]) {
            $em1->persist(new CachedChildSortableEntity($id, $parent));
        }
        $em1->flush();
        $em1->clear();

        $em2 = new EntityManager(DriverManager::getConnection($em1->getConnection()->getParams()), $em1->getConfiguration(), $em1->getEventManager());
        try {
            $stale = $em2->find(CachedChildSortableEntity::class, 2);

            // EM1 moves the child from A to B and commits
            $em1->wrapInTransaction(static function () use ($em1): void {
                $em1->find(CachedChildSortableEntity::class, 2)->setParent($em1->find(CachedParentEntity::class, 2));
                $em1->flush();
            });
            self::assertSame(['1:1:1', '2:2:2', '3:1:2', '4:2:1'], $this->childRows());

            // EM2 still believes the child is in A
            $em2->wrapInTransaction(static function () use ($em2, $stale): void {
                $stale->setSortOrder(1);
                $em2->flush();
            });

            self::assertSame(['1:1:1', '2:2:1', '3:1:2', '4:2:2'], $this->childRows());
        } finally {
            $em2->getConnection()->close();
        }
    }

    public function testStaleTypedIdentifierAssociationGroupIsReadFromTheDatabase(): void
    {
        $em1 = $this->getEntityManager();
        [$a, $b] = [new TypedParentEntity(new TypedId('A')), new TypedParentEntity(new TypedId('B'))];
        $em1->persist($a);
        $em1->persist($b);
        foreach ([[1, $a], [2, $a], [3, $a], [4, $b]] as [$id, $parent]) {
            $em1->persist(new TypedChildSortableEntity($id, $parent));
        }
        $em1->flush();
        $em1->clear();

        $em2 = new EntityManager(DriverManager::getConnection($em1->getConnection()->getParams()), $em1->getConfiguration(), $em1->getEventManager());
        try {
            $stale = $em2->find(TypedChildSortableEntity::class, 2);

            $em1->wrapInTransaction(static function () use ($em1): void {
                $em1->find(TypedChildSortableEntity::class, 2)->setParent($em1->find(TypedParentEntity::class, new TypedId('B')));
                $em1->flush();
            });

            $em2->wrapInTransaction(static function () use ($em2, $stale): void {
                $stale->setSortOrder(1);
                $em2->flush();
            });

            $table = $em1->getClassMetadata(TypedChildSortableEntity::class)->getTableName();
            self::assertSame(
                ['1:A:1', '2:B:1', '3:A:2', '4:B:2'],
                \array_map(
                    static fn (array $r): string => \implode(':', $r),
                    $em1->getConnection()->fetchAllNumeric(\sprintf('SELECT id, parent_id, sortOrder FROM %s ORDER BY id', $table))
                )
            );
        } finally {
            $em2->getConnection()->close();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testFlushIsRefusedAndRolledBackWhenTheGroupMovesWhileWaitingForTheLock(bool $batch): void
    {
        $em = $this->getEntityManager();
        [$a, $b] = [new CachedParentEntity(1), new CachedParentEntity(2)];
        $em->persist($a);
        $em->persist($b);
        foreach ([[1, $a], [2, $a], [3, $b], [4, $b]] as [$id, $parent]) {
            $em->persist(new CachedChildSortableEntity($id, $parent));
        }
        $em->flush();

        // this transaction holds the locks of both groups and has moved child 1 from A to B (uncommitted)
        $em->getConnection()->beginTransaction();
        $em->find(CachedChildSortableEntity::class, 1)->setParent($b);
        $em->flush();

        // the worker still sees child 1 in A, locks A and blocks
        $this->startWorker(['op' => 'childMove', 'id' => 1, 'pos' => 2, 'batch' => $batch]);
        $this->assertWorkerBlockedOnLock($em->getConnection());
        $em->getConnection()->commit();

        // once it holds the lock the worker re-reads the group (now B), refuses and rolls back
        $this->finishWorker('refused');
        self::assertSame(['1:2:1', '2:1:1', '3:2:2', '4:2:3'], $this->childRows());
    }

    public function testIntentionalGroupChangeAndNullableGroupStillWork(): void
    {
        $em = $this->getEntityManager();
        [$a, $b] = [new CachedParentEntity(1), new CachedParentEntity(2)];
        $em->persist($a);
        $em->persist($b);
        foreach ([[1, $a], [2, $a], [3, null], [4, null]] as [$id, $parent]) {
            $em->persist(new CachedChildSortableEntity($id, $parent));
        }
        $em->flush();

        $em->wrapInTransaction(static function () use ($em, $b): void {
            $em->find(CachedChildSortableEntity::class, 1)->setParent($b);
            $em->find(CachedChildSortableEntity::class, 3)->setSortOrder(2);
            $em->flush();
        });

        self::assertSame(['1:2:1', '2:1:1', '3::2', '4::1'], $this->childRows());
    }

    /**
     * @return list<string> "id:parent:position"
     */
    private function childRows(): array
    {
        $table = $this->getEntityManager()->getClassMetadata(CachedChildSortableEntity::class)->getTableName();

        return \array_map(
            static fn (array $r): string => \implode(':', $r),
            $this->getEntityManager()->getConnection()->fetchAllNumeric(\sprintf('SELECT id, parent_id, sortOrder FROM %s ORDER BY id', $table))
        );
    }

    /**
     * @param array<string, mixed> $job
     */
    private function startWorker(array $job): void
    {
        $this->process = \proc_open(
            [\PHP_BINARY, __DIR__.'/worker.php', \json_encode($job, \JSON_THROW_ON_ERROR)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $this->pipes,
            null,
            ['SORT_TEST_DB_URL' => (string) \getenv('SORT_TEST_DB_URL')] + $_ENV + ['PATH' => (string) \getenv('PATH')],
        );
        self::assertIsResource($this->process);
        \stream_set_blocking($this->pipes[1], false);
    }

    private function assertWorkerBlockedOnLock(Connection $connection): void
    {
        $deadline = \microtime(true) + 15;
        while (\microtime(true) < $deadline) {
            if ((int) $connection->fetchOne("SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND NOT granted") > 0) {
                return;
            }
            if (!\proc_get_status($this->process)['running']) {
                self::fail('Competing process finished without waiting for the group lock: '.$this->workerOutput());
            }
            \usleep(50_000);
        }
        self::fail('Competing process neither finished nor waited for the group lock');
    }

    private function finishWorker(string $expected = 'done'): void
    {
        $deadline = \microtime(true) + 30;
        while (\proc_get_status($this->process)['running'] && \microtime(true) < $deadline) {
            \usleep(50_000);
        }
        $output = $this->workerOutput();
        self::assertStringContainsString($expected, $output);
    }

    private function workerOutput(): string
    {
        return (string) \stream_get_contents($this->pipes[1]).(string) \stream_get_contents($this->pipes[2]);
    }

    /**
     * @return list<int>
     */
    private function idsByPosition(): array
    {
        $table = $this->getEntityManager()->getClassMetadata(SimpleSortableEntity::class)->getTableName();
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(\sprintf('SELECT id, sortOrder AS pos FROM %s ORDER BY sortOrder, id', $table));
        $positions = \array_column($rows, 'pos');
        self::assertSame(\range(1, \count($rows)), \array_map('intval', $positions), 'positions must be unique and contiguous');

        return \array_map('intval', \array_column($rows, 'id'));
    }
}
