<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\EventSubscriber;

use ChamberOrchestra\DoctrineSortBundle\EventSubscriber\SortSubscriber;
use ChamberOrchestra\DoctrineSortBundle\Mapping\Configuration\SortConfiguration;
use ChamberOrchestra\DoctrineSortBundle\Sort\Orm\ChangeSetMap;
use ChamberOrchestra\MetadataBundle\Helper\MetadataArgs;
use ChamberOrchestra\MetadataBundle\Mapping\ExtensionMetadataInterface;
use Doctrine\ORM\Cache;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\Mapping\RuntimeReflectionService;
use PHPUnit\Framework\TestCase;

class SortSubscriberEntity
{
    public int $id = 1;
    public int $sortOrder = 1;
}

final class SortSubscriberTest extends TestCase
{
    public function testTransactionScansEachQueueOnceAndDoesNotRetainTheBatch(): void
    {
        $subscriber = new class extends SortSubscriber {
            public array $calls = [0, 0, 0];

            protected function getScheduledEntityInsertions(EntityManagerInterface $em, string $class): array
            {
                ++$this->calls[0];

                return [];
            }

            protected function getScheduledEntityUpdates(EntityManagerInterface $em, string $class): array
            {
                ++$this->calls[1];

                return [];
            }

            protected function getScheduledEntityDeletions(EntityManagerInterface $em, string $class): array
            {
                ++$this->calls[2];

                return [];
            }
        };
        $connection = $this->createStub(\Doctrine\DBAL\Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('getDatabasePlatform')->willReturn(new \Doctrine\DBAL\Platforms\PostgreSQLPlatform());
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        for ($i = 1; $i <= 2; ++$i) {
            $subscriber->onFlush(new \Doctrine\ORM\Event\OnFlushEventArgs($em));
            self::assertSame([$i, $i, $i], $subscriber->calls);
            $subscriber->postFlush(new PostFlushEventArgs($em));
        }
    }

    public function testPostFlushResetsCaches(): void
    {
        $subscriber = new SortSubscriber();

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getCache')->willReturn(null);
        $id = \spl_object_id($em);

        foreach (['collectors', 'changeSetMaps', 'sorters', 'repositoryFactory'] as $property) {
            $this->setPrivateProperty($subscriber, $property, [$id => 'mine', -1 => 'other manager']);
        }

        $subscriber->postFlush(new PostFlushEventArgs($em));

        foreach (['collectors', 'changeSetMaps', 'sorters', 'repositoryFactory'] as $property) {
            self::assertSame([-1 => 'other manager'], $this->getPrivateProperty($subscriber, $property));
        }
    }

    public function testPostFlushEvictsConfiguredCacheRegions(): void
    {
        $metadata = new ClassMetadata(SortSubscriberEntity::class);
        $metadata->initializeReflection(new RuntimeReflectionService());
        $metadata->mapField(['fieldName' => 'id', 'type' => 'integer', 'id' => true]);
        $metadata->mapField(['fieldName' => 'sortOrder', 'type' => 'integer']);
        $metadata->identifier = ['id'];
        $metadata->wakeupReflection(new RuntimeReflectionService());

        $config = new SortConfiguration();
        $config->mapField('sortOrder', [
            'groupBy' => [],
            'evictCollections' => [[SortSubscriberEntity::class, 'items']],
            'evictRegions' => ['region_a'],
            'entityName' => SortSubscriberEntity::class,
        ]);

        $cache = $this->createMock(Cache::class);
        $cache->expects(self::once())
            ->method('evictCollectionRegion')
            ->with(SortSubscriberEntity::class, 'items');
        $cache->expects(self::once())
            ->method('evictQueryRegion')
            ->with('region_a');

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getCache')->willReturn($cache);
        $em->expects(self::atLeastOnce())->method('getClassMetadata')->with(SortSubscriberEntity::class)->willReturn($metadata);

        $extension = $this->createStub(ExtensionMetadataInterface::class);
        $args = new MetadataArgs($em, $extension, $config, new SortSubscriberEntity());

        $map = new ChangeSetMap();
        $map->getChangeSet($args);

        $subscriber = new SortSubscriber();
        $this->setPrivateProperty($subscriber, 'changeSetMaps', [\spl_object_id($em) => $map]);

        $subscriber->postFlush(new PostFlushEventArgs($em));
    }

    private function setPrivateProperty(object $subject, string $property, mixed $value): void
    {
        $setter = function (string $property, mixed $value): void {
            $this->{$property} = $value;
        };

        $setter->bindTo($subject, $subject::class)($property, $value);
    }

    private function getPrivateProperty(object $subject, string $property): mixed
    {
        $getter = fn (string $property): mixed => $this->{$property};

        return $getter->bindTo($subject, $subject::class)($property);
    }
}
