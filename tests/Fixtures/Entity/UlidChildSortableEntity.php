<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Fixtures\Entity;

use ChamberOrchestra\DoctrineSortBundle\Contracts\Entity\SortInterface;
use ChamberOrchestra\DoctrineSortBundle\Mapping\Attribute\Sort;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class UlidChildSortableEntity implements SortInterface
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    private int $id;

    #[ORM\ManyToOne(targetEntity: UlidParentEntity::class)]
    private ?UlidParentEntity $parent = null;

    #[ORM\Column(type: 'integer', options: ['unsigned' => true, 'default' => 0])]
    #[Sort(groupBy: ['parent'])]
    private int $sortOrder;

    public function __construct(int $id, ?UlidParentEntity $parent = null, int $sortOrder = 0)
    {
        $this->id = $id;
        $this->parent = $parent;
        $this->sortOrder = $sortOrder;
    }

    public function getParent(): ?UlidParentEntity
    {
        return $this->parent;
    }

    public function setParent(?UlidParentEntity $parent): void
    {
        $this->parent = $parent;
    }

    public function getSortOrder(): int
    {
        return $this->sortOrder;
    }

    public function setSortOrder(int $sortOrder): void
    {
        $this->sortOrder = $sortOrder;
    }
}
