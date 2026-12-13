<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational;

use Tests\Fixtures\Entity\TypedChildSortableEntity;
use Tests\Fixtures\Entity\TypedParentEntity;
use Tests\Fixtures\Type\TypedId;

/**
 * The group lock re-reads the grouping association with IDENTITY(), which yields the raw database scalar.
 * A parent whose identifier has a DBAL type (UUID, ULID, custom) must still resolve to a managed reference.
 */
final class TypedAssociationIntegrationTest extends IntegrationTestCase
{
    private const A = '01HZZZZZZZZZZZZZZZZZZZZZZA';
    private const B = '01HZZZZZZZZZZZZZZZZZZZZZZB';

    public function testReorderInsideTransactionWithTypedParent(): void
    {
        $em = $this->seed();
        $child = $em->find(TypedChildSortableEntity::class, 3);

        $em->wrapInTransaction(static function () use ($em, $child): void {
            $child->setSortOrder(1);
            $em->flush();
        });

        self::assertSame(['1:A:2', '2:A:3', '3:A:1', '4:B:1', '5:-:1', '6:-:2'], $this->rows());
    }

    public function testStaleAssociationIsReadFromTheDatabase(): void
    {
        $em = $this->seed();
        $stale = $em->find(TypedChildSortableEntity::class, 2);
        // another session moved the child to B behind the loaded entity's back
        $em->getConnection()->executeStatement('UPDATE '.$this->table().' SET parent_id = ?, sortOrder = 2 WHERE id = 2', [self::B]);

        $em->wrapInTransaction(static function () use ($em, $stale): void {
            $stale->setSortOrder(1);
            $em->flush();
        });

        $rows = $this->rows();
        self::assertSame('2:B:1', $rows[1]);
        self::assertSame('4:B:2', $rows[3]);
    }

    public function testNullableAssociationStaysNull(): void
    {
        $em = $this->seed();
        $orphan = $em->find(TypedChildSortableEntity::class, 6);

        $em->wrapInTransaction(static function () use ($em, $orphan): void {
            $orphan->setSortOrder(1);
            $em->flush();
        });

        self::assertSame(['5:-:2', '6:-:1'], \array_slice($this->rows(), 4));
    }

    public function testMovingToNullAndRemovingWork(): void
    {
        $em = $this->seed();

        $em->wrapInTransaction(static function () use ($em): void {
            $em->find(TypedChildSortableEntity::class, 1)->setParent(null);
            $em->flush();
        });
        // the moved child keeps its position and pushes the null group down; the old group closes the gap
        self::assertSame(['1:-:1', '2:A:1', '3:A:2', '4:B:1', '5:-:2', '6:-:3'], $this->rows());

        $em->wrapInTransaction(static function () use ($em): void {
            $em->remove($em->find(TypedChildSortableEntity::class, 2));
            $em->flush();
        });
        self::assertSame('3:A:1', $this->rows()[1]);
    }

    private function seed(): \Doctrine\ORM\EntityManagerInterface
    {
        $em = $this->getEntityManager();
        $a = new TypedParentEntity(new TypedId(self::A));
        $b = new TypedParentEntity(new TypedId(self::B));
        $em->persist($a);
        $em->persist($b);
        foreach ([[1, $a], [2, $a], [3, $a], [4, $b], [5, null], [6, null]] as [$id, $parent]) {
            $em->persist(new TypedChildSortableEntity($id, $parent));
        }
        $em->flush();
        $em->clear();

        return $em;
    }

    private function table(): string
    {
        return $this->getEntityManager()->getClassMetadata(TypedChildSortableEntity::class)->getTableName();
    }

    /**
     * @return list<string> "id:parent:position"
     */
    private function rows(): array
    {
        return \array_map(
            static fn (array $r): string => $r[0].':'.(null === $r[1] ? '-' : \substr((string) $r[1], -1)).':'.$r[2],
            $this->getEntityManager()->getConnection()->fetchAllNumeric(\sprintf('SELECT id, parent_id, sortOrder FROM %s ORDER BY id', $this->table()))
        );
    }
}
