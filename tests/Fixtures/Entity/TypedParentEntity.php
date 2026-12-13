<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Fixtures\Entity;

use Doctrine\ORM\Mapping as ORM;
use Tests\Fixtures\Type\TypedId;

#[ORM\Entity]
class TypedParentEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'typed_id')]
    private TypedId $id;

    public function __construct(TypedId $id)
    {
        $this->id = $id;
    }

    public function getId(): TypedId
    {
        return $this->id;
    }
}
