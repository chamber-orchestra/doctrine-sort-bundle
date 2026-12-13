<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Tests\Fixtures\Entity\UlidChildSortableEntity;
use Tests\Fixtures\Entity\UlidParentEntity;
use Tests\Fixtures\Entity\UuidChildSortableEntity;
use Tests\Fixtures\Entity\UuidParentEntity;

/**
 * Grouping by an association whose target id uses the real Symfony UlidType / UuidType (binary on PostgreSQL):
 * the grouping value must be bound with the target identifier DBAL type, otherwise no neighbours are found
 * and positions collapse (1,2 -> 1,1).
 */
final class SymfonyUidAssociationIntegrationTest extends IntegrationTestCase
{
    /**
     * @return iterable<string, array{class-string, class-string, \Closure(): (Ulid|Uuid)}>
     */
    public static function kinds(): iterable
    {
        yield 'ulid' => [UlidParentEntity::class, UlidChildSortableEntity::class, static fn () => new Ulid()];
        yield 'uuid' => [UuidParentEntity::class, UuidChildSortableEntity::class, static fn () => Uuid::v7()];
    }

    #[DataProvider('kinds')]
    public function testReorderKeepsAPermutation(string $parentClass, string $childClass, \Closure $newId): void
    {
        $em = $this->seed($parentClass, $childClass, $newId);

        $em->find($childClass, 1)->setSortOrder(2);
        $em->flush();

        self::assertSame(['1:A:2', '2:A:1', '3:B:1'], $this->rows($childClass));
    }

    #[DataProvider('kinds')]
    public function testReorderInsideTransactionRefreshPath(string $parentClass, string $childClass, \Closure $newId): void
    {
        $em = $this->seed($parentClass, $childClass, $newId);
        $child = $em->find($childClass, 2);

        $em->wrapInTransaction(static function () use ($em, $child): void {
            $child->setSortOrder(1);
            $em->flush();
        });

        self::assertSame(['1:A:2', '2:A:1', '3:B:1'], $this->rows($childClass));
    }

    #[DataProvider('kinds')]
    public function testInsertAndMoveBetweenGroups(string $parentClass, string $childClass, \Closure $newId): void
    {
        $em = $this->seed($parentClass, $childClass, $newId);
        $b = $em->find($childClass, 3)->getParent();

        $em->persist(new $childClass(4, $b));
        $em->flush();
        $em->find($childClass, 1)->setParent($b);
        $em->flush();

        self::assertSame(['1:B:1', '2:A:1', '3:B:2', '4:B:3'], $this->rows($childClass));
    }

    private function seed(string $parentClass, string $childClass, \Closure $newId): \Doctrine\ORM\EntityManagerInterface
    {
        $em = $this->getEntityManager();
        $a = new $parentClass($newId());
        $b = new $parentClass($newId());
        $em->persist($a);
        $em->persist($b);
        foreach ([[1, $a], [2, $a], [3, $b]] as [$id, $parent]) {
            $em->persist(new $childClass($id, $parent));
        }
        $em->flush();
        // group label by parent id order
        $em->clear();

        return $em;
    }

    /**
     * @return list<string> "id:group:position", group A = parent of child 2, B = other
     */
    private function rows(string $childClass): array
    {
        $conn = $this->getEntityManager()->getConnection();
        $table = $this->getEntityManager()->getClassMetadata($childClass)->getTableName();
        $rows = $conn->fetchAllNumeric(\sprintf('SELECT id, parent_id, sortOrder FROM %s ORDER BY id', $table));
        $a = $conn->fetchOne(\sprintf('SELECT parent_id FROM %s WHERE id = 2', $table));

        return \array_map(static fn (array $r): string => $r[0].':'.($r[1] === $a ? 'A' : 'B').':'.$r[2], $rows);
    }
}
