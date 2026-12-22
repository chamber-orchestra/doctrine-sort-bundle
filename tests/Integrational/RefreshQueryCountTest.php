<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Tests\Fixtures\Entity\CachedChildSortableEntity;
use Tests\Fixtures\Entity\CachedParentEntity;
use Tests\Fixtures\Entity\GroupedSortableEntity;
use Tests\Fixtures\Entity\SimpleSortableEntity;

/**
 * The group lock re-reads the sort/grouping columns of every updated or deleted entity. An entity without
 * grouping fields has no group to discover before the lock is taken, so it must be read once, not twice.
 */
final class RefreshQueryCountTest extends IntegrationTestCase
{
    public function testUngroupedEntityIsReadOncePerFlush(): void
    {
        $em = $this->entityManagerWithQueryLog($queries);
        foreach ([1, 2, 3] as $id) {
            $em->persist(new SimpleSortableEntity($id));
        }
        $em->flush();
        $entity = $em->find(SimpleSortableEntity::class, 3);

        $queries = [];
        $em->wrapInTransaction(static function () use ($em, $entity): void {
            $entity->setSortOrder(1);
            $em->flush();
        });
        self::assertSame(1, $this->rereads($queries, 'SimpleSortableEntity'));

        $queries = [];
        $em->wrapInTransaction(static function () use ($em, $entity): void {
            $em->remove($entity);
            $em->flush();
        });
        self::assertSame(1, $this->rereads($queries, 'SimpleSortableEntity'));
    }

    public function testGroupedEntityIsReadBeforeAndUnderTheLock(): void
    {
        $em = $this->entityManagerWithQueryLog($queries);
        $a = new CachedParentEntity(1);
        $em->persist($a);
        foreach ([1, 2] as $id) {
            $em->persist(new CachedChildSortableEntity($id, $a));
        }
        $em->flush();
        $child = $em->find(CachedChildSortableEntity::class, 2);

        $queries = [];
        $em->wrapInTransaction(static function () use ($em, $child): void {
            $child->setSortOrder(1);
            $em->flush();
        });
        // the group has to be known to take the lock, then re-read under it
        self::assertSame(2, $this->rereads($queries, 'CachedChildSortableEntity'));
    }

    /**
     * @return \Generator<string, array{int}>
     */
    public static function updateCounts(): \Generator
    {
        yield '1 update' => [1];
        yield '100 updates' => [100];
        yield '1000 updates' => [1000];
    }

    #[DataProvider('updateCounts')]
    public function testUpdateOfNonSortableFieldReadsNoPositions(int $count): void
    {
        $em = $this->entityManagerWithQueryLog($queries);
        for ($id = 1; $id <= $count; ++$id) {
            $em->persist(new SimpleSortableEntity($id));
            $em->persist(new GroupedSortableEntity($id, 'a'));
        }
        $em->flush();

        $queries = [];
        $em->wrapInTransaction(static function () use ($em): void {
            foreach ($em->getRepository(SimpleSortableEntity::class)->findAll() as $entity) {
                $entity->setTitle('t');
            }
            foreach ($em->getRepository(GroupedSortableEntity::class)->findAll() as $entity) {
                $entity->setTitle('t');
            }
            $em->flush();
        });
        self::assertSame(0, $this->rereads($queries, 'SimpleSortableEntity'));
        self::assertSame(0, $this->rereads($queries, 'GroupedSortableEntity'));
        self::assertSame(2 * $count, $this->matching($queries, '/^UPDATE /'));
    }

    public function testGroupedReorderRefreshesWholeBatchOnBothSidesOfLock(): void
    {
        $em = $this->entityManagerWithQueryLog($queries);
        $entities = [];
        foreach (\range(20, 1) as $id) {
            $em->persist($entities[$id] = new GroupedSortableEntity($id, 'a'));
        }
        $em->flush();

        $queries = [];
        $em->wrapInTransaction(static function () use ($entities): void {
            foreach ($entities as $id => $entity) {
                $entity->setSortOrder($id);
            }
        });
        self::assertSame(2, $this->rereads($queries, 'GroupedSortableEntity'));
        $em->clear();
        $ordered = $em->getRepository(GroupedSortableEntity::class)->findBy([], ['sortOrder' => 'ASC']);
        self::assertSame(\range(1, 20), \array_map(static fn (GroupedSortableEntity $e): int => $e->getId(), $ordered));
    }

    public function testUngroupedDeletionsRefreshInBoundedBatches(): void
    {
        $em = $this->entityManagerWithQueryLog($queries);
        $entities = [];
        foreach (\range(1, 258) as $id) {
            $em->persist($entities[$id] = new SimpleSortableEntity($id));
        }
        $em->flush();

        $queries = [];
        $em->wrapInTransaction(static function () use ($em, $entities): void {
            foreach (\range(1, 257) as $id) {
                $em->remove($entities[$id]);
            }
        });
        self::assertSame(2, $this->rereads($queries, 'SimpleSortableEntity'));
        $em->clear();
        self::assertSame(1, $em->find(SimpleSortableEntity::class, 258)->getSortOrder());
    }

    public function testTitleChangeDoesNotHinderReorderOfAnotherRecord(): void
    {
        $em = $this->entityManagerWithQueryLog($queries);
        foreach ([1, 2, 3] as $id) {
            $em->persist(new SimpleSortableEntity($id));
        }
        $em->flush();
        $titled = $em->find(SimpleSortableEntity::class, 1);
        $moved = $em->find(SimpleSortableEntity::class, 3);

        $queries = [];
        $em->wrapInTransaction(static function () use ($em, $titled, $moved): void {
            $titled->setTitle('t');
            $moved->setSortOrder(1);
            $em->flush();
        });
        // only the reordered record is re-read
        self::assertSame(1, $this->rereads($queries, 'SimpleSortableEntity'));
        $em->clear();
        $order = \array_map(static fn (SimpleSortableEntity $e): int => $e->getId(), $em->getRepository(SimpleSortableEntity::class)->findBy([], ['sortOrder' => 'ASC']));
        self::assertSame([3, 1, 2], $order);
    }

    public function testGroupedReorderAndGroupChangeKeepBothReads(): void
    {
        $em = $this->entityManagerWithQueryLog($queries);
        foreach ([1, 2, 3] as $id) {
            $em->persist(new GroupedSortableEntity($id, 'a'));
        }
        $em->persist(new GroupedSortableEntity(4, 'b'));
        $em->flush();
        $reordered = $em->find(GroupedSortableEntity::class, 3);
        $queries = [];
        $em->wrapInTransaction(static function () use ($em, $reordered): void {
            $reordered->setSortOrder(1);
            $em->flush();
        });
        self::assertSame(2, $this->rereads($queries, 'GroupedSortableEntity'));

        $moved = $em->find(GroupedSortableEntity::class, 1);
        $queries = [];
        $em->wrapInTransaction(static function () use ($em, $moved): void {
            $moved->setCategory('b');
            $em->flush();
        });
        self::assertSame(2, $this->rereads($queries, 'GroupedSortableEntity'));
    }

    /**
     * @param list<string>|null $queries
     */
    private function entityManagerWithQueryLog(?array &$queries): EntityManager
    {
        $queries = [];
        $logger = new class($queries) extends AbstractLogger {
            /** @param list<string> $queries */
            public function __construct(private array &$queries)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if (isset($context['sql'])) {
                    $this->queries[] = (string) $context['sql'];
                }
            }
        };

        $em = $this->getEntityManager();
        $dbal = new Configuration();
        $dbal->setMiddlewares([new Middleware($logger)]);
        $logged = new EntityManager(DriverManager::getConnection($em->getConnection()->getParams(), $dbal), $em->getConfiguration(), $em->getEventManager());
        $this->logged = $logged;
        // an in-memory SQLite database is private to its connection, so the logged one needs its own schema;
        // on a shared database every table already exists and nothing is created
        new SchemaTool($logged)->updateSchema($logged->getMetadataFactory()->getAllMetadata());

        return $logged;
    }

    /**
     * @param list<string> $queries
     */
    private function matching(array $queries, string $pattern): int
    {
        return \count(\array_filter($queries, static fn (string $sql): bool => 1 === \preg_match($pattern, $sql)));
    }

    /**
     * @param list<string> $queries
     */
    private function rereads(array $queries, string $table): int
    {
        // the re-read selects the sort column by primary key from the entity table; nothing else does
        return \count(\array_filter($queries, static fn (string $sql): bool => 1 === \preg_match('/^SELECT \w+\.sortOrder AS \w+(, [^F]+)? FROM '.$table.' \w+ WHERE \w+\.id (?:= \?|IN \([?, ]+\))$/', $sql)));
    }

    private ?EntityManager $logged = null;

    protected function tearDown(): void
    {
        $this->logged?->getConnection()->close();
        parent::tearDown();
    }
}
