<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Sort;

use ChamberOrchestra\DoctrineSortBundle\Sort\Util\Utils;
use PHPUnit\Framework\TestCase;

final class UtilsTest extends TestCase
{
    public function testHashHandlesScalarArrayAndObject(): void
    {
        $date = new \DateTimeImmutable('2024-01-01T00:00:00+00:00');
        $object = new \stdClass();

        $hash = Utils::hash(['foo', 123, $date, ['bar' => 'baz'], $object]);

        self::assertIsString($hash);
        self::assertSame(32, \strlen($hash));
    }

    public function testHashThrowsOnUnsupportedType(): void
    {
        $resource = \fopen('php://memory', 'r');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported condition value type: resource (stream)');

        try {
            Utils::hash([$resource]);
        } finally {
            \fclose($resource);
        }
    }

    public function testHashIsUnambiguousAcrossGroupBoundaries(): void
    {
        self::assertNotSame(
            Utils::hash(['x' => 'a|s:b', 'y' => 'c']),
            Utils::hash(['x' => 'a', 'y' => 'b|s:c']),
        );
    }

    public function testHashKeepsKeysTypesAndOrder(): void
    {
        self::assertNotSame(Utils::hash(['a' => 1]), Utils::hash(['b' => 1]));
        self::assertNotSame(Utils::hash(['a' => 1]), Utils::hash(['a' => '1']));
        self::assertNotSame(Utils::hash(['a' => true]), Utils::hash(['a' => 1]));
        self::assertNotSame(Utils::hash(['a' => null]), Utils::hash(['a' => 'n']));
        self::assertNotSame(Utils::hash(['a' => 1.0]), Utils::hash(['a' => 1]));
        self::assertNotSame(Utils::hash(['a' => 0.1 + 0.2]), Utils::hash(['a' => 0.3]));
        self::assertNotSame(Utils::hash(['a' => [1, 2]]), Utils::hash(['a' => [2, 1]]));
        self::assertSame(Utils::hash(['a' => 1, 'b' => 2]), Utils::hash(['a' => 1, 'b' => 2]));
    }

    public function testHashKeepsDatePrecisionAndInstant(): void
    {
        self::assertNotSame(
            Utils::hash(['d' => new \DateTimeImmutable('2024-01-01 10:00:00.000001')]),
            Utils::hash(['d' => new \DateTimeImmutable('2024-01-01 10:00:00.000002')]),
        );
        self::assertSame(
            Utils::hash(['d' => new \DateTime('2024-01-01 10:00:00.5')]),
            Utils::hash(['d' => new \DateTimeImmutable('2024-01-01 10:00:00.5')]),
        );
    }

    public function testHashObjectIdentityAndEnums(): void
    {
        $a = new \stdClass();
        $b = new \stdClass();

        self::assertSame(Utils::hash(['o' => $a]), Utils::hash(['o' => $a]));
        self::assertNotSame(Utils::hash(['o' => $a]), Utils::hash(['o' => $b]));
        self::assertNotSame(Utils::hash(['e' => Suit::Hearts]), Utils::hash(['e' => Suit::Spades]));
        self::assertSame(Utils::hash(['e' => Suit::Hearts]), Utils::hash(['e' => Suit::Hearts]));
    }
}

enum Suit: string
{
    case Hearts = 'h';
    case Spades = 's';
}
