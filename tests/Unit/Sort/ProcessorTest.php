<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Sort;

use ChamberOrchestra\DoctrineSortBundle\Mapping\Configuration\SortConfiguration;
use ChamberOrchestra\DoctrineSortBundle\Sort\Orm\ChangeSet;
use ChamberOrchestra\DoctrineSortBundle\Sort\Orm\Pair;
use ChamberOrchestra\DoctrineSortBundle\Sort\Processor;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\UnitOfWork;
use Doctrine\Persistence\Mapping\RuntimeReflectionService;
use Ds\Seq;
use PHPUnit\Framework\TestCase;

class ProcessorEntity
{
    public int $id = 1;
    public int $sortOrder = 1;
}

final class ProcessorTest extends TestCase
{
    public function testSetCorrectOrderUpdatesEntity(): void
    {
        [$metadata, $changeSet] = $this->mapping();
        $entity = new ProcessorEntity();

        $uow = $this->createMock(UnitOfWork::class);
        $uow->method('isEntityScheduled')->willReturn(true);
        $uow->expects(self::once())
            ->method('recomputeSingleEntityChangeSet')
            ->with($metadata, $entity);

        $query = $this->createStub(\Doctrine\ORM\Query::class);
        $query->method('setParameter')->willReturnSelf();
        $query->method('getResult')->willReturn([[$entity, 'fresh' => 0]]);

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getUnitOfWork')->willReturn($uow);
        $em->method('createQuery')->willReturn($query);

        $vector = new Seq([new Pair(1, 5)]);

        $processor = new Processor();
        $processor->setCorrectOrder($em, $changeSet, $vector);

        self::assertSame(5, $entity->sortOrder);
    }

    private function mapping(): array
    {
        $metadata = new ClassMetadata(ProcessorEntity::class);
        $metadata->initializeReflection(new RuntimeReflectionService());
        $metadata->mapField(['fieldName' => 'id', 'type' => 'integer', 'id' => true]);
        $metadata->mapField(['fieldName' => 'sortOrder', 'type' => 'integer']);
        $metadata->identifier = ['id'];
        $metadata->wakeupReflection(new RuntimeReflectionService());

        $config = new SortConfiguration();
        $config->mapField('sortOrder', [
            'groupBy' => [],
            'evictCollections' => [],
            'evictRegions' => [],
            'entityName' => ProcessorEntity::class,
        ]);

        $changeSet = new ChangeSet($metadata, $config);

        return [$metadata, $changeSet];
    }

    public function testPendingInsertionsAreNotSelectedEvenInAMixedBatch(): void
    {
        foreach ([false, true] as $mixed) {
            [$metadata, $set] = $this->mapping();
            $new = new ProcessorEntity();
            $existing = new ProcessorEntity();
            $existing->id = 2;
            $uow = $this->createMock(UnitOfWork::class);
            $uow->method('hasPendingInsertions')->willReturn(true);
            $uow->method('tryGetById')->willReturnMap([[1, ProcessorEntity::class, $new], [2, ProcessorEntity::class, $existing]]);
            $uow->method('isScheduledForInsert')->willReturnCallback(static fn (object $e): bool => $new === $e);
            $uow->expects(self::exactly($mixed ? 2 : 1))->method('recomputeSingleEntityChangeSet');
            $em = $this->createMock(EntityManagerInterface::class);
            $em->method('getUnitOfWork')->willReturn($uow);
            $em->expects(self::never())->method('find');
            $pairs = new Seq([new Pair(1, 5)]);
            if ($mixed) {
                $pairs->push(new Pair(2, 6));
                $query = $this->createMock(\Doctrine\ORM\Query::class);
                $query->expects(self::once())->method('setParameter')->with('ids', [2])->willReturnSelf();
                $query->method('getResult')->willReturn([[$existing, 'fresh' => 3]]);
                $em->expects(self::once())->method('createQuery')->willReturn($query);
            } else {
                $em->expects(self::never())->method('createQuery');
            }
            new Processor()->setCorrectOrder($em, $set, $pairs);
            self::assertSame(5, $new->sortOrder);
            self::assertSame($mixed ? 6 : 1, $existing->sortOrder);
        }
    }
}
