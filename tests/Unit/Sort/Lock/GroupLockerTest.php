<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Sort\Lock;

use ChamberOrchestra\DoctrineSortBundle\Exception\RuntimeException;
use ChamberOrchestra\DoctrineSortBundle\Sort\Lock\GroupLocker;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class GroupLockerTest extends TestCase
{
    public function testLocksAreTakenOncePerGroupInStableOrder(): void
    {
        $groups = [
            ['t', 'pos', ['c' => 'b']],
            ['t', 'pos', ['c' => 'a']],
            ['t', 'pos', ['c' => 'b']],
            ['t', 'pos', ['c' => 'c']],
        ];

        $forward = $this->lockedKeys($groups);
        $backward = $this->lockedKeys(\array_reverse($groups));

        self::assertCount(3, $forward);
        self::assertSame($forward, $backward);
        $sorted = $forward;
        \sort($sorted);
        self::assertSame($sorted, $forward);
    }

    public function testNothingIsLockedOutsideTransaction(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(false);
        $connection->expects(self::never())->method('executeQuery');

        new GroupLocker()->lock($this->em($connection), [['t', 'pos', []]]);
    }

    public function testNothingIsLockedOnOtherPlatforms(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('getDatabasePlatform')->willReturn(new SQLitePlatform());
        $connection->expects(self::never())->method('executeQuery');

        new GroupLocker()->lock($this->em($connection), [['t', 'pos', []]]);
    }

    public function testRejectsHigherIsolationLevels(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $connection->method('fetchOne')->willReturn('repeatable read');
        $connection->expects(self::never())->method('executeQuery');

        $this->expectException(RuntimeException::class);

        new GroupLocker()->lock($this->em($connection), [['t', 'pos', []]]);
    }

    /**
     * @param list<array{0: string, 1: string, 2: array<string, mixed>}> $groups
     *
     * @return list<int>
     */
    private function lockedKeys(array $groups): array
    {
        $keys = [];
        $connection = $this->createStub(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $connection->method('fetchOne')->willReturn('read committed');
        $connection->method('executeQuery')->willReturnCallback(function (string $sql, array $params) use (&$keys) {
            self::assertSame('SELECT pg_advisory_xact_lock(?)', $sql);
            $keys[] = $params[0];

            return $this->createStub(\Doctrine\DBAL\Result::class);
        });

        new GroupLocker()->lock($this->em($connection), $groups);

        return $keys;
    }

    private function em(Connection $connection): EntityManagerInterface
    {
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);

        return $em;
    }
}
