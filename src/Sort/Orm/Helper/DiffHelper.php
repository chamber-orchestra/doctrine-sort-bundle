<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\DoctrineSortBundle\Sort\Orm\Helper;

use ChamberOrchestra\DoctrineSortBundle\Mapping\Configuration\SortConfiguration;
use ChamberOrchestra\MetadataBundle\Helper\MetadataArgs;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\ToOneOwningSideMapping;

class DiffHelper
{
    /** @var array<int, array<string, mixed>> object id => column values read from the database under the group lock */
    private array $fresh = [];

    public function __construct(
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * Re-reads the sort and the plain grouping columns of an updated/deleted entity. Entities are usually
     * loaded before the group lock is taken, so the loaded values may be stale; once the lock is held
     * the database row is the truth for the "old" position and group. Single-column to-one associations
     * are re-read by identifier and resolved to the managed reference.
     *
     * @return bool whether a grouping value differs from the one the loaded state implied
     */
    public function refresh(MetadataArgs $args): bool
    {
        /** @var SortConfiguration $config */
        $config = $args->configuration;
        $meta = $args->getClassMetadata();
        $entity = $args->entity;
        $ids = $meta->getIdentifierValues($entity);
        if (1 !== \count($ids)) {
            return false;
        }

        $fields = [$config->getSortField()];
        foreach ($config->getGroupingFields() as $field) {
            if ($meta->hasField($field) || $this->isSimpleAssociation($meta, $field)) {
                $fields[] = $field;
            }
        }
        $select = [];
        foreach ($fields as $i => $field) {
            $select[] = $meta->hasField($field) ? \sprintf('e.%s AS f%d', $field, $i) : \sprintf('IDENTITY(e.%s) AS f%d', $field, $i);
        }
        $dql = \sprintf('SELECT %s FROM %s e WHERE e.%s = :id', \implode(', ', $select), $meta->getName(), \array_key_first($ids));
        /** @var array<string, mixed>|null $row */
        $row = $this->em->createQuery($dql)->setParameter('id', \reset($ids))->getOneOrNullResult(AbstractQuery::HYDRATE_SCALAR);
        if (null === $row) {
            return false;
        }

        [$before] = $this->getGroupingFieldChangeSet($args);
        $values = [];
        foreach ($fields as $i => $field) {
            $value = $row['f'.$i];
            $values[$field] = $meta->hasField($field) || null === $value
                ? $value
                : $this->em->getReference($meta->getAssociationTargetClass($field), $this->toPhpIdentifier($meta, $field, $value));
        }
        $this->fresh[\spl_object_id($entity)] = $values;
        [$after] = $this->getGroupingFieldChangeSet($args);

        foreach ($after as $field => $value) {
            if (\is_object($value) || \is_object($before[$field])) {
                if ($value !== $before[$field]) {
                    return true;
                }
            } elseif ($value != $before[$field]) {
                return true;
            }
        }

        return false;
    }

    /** IDENTITY() yields the raw database scalar; the reference needs the target identifier's PHP value (UUID, ULID, custom type). */
    private function toPhpIdentifier(ClassMetadata $meta, string $field, mixed $raw): mixed
    {
        $target = $this->em->getClassMetadata($meta->getAssociationTargetClass($field));
        $type = $target->getTypeOfField($target->getSingleIdentifierFieldName());

        return null === $type ? $raw : Type::getType($type)->convertToPHPValue($raw, $this->em->getConnection()->getDatabasePlatform());
    }

    private function isSimpleAssociation(ClassMetadata $meta, string $field): bool
    {
        if (!$meta->isSingleValuedAssociation($field)) {
            return false;
        }
        $mapping = $meta->getAssociationMapping($field);

        return $mapping instanceof ToOneOwningSideMapping && 1 === \count($mapping->joinColumns);
    }

    /**
     * @return array{0: int|null, 1: int|null}
     */
    public function getSortFieldChangeSet(MetadataArgs $args): array
    {
        $uow = $this->em->getUnitOfWork();
        /** @var array<string, array{0: mixed, 1: mixed}> $set */
        $set = $uow->getEntityChangeSet($entity = $args->entity);
        /** @var SortConfiguration $config */
        $config = $args->configuration;
        $sortField = $config->getSortField();

        $fresh = $this->fresh[\spl_object_id($entity)] ?? [];
        if (isset($set[$sortField])) {
            /** @var array{0: int|null, 1: int|null} */
            return [$fresh[$sortField] ?? $set[$sortField][0], $set[$sortField][1]];
        }

        /** @var int|null $value */
        $value = $fresh[$sortField] ?? $args->getClassMetadata()->getFieldValue($entity, $sortField);

        return [$value, $value];
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public function getGroupingFieldChangeSet(MetadataArgs $args): array
    {
        $uow = $this->em->getUnitOfWork();
        /** @var array<string, array{0: mixed, 1: mixed}> $set */
        $set = $uow->getEntityChangeSet($entity = $args->entity);
        /** @var SortConfiguration $config */
        $config = $args->configuration;
        $fresh = $this->fresh[\spl_object_id($entity)] ?? [];

        /** @var array<string, mixed> $oldCondition */
        $oldCondition = [];
        /** @var array<string, mixed> $newCondition */
        $newCondition = [];
        foreach ($config->getGroupingFields() as $field) {
            if (isset($set[$field])) {
                [$old, $new] = $set[$field];
                $oldCondition[$field] = \array_key_exists($field, $fresh) ? $fresh[$field] : $old;
                $newCondition[$field] = $new;

                continue;
            }

            $value = \array_key_exists($field, $fresh) ? $fresh[$field] : $args->getClassMetadata()->getFieldValue($entity, $field);
            $oldCondition[$field] = $newCondition[$field] = $value;
        }

        return [$oldCondition, $newCondition];
    }

    public function hasChangedFields(MetadataArgs $args): bool
    {
        $uow = $this->em->getUnitOfWork();
        /** @var array<string, array{0: mixed, 1: mixed}> $set */
        $set = $uow->getEntityChangeSet($args->entity);
        /** @var SortConfiguration $config */
        $config = $args->configuration;

        if (isset($set[$config->getSortField()])) {
            return true;
        }

        return \array_any($config->getGroupingFields(), static fn (string $field) => isset($set[$field]));
    }
}
