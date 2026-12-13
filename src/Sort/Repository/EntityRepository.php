<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\DoctrineSortBundle\Sort\Repository;

use ChamberOrchestra\DoctrineSortBundle\Exception\RuntimeException;
use ChamberOrchestra\DoctrineSortBundle\Mapping\Configuration\SortConfiguration;
use ChamberOrchestra\DoctrineSortBundle\Sort\Orm\Pair;
use ChamberOrchestra\DoctrineSortBundle\Sort\Util\Utils;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\Mapping\ClassMetadata;
use Ds\Seq;

class EntityRepository
{
    /** @var array<string, int> */
    private array $maxSortOrder = [];
    private readonly string $identifierField;

    public function __construct(
        private readonly EntityManagerInterface $em,
        ClassMetadata $metadata,
        private readonly SortConfiguration $configuration,
    ) {
        $identifiers = $metadata->getIdentifier();

        if (1 !== \count($identifiers)) {
            throw new RuntimeException(\sprintf('Entity "%s" must have exactly one identifier field, got %d. Composite primary keys are not supported.', $metadata->getName(), \count($identifiers)));
        }

        $this->identifierField = $identifiers[0];
    }

    public function getMaxSortOrder(array $condition): int
    {
        $hash = Utils::hash($condition);

        if (!isset($this->maxSortOrder[$hash])) {
            $qb = $this->createQueryBuilder('n');
            $qb
                ->select(\sprintf('MAX(n.%s)', $this->configuration->getSortField()))
                ->setMaxResults(1);

            $this->addGroupingCondition($qb, $condition);

            $this->maxSortOrder[$hash] = (int) $qb->getQuery()->getSingleScalarResult();
        }

        return ++$this->maxSortOrder[$hash];
    }

    /**
     * @return Seq<Pair>
     */
    public function getCollection(array $condition, int $min, int $max): Seq
    {
        $idField = $this->identifierField;
        $field = $this->configuration->getSortField();

        $qb = $this->createQueryBuilder('n');
        // allow using SQL index
        $this->addGroupingCondition($qb, $condition);
        $qb
            ->select(\sprintf('NEW %s(n.%s, n.%s)', Pair::class, $idField, $field))
            ->andWhere($qb->expr()->between(\sprintf('n.%s', $field), ':left', ':right'))
            ->setParameter('left', $min)
            ->setParameter('right', $max)
            ->orderBy(\sprintf('n.%s', $field), 'ASC');

        /** @var list<Pair> $result */
        $result = $qb->getQuery()->useQueryCache(true)->getResult();

        return new Seq($result);
    }

    private function createQueryBuilder(string $alias): QueryBuilder
    {
        /** @var class-string $entityName */
        $entityName = $this->configuration->getEntityName();

        return $this->em->createQueryBuilder()->from($entityName, $alias);
    }

    /**
     * Without an explicit DBAL type an object identifier (Symfony Ulid/Uuid) is bound as a plain string and
     * never matches a binary/uuid column, so the identifier value is bound with the target id's own type.
     *
     * @return array{0: mixed, 1: string|null}
     */
    private function toBinding(string $field, mixed $value): array
    {
        $meta = $this->em->getClassMetadata($this->configuration->getEntityName());
        if ($meta->hasField($field)) {
            return [$value, $meta->getTypeOfField($field)];
        }
        if (\is_object($value) && $meta->isSingleValuedAssociation($field)) {
            $target = $this->em->getClassMetadata($meta->getAssociationTargetClass($field));
            $id = $this->em->getUnitOfWork()->getSingleIdentifierValue($value);
            if (null !== $id && null !== $type = $target->getTypeOfField($target->getSingleIdentifierFieldName())) {
                return [$id, $type];
            }
        }

        return [$value, null];
    }

    private function addGroupingCondition(QueryBuilder $qb, array $condition): void
    {
        $i = 0;
        foreach ($condition as $key => $value) {
            if (null === $value) {
                $qb->andWhere($qb->expr()->isNull(\sprintf('n.%s', $key)));
                continue;
            }
            [$value, $type] = $this->toBinding($key, $value);
            $qb
                ->andWhere($qb->expr()->eq(\sprintf('n.%s', $key), ':'.($param = 'group_param'.(++$i))))
                ->setParameter($param, $value, $type);
        }
    }
}
