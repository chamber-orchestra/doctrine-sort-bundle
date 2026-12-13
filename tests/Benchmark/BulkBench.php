<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Benchmark;

use PhpBench\Attributes as Bench;
use Tests\Fixtures\Entity\BulkSortableEntity;
use Tests\Fixtures\Entity\GroupedSortableEntity;

/**
 * Moving the last row of a group to the front inside a transaction (the only mode in which the group is
 * locked and bulk shifting applies): per-row entity updates against the set-based shift, with and
 * without an index on (category, sortOrder). Run on PostgreSQL (SORT_TEST_DB_URL) for meaningful times.
 */
#[Bench\BeforeMethods('setUpWithData')]
#[Bench\AfterMethods('tearDown')]
#[Bench\Iterations(5)]
#[Bench\Revs(1)]
class BulkBench extends SortBenchmark
{
    public function provideModes(): \Generator
    {
        foreach ([100, 1000] as $size) {
            foreach ([false, true] as $index) {
                yield \sprintf('%d rows%s', $size, $index ? ' + index' : '') => ['size' => $size, 'index' => $index];
            }
        }
    }

    #[Bench\ParamProviders('provideModes')]
    public function benchMoveToFirstDefault(array $params): void
    {
        $em = $this->getEntityManager();
        $em->wrapInTransaction(static function () use ($em, $params): void {
            $em->find(GroupedSortableEntity::class, $params['size'])->setSortOrder(1);
            $em->flush();
        });
    }

    #[Bench\ParamProviders('provideModes')]
    public function benchMoveToFirstBulk(array $params): void
    {
        $em = $this->getEntityManager();
        $em->wrapInTransaction(static function () use ($em, $params): void {
            $em->find(BulkSortableEntity::class, $params['size'])->setSortOrder(1);
            $em->flush();
        });
    }

    public function setUpWithData(array $params): void
    {
        $this->setUp();
        $em = $this->getEntityManager();
        for ($i = 1; $i <= $params['size']; ++$i) {
            $em->persist(new GroupedSortableEntity($i, 'a'));
            $em->persist(new BulkSortableEntity($i, 'a'));
        }
        $em->flush();
        $em->clear();
        if ($params['index']) {
            foreach ([GroupedSortableEntity::class, BulkSortableEntity::class] as $class) {
                $table = $em->getClassMetadata($class)->getTableName();
                $em->getConnection()->executeStatement(\sprintf('CREATE INDEX idx_%1$s_group_pos ON %1$s (category, sortOrder)', $table));
            }
        }
    }
}
