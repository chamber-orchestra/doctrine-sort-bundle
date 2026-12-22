<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\DoctrineSortBundle\Sort\Orm;

class Update
{
    /** @var list<Pair> */
    private array $insertions = [];
    /** @var list<Pair> */
    private array $deletions = [];

    public function __construct(
        private readonly array $condition = [],
    ) {
    }

    public function addInsertion(Pair $pair): void
    {
        $this->insertions[] = $pair;
    }

    public function addDeletion(Pair $pair): void
    {
        $this->deletions[] = $pair;
    }

    public function getCondition(): array
    {
        return $this->condition;
    }

    /**
     * @return Range[]
     */
    public function getRanges(): array
    {
        $sort = static fn (Pair $a, Pair $b): int => $a->order <=> $b->order;
        $insertions = $this->insertions;
        \usort($insertions, $sort);

        $deletions = $this->deletions;
        \usort($deletions, $sort);

        $ranges = [];
        $last = null;
        $count = \max(\count($deletions), \count($insertions));
        for ($i = 0; $i < $count; ++$i) {
            $ins = $insertions[$i] ?? null;
            $del = $deletions[$i] ?? null;
            // Both inputs are sorted, so the next minimum cannot move left.
            // Only the last range can still overlap or touch this pair.
            if (null !== $last && $last->contains($ins, $del)) {
                $last->add($ins, $del);
                continue;
            }
            $ranges[] = $last = new Range($ins, $del);
        }

        return $ranges;
    }
}
