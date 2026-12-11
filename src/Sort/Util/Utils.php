<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\DoctrineSortBundle\Sort\Util;

class Utils
{
    /**
     * Hashes a grouping condition. Keys, value types and value boundaries are part of the
     * hashed canonical form, so distinct conditions never share an encoding.
     * Objects are identified by spl_object_id(): stable while the object is alive,
     * which holds for entities inside one UnitOfWork (it keeps one instance per identity).
     *
     * @param array<array-key, mixed> $values
     */
    public static function hash(array $values): string
    {
        return \hash('xxh128', self::encode($values));
    }

    private static function encode(mixed $value): string
    {
        return match (true) {
            null === $value => 'n;',
            \is_scalar($value) => \serialize($value),
            $value instanceof \DateTimeInterface => 'D'.\serialize($value->format('Y-m-d\TH:i:s.uP')),
            $value instanceof \UnitEnum => 'E'.\serialize($value::class.'::'.$value->name),
            \is_object($value) => 'o'.\spl_object_id($value).';',
            \is_array($value) => self::encodeArray($value),
            default => throw new \InvalidArgumentException(\sprintf('Unsupported condition value type: %s', \get_debug_type($value))),
        };
    }

    /**
     * @param array<array-key, mixed> $values
     */
    private static function encodeArray(array $values): string
    {
        $out = 'a'.\count($values).'{';
        foreach ($values as $key => $value) {
            $out .= \serialize($key).self::encode($value);
        }

        return $out.'}';
    }
}
