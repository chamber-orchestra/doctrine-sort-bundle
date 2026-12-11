<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Doctrine\ORM\EntityManagerInterface;
use Tests\Fixtures\Entity\SimpleSortableEntity;
use Tests\Integrational\TestKernel;

require dirname(__DIR__, 3).'/vendor/autoload.php';

/** @var array{op: string, id: int, pos?: int} $job */
$job = json_decode($argv[1], true, 512, \JSON_THROW_ON_ERROR);

$kernel = new TestKernel('test', true);
$kernel->boot();
/** @var EntityManagerInterface $em */
$em = $kernel->getContainer()->get('doctrine')->getManager();

$em->wrapInTransaction(static function () use ($em, $job): void {
    if ('insert' === $job['op']) {
        $em->persist(new SimpleSortableEntity($job['id'], $job['pos'] ?? 0));
    } else {
        $em->find(SimpleSortableEntity::class, $job['id'])->setSortOrder($job['pos']);
    }
    $em->flush();
});

echo "done\n";
