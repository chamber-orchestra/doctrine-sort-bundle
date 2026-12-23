[![PHP Composer](https://github.com/chamber-orchestra/doctrine-sort-bundle/actions/workflows/php.yml/badge.svg)](https://github.com/chamber-orchestra/doctrine-sort-bundle/actions/workflows/php.yml)
[![codecov](https://codecov.io/gh/chamber-orchestra/doctrine-sort-bundle/graph/badge.svg)](https://codecov.io/gh/chamber-orchestra/doctrine-sort-bundle)
[![PHPStan](https://img.shields.io/badge/PHPStan-max-brightgreen)](https://phpstan.org/)
[![Latest Stable Version](https://poser.pugx.org/chamber-orchestra/doctrine-sort-bundle/v)](https://packagist.org/packages/chamber-orchestra/doctrine-sort-bundle)
[![License](https://poser.pugx.org/chamber-orchestra/doctrine-sort-bundle/license)](https://packagist.org/packages/chamber-orchestra/doctrine-sort-bundle)
![PHP 8.5](https://img.shields.io/badge/PHP-8.5-blue?logo=php)
![Doctrine ORM 3](https://img.shields.io/badge/Doctrine%20ORM-3-orange?logo=doctrine)
![Symfony 8](https://img.shields.io/badge/Symfony-8-purple?logo=symfony)

# Doctrine Sort Bundle

Symfony bundle for automatic sort order management in Doctrine ORM entities. Recalculates sort positions on every `EntityManager::flush()`, keeping ordered lists consistent without manual reindexing. Uses PHP attributes to mark the sort field, supports grouped ordering (e.g., per parent or category), and handles insertions, deletions, and reordering transparently.

## 8.2.5 — Transactional sorting

Transactional flushes read each Doctrine queue once and skip sorting for edits outside the position and grouping fields. Integer identifiers use batched position reads. Keep the explicit transaction around the flush for PostgreSQL group locking.

[Changes since v8.2.4](https://github.com/chamber-orchestra/doctrine-sort-bundle/compare/v8.2.4...v8.2.5)

## Features

- **Automatic reordering** — sort positions are recalculated on flush, no manual gaps or renumbering needed
- **Grouped sorting** — maintain independent sort orders per parent, category, or any relation via `groupBy`
- **PHP attribute configuration** — single `#[Sort]` attribute on your entity property, zero YAML/XML config
- **Drag-and-drop ready** — set the new position and flush; surrounding items shift automatically
- **Second-level cache support** — works with Doctrine SLC; optionally evict cache collections and query regions on sort changes
- **Change tracking policies** — compatible with both `DEFERRED_IMPLICIT` and `DEFERRED_EXPLICIT` tracking
- **Provided traits** — `SortTrait` and `SortByParentTrait` with convenience methods (`moveUp`, `moveDown`, `moveToBeginning`, `moveToEnd`)

## Installation

```bash
composer require chamber-orchestra/doctrine-sort-bundle
```

If Symfony Flex is enabled, the bundle is registered automatically. Otherwise, add it to `config/bundles.php`:

```php
return [
    // ...
    ChamberOrchestra\DoctrineSortBundle\ChamberOrchestraDoctrineSortBundle::class => ['all' => true],
];
```

## Quick Start

### 1. Mark a sort field

Add the `#[Sort]` attribute to any integer column. The bundle will automatically maintain sequential ordering starting from 1.

```php
use ChamberOrchestra\DoctrineSortBundle\Mapping\Attribute\Sort;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class TodoItem
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: 'integer', options: ['unsigned' => true, 'default' => 0])]
    #[Sort]
    private int $sortOrder = 0;

    // Setting sortOrder to 0 appends the item to the end of the list.
    // Setting sortOrder to 1 moves it to the beginning.
    // Any value in between inserts at that position; surrounding items shift automatically.
}
```

### 2. Grouped ordering

Maintain separate sort sequences per parent, category, or any relation:

```php
use ChamberOrchestra\DoctrineSortBundle\Mapping\Attribute\Sort;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Task
{
    #[ORM\ManyToOne]
    private ?Project $project = null;

    #[ORM\Column(type: 'integer', options: ['unsigned' => true, 'default' => 0])]
    #[Sort(groupBy: ['project'])]
    private int $sortOrder = 0;

    // Each project has its own independent sort sequence.
    // Moving a task to a different project removes it from the old sequence
    // and inserts it into the new one.
}
```

### 3. Using traits

For common cases, use the provided traits instead of writing boilerplate:

```php
use ChamberOrchestra\DoctrineSortBundle\Contracts\Entity\SortInterface;
use ChamberOrchestra\DoctrineSortBundle\Entity\SortTrait;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class TodoItem implements SortInterface
{
    use SortTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;
}
```

`SortTrait` provides `getSortOrder()`, `setSortOrder()`, and convenience methods:

| Method | Effect |
|---|---|
| `moveUp()` | Decrease sort position by 1 (minimum 1) |
| `moveDown()` | Increase sort position by 1 |
| `moveToBeginning()` | Set sort position to 1 |
| `moveToEnd()` | Set sort position to 0 (appends to end) |

`SortByParentTrait` extends `SortTrait` with a `$parent` ManyToOne field and `#[Sort(groupBy: ['parent'])]`.

## Attribute Options

```php
#[Sort(
    groupBy: ['parent'],           // Fields that define independent sort groups
    evictCollections: [             // Second-level cache collections to evict on change
        [ParentEntity::class, 'children'],
    ],
    evictRegions: ['my_query_region'], // Query cache regions to evict on change
    bulk: false,                       // Opt in to bulk position shifts (see "Large groups")
)]
```

| Option | Type | Default | Description |
|---|---|---|---|
| `groupBy` | `array` | `[]` | Entity field names that define sort groups. Each unique combination of group values has its own sort sequence. Supports `Column`, `ManyToOne`, and `ManyToMany` fields. |
| `evictCollections` | `array` | `[]` | List of `[FQCN, collectionField]` pairs. These Doctrine second-level cache collections are evicted when sort order changes. |
| `evictRegions` | `array` | `[]` | Query cache region names to evict when sort order changes. |
| `bulk` | `bool` | `false` | Shift neighbour rows with a few bulk `UPDATE` statements instead of one entity `UPDATE` per row. See "Large groups". |

## How It Works

1. The bundle listens to Doctrine's `onFlush` event
2. For each entity with a `#[Sort]` attribute that was inserted, updated, or deleted, it collects the changes
3. Overlapping changes within the same group are merged into ranges to minimize database queries
4. Affected entities are fetched and reordered in memory. Each range appends its positions to a shared result sequence, preserving its own starting offset and avoiding a copy of earlier groups.
5. Doctrine's `recomputeSingleEntityChangeSet()` ensures the corrected values are persisted in the same flush

This means you never need to manually manage gaps, shift items, or renumber sequences — just set the desired position and flush. Multiple reorder operations within a single flush or across multiple flushes in an explicit transaction are fully supported.

### Work per flush

`SortSubscriber` reads the insertion, update and deletion queues once each. Within a transaction it skips sort processing for updates that change neither the position nor any grouping field. Doctrine still writes the other changes. The subscriber reuses the mapping objects only within that flush. Grouped updates and deletions still get a fresh database read after the locks are acquired.

In a local PHP 8.6 and PostgreSQL 18 test on Apple Silicon, the subscriber and MetadataBundle changes together reduced median `flush()` time for 100 title edits from 5.15 to 3.95 ms, for 100 inserts into a group of 100 from 5.10 to 4.83 ms, and for reversing 100 positions from 7.32 to 6.89 ms. Each case used 24 timed flushes per variant within explicit transactions. Timing excluded setup, verification and rollback. At 20 rows, title edits took about 0.85 ms in both versions.

## Concurrency

Positions are read in `onFlush`, before Doctrine opens its own transaction, so a plain `$em->flush()` cannot
protect concurrent writers: two requests inserting into one group can both read the same `MAX` and get the same
position, and two reorders can overwrite each other. This is the limitation of the plain path and it is unchanged.

To make a change safe, open the transaction yourself and flush inside it:

```php
$em->wrapInTransaction(static function () use ($em, $item): void {
    $item->setSortOrder(1);
    $em->flush();
});
```

On PostgreSQL the bundle then takes a transaction-level advisory lock per affected group (old and new group of every
change, in one stable order across all processes, so transactions touching several groups do not deadlock) before it reads
any position. The locks are released by your `COMMIT`/`ROLLBACK`, so reading, calculation, writing and commit are covered.
Notes:

- the transaction must run at `READ COMMITTED` (the PostgreSQL default); other levels throw, because the snapshot
  would be taken before the lock is granted;
- code that reads positions itself before the flush (for example to compute a target) is not covered by the lock;
- the bundle first reads the sort value and the grouping columns (plain fields and single-column to-one associations) of updated and deleted entities from the database, locks the complete set of old and new groups in one stable order, and re-reads them under the locks; those database values, not the ones the entity was loaded with, are the "old" position and group (a stale entity whose group was changed by another transaction is sorted in its current group; a group you change on purpose is still honoured). If a group moved between the first read and the locks, the flush throws `RuntimeException` before any position is written and the whole transaction must be retried. Composite-join and inverse-side associations are not re-read; the positions of the neighbours the bundle shifts are refreshed;
- for integer primary keys each read phase fetches up to 256 affected rows per entity class and query. For example, reversing a group of 100 rows uses two position queries, one before the lock and one after it. Rows without grouping fields require only the second read. Other identifier types use individual lookups. The batch size does not limit the number of changes in a flush.
- the lock order is stable only within one `flush()`: a transaction that flushes several times takes locks per flush, so two transactions flushing group A then B and B then A can still deadlock; put all changes of one transaction into a single flush or always touch groups in the same order;
- other platforms (MySQL, SQLite, ...) are not locked by the bundle; use your own locking there;
- set `lock_timeout` if you do not want writers to wait indefinitely.

## Large groups

When you append new entities with assigned IDs, the processor reuses scheduled insertions from the UnitOfWork. Existing rows still get a fresh position read. After sorting changes, the bundle checks each interval against the last merged interval, so merging takes one pass even for many separate moves.

Moving or inserting at the front of a group rewrites every following row. By default each row is one entity `UPDATE`
(measured on PostgreSQL, a 5000-row group: 5000 `UPDATE` statements, about 0.65 s, 33 MB peak). With `bulk: true`
the same change takes 10 `UPDATE ... CASE` statements, about 0.08 s and 16 MB peak (same machine, no 2nd-level cache).

Bulk mode skips the entity update of the shifted neighbours, so it is used only when it is unobservable. It falls back to
the default behaviour when any of these hold: no transaction is open (see above), the entity is versioned, has a
second-level cache, uses inheritance, or any `preUpdate`/`postUpdate` lifecycle callback, entity listener or event
listener exists. Entities you changed yourself, and new ones, always take the normal path. Neighbours already in the
UnitOfWork get their new position without becoming dirty.

Add a composite index on the group fields plus the sort field (for example `#[ORM\Index(columns: ['category', 'sort_order'])]`);
the range reads filter by group and `BETWEEN` on the sort field. This was not verified with `EXPLAIN` here.

## Upgrade notes

- `Utils::hash()` encodes group conditions differently, so hashes differ from earlier versions. They are only used
  in memory during a flush; nothing is persisted, there is nothing to migrate or invalidate.
- `SortSubscriber` keeps its state per `EntityManager` instance and drops it at the start of every flush.
- New optional attribute argument `bulk`; metadata cached by the previous version simply lacks it and means `false`.
- No database migration is required.

## Compatibility

| Bundle | PHP | Symfony | Doctrine ORM |
|---|---|---|---|
| 8.0 | ^8.5 | 8.0 | 3.6+ |

## Running Tests

```bash
composer test
```

Benchmarks (`composer bench`) run PHPBench from a pinned, sha256-verified PHAR through `bin/phpbench`. PHPBench is not a Composer dependency (it needs the abandoned `doctrine/annotations`). The launcher looks for the PHAR in `tools/phpbench/` of the Chamber Orchestra monorepo, two levels above the bundle; in a standalone clone set `PHPBENCH_PHAR=/path/to/phpbench-1.7.1.phar` (PHPBench 1.7.1, sha256 `c2f1d383039733ffa0bed4b106189bc19efd52d43299d8f70792daa0719a48ab`).

Concurrency tests need PostgreSQL and are skipped on the default in-memory SQLite:

```bash
SORT_TEST_DB_URL='pgsql://user:pass@host:5432/sort_test' composer test
```

## License

MIT
