<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\DoctrineSortBundle\Mapping\Attribute;

use Doctrine\ORM\Mapping\MappingAttribute;

#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class Sort implements MappingAttribute
{
    public function __construct(
        public array $groupBy = [],
        public array $evictCollections = [],
        public array $evictRegions = [],
        /**
         * Opt in to shifting neighbour rows with bulk UPDATE statements instead of one entity UPDATE per row.
         * Neighbours then skip preUpdate/postUpdate events, version increments and second-level cache updates;
         * the bundle falls back to entity updates whenever it detects any of those, or no transaction is open.
         */
        public bool $bulk = false,
    ) {
        foreach ($groupBy as $field) {
            if (!\is_string($field)) {
                throw new \InvalidArgumentException('Each "groupBy" element must be a string.');
            }
        }

        foreach ($evictCollections as $entry) {
            if (!\is_array($entry) || 2 !== \count($entry) || !\is_string($entry[0]) || !\is_string($entry[1])) {
                throw new \InvalidArgumentException('Each "evictCollections" element must be a 2-element array of [string, string].');
            }
        }

        foreach ($evictRegions as $region) {
            if (!\is_string($region)) {
                throw new \InvalidArgumentException('Each "evictRegions" element must be a string.');
            }
        }
    }
}
