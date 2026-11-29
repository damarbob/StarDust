<?php

declare(strict_types=1);

namespace StarDust\Watcher;

use PDO;
use StarDust\Slot\IndexedSlotPredicate;
use StarDust\Support\PdoQuery;
use StarDust\Support\TableNames;

/**
 * Reads `stardust_slot_assignments` and computes the per-family /
 * global slot capacity snapshot the Watcher's tick uses to decide
 * whether to provision.
 *
 * Reports facts only; the policy lives in {@see ProvisioningPlanner}.
 * That split is why this class stays demand-agnostic — it counts
 * indexed inventory for all four families, and narrowing to the
 * families anyone is actually waiting on is pure arithmetic the
 * planner does.
 *
 * Three statements per poll, however many pages there are: the slot
 * rows with their page table, then one read of which page columns are
 * indexed, then a count of distinct pages (a different grain, since the
 * sum of per-family distincts is not the global distinct). The totals
 * are added up in PHP.
 *
 * **Indexedness is not asked of MySQL once per slot row.** An earlier
 * version put the predicate's SQL form in the query, and MySQL ran that
 * correlated data-dictionary lookup for every slot row:
 * about 8.3 s at 1,076 pages, which was the whole tick. The dictionary
 * is now read once and joined in PHP through
 * {@see IndexedSlotPredicate::isIndexed()}. The registry rows are read
 * first and the dictionary second, in that order on purpose (see
 * {@see IndexedSlotPredicate::indexedSlotsByPage()}).
 *
 * The `JOIN stardust_pages` cannot change the global totals: `page_id`
 * is `NOT NULL` with an FK to `stardust_pages`, so the join is total.
 */
final class CapacityReporter
{
    private const FAMILIES = ['str', 'int', 'num', 'dt'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNames $tables = new TableNames(),
    ) {
    }

    public function report(): CapacitySnapshot
    {
        $stmt = PdoQuery::run($this->pdo,
            'SELECT a.slot_type, p.table_name, a.slot_column, (a.status = \'free\') AS is_free'
            . ' FROM ' . $this->tables->slotAssignments . ' a'
            . ' JOIN ' . $this->tables->pages . ' p ON p.id = a.page_id'
        );
        $slots = $stmt->fetchAll(PDO::FETCH_NUM);

        // After the registry read, never before it.
        $indexed = IndexedSlotPredicate::indexedSlotsByPage($this->pdo, $this->tables);

        $freeByFamily         = array_fill_keys(self::FAMILIES, 0);
        $totalByFamily        = array_fill_keys(self::FAMILIES, 0);
        $indexedFreeByFamily  = array_fill_keys(self::FAMILIES, 0);
        $indexedTotalByFamily = array_fill_keys(self::FAMILIES, 0);
        $totalFree = 0;
        $totalSlots = 0;

        foreach ($slots as [$slotType, $pageTable, $slotColumn, $isFree]) {
            $family = (string) $slotType;
            $free   = (int) $isFree;
            $usable = IndexedSlotPredicate::isIndexed($indexed, (string) $pageTable, (string) $slotColumn) ? 1 : 0;

            $totalByFamily[$family]        = ($totalByFamily[$family] ?? 0) + 1;
            $freeByFamily[$family]         = ($freeByFamily[$family] ?? 0) + $free;
            $indexedTotalByFamily[$family] = ($indexedTotalByFamily[$family] ?? 0) + $usable;
            $indexedFreeByFamily[$family]  = ($indexedFreeByFamily[$family] ?? 0) + $usable * $free;

            $totalSlots++;
            $totalFree += $free;
        }

        $pagesInspected = (int) PdoQuery::run(
            $this->pdo,
            'SELECT COUNT(DISTINCT page_id) FROM ' . $this->tables->slotAssignments,
        )->fetchColumn();

        return new CapacitySnapshot(
            freeByFamily: $freeByFamily,
            totalByFamily: $totalByFamily,
            totalFree: $totalFree,
            totalSlots: $totalSlots,
            pagesInspected: $pagesInspected,
            indexedFreeByFamily: $indexedFreeByFamily,
            indexedTotalByFamily: $indexedTotalByFamily,
        );
    }
}
