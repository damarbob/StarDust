<?php

declare(strict_types=1);

namespace StarDust\Slot;

use PDO;
use StarDust\Support\LikePattern;
use StarDust\Support\StringKeyLayout;
use StarDust\Support\TableNames;

/**
 * The single definition of "this slot column is indexed".
 *
 * Two consumers ask the question and they MUST ask it identically:
 * {@see SlotReserver} filters reservation candidates with it, and the
 * Watcher's capacity reporter counts usable inventory with it. If the
 * two ever drift, the Watcher reports capacity the reserver refuses —
 * a page looks provisioned-and-healthy while every reservation against
 * it returns `null`. Hence one shared string rather than two literals.
 *
 * The predicate answers "does this column participate in ANY index on
 * its page?", not "does it carry the `(tenant_id, slot)` composite?".
 * For engine-built pages the two are equivalent: {@see PageProvisioner}
 * emits only `PRIMARY KEY (entry_id)`, `ix_<table>_tenant (tenant_id)`,
 * and one `ix_<table>_<slot> (tenant_id, <slot>)` per filterable slot,
 * so a slot column appears in an index only when it was named at
 * provisioning time. An operator-added single-column index on a slot
 * would also be accepted — by both consumers alike, which is the point.
 *
 * **A string slot on a key page is indexed through its key column** (ADR
 * 0057). `i_str_01` is in no index there, and `i_str_01_k` is, so the
 * predicate accepts the slot column or its key column. This had to land
 * before any key page could be built: without it the reserver refuses
 * every string slot on a key page, the capacity reporter counts none of
 * them as usable, and the Watcher provisions another page on every tick.
 * It is also what an older release still gets wrong, so a rolling upgrade
 * finishes before the first key page is built.
 *
 * Reading `information_schema` is the cost of the registry not
 * persisting the emitted index set: `PageProvisioner` logs
 * `filterable_slots` but stores it nowhere. A future schema change
 * (`stardust_slot_assignments.is_indexed`, written at inventory-insert
 * time) would let both consumers drop the data-dictionary dependency;
 * this class is the seam that keeps that a one-file migration.
 *
 * **Two forms of the same question.** {@see self::existsSql()} asks it
 * about the rows one statement touches, which suits the reserver: it
 * filters a handful of candidates. It is the wrong shape for a consumer
 * that needs every slot row, because MySQL runs the correlated subquery
 * once per row, and each run is a data-dictionary lookup. Measured at
 * 1,076 pages and 20,444 slot rows, the Watcher's capacity query spent
 * about 8.3 s in it, which was the whole tick.
 * {@see self::indexedSlotsByPage()} reads the dictionary once and
 * {@see self::isIndexed()} answers per row in PHP, which took 158 ms on
 * the same database. `IndexedSlotPredicateTest` runs both forms against
 * one set of pages and fails if they disagree.
 */
final class IndexedSlotPredicate
{
    private function __construct()
    {
    }

    /**
     * SQL `EXISTS (...)` fragment testing that the slot column of
     * `$assignmentAlias` is indexed on the page table named by
     * `$pageAlias`.
     *
     * Takes aliases rather than being a bare constant so each call site
     * keeps its own naming; the defaults match `SlotReserver`'s.
     *
     * @param string $assignmentAlias alias of `stardust_slot_assignments`
     * @param string $pageAlias       alias of `stardust_pages`
     */
    public static function existsSql(string $assignmentAlias = 'a', string $pageAlias = 'p'): string
    {
        $slot = "{$assignmentAlias}.slot_column";
        $key  = "CONCAT({$slot}, '" . StringKeyLayout::KEY_SUFFIX . "')";

        return 'EXISTS ('
            . '   SELECT 1 FROM information_schema.STATISTICS s'
            . '   WHERE s.TABLE_SCHEMA = DATABASE()'
            . "     AND s.TABLE_NAME = {$pageAlias}.table_name"
            . "     AND s.COLUMN_NAME IN ({$slot}, {$key})"
            . ' )';
    }

    /**
     * Every column that takes part in an index on one of this
     * installation's page tables, in one data-dictionary read.
     *
     * Pass the result to {@see self::isIndexed()}. **Read the registry
     * first and this second.** A page table is created before its
     * inventory rows are inserted and never dropped, so a slot row seen
     * in the registry always has its table in a dictionary read taken
     * afterwards. The other order can miss a page provisioned in
     * between, and the slots of that page would count as unindexed.
     *
     * Names are lower-cased, which matches the case-insensitive
     * comparison {@see self::existsSql()} gets from the dictionary's
     * collation. An engine-built page uses lowercase throughout.
     *
     * @return array<string, array<string, true>> page table name ⇒ indexed column name ⇒ true
     */
    public static function indexedSlotsByPage(PDO $pdo, TableNames $tables): array
    {
        $stmt = $pdo->prepare(
            'SELECT DISTINCT s.TABLE_NAME, s.COLUMN_NAME'
            . ' FROM information_schema.STATISTICS s'
            . ' WHERE s.TABLE_SCHEMA = DATABASE()'
            . "   AND s.TABLE_NAME LIKE ? ESCAPE '\\\\'"
            . '   AND s.COLUMN_NAME IS NOT NULL'
        );
        $stmt->execute([LikePattern::escapedPrefix($tables->pageNamePrefix())]);

        $byPage = [];
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$table, $column]) {
            $byPage[strtolower((string) $table)][strtolower((string) $column)] = true;
        }

        return $byPage;
    }

    /**
     * The row-level answer to the question {@see self::existsSql()} asks
     * in SQL, from a map built by {@see self::indexedSlotsByPage()}: the
     * slot column or its key column is in some index on the page.
     *
     * @param array<string, array<string, true>> $byPage
     */
    public static function isIndexed(array $byPage, string $pageTable, string $slotColumn): bool
    {
        $columns = $byPage[strtolower($pageTable)] ?? null;
        if ($columns === null) {
            return false;
        }
        $slot = strtolower($slotColumn);

        return isset($columns[$slot]) || isset($columns[$slot . StringKeyLayout::KEY_SUFFIX]);
    }
}
