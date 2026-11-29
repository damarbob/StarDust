<?php

declare(strict_types=1);

namespace StarDust\Slot;

use PDO;
use StarDust\Support\TableNames;

/**
 * Free *indexed* slots, per page per family.
 *
 * The one definition of "capacity a filterable field could actually
 * claim on this page", shared by ADR 0033's compaction planner and ADR
 * 0031's spread advisory. Both need the same number for the same
 * reason: `excess_pages → 0` is compaction's stated success criterion,
 * so the metric that says a model needs compacting and the operation
 * that compacts it must be counting one thing.
 *
 * **The index restriction is not optional.** A field holding one of
 * these slots is filterable, so ADR 0016 commitment 1 and ADR 0004
 * require the column to carry an index — the pinned reservation passes
 * `requireIndexed: true`, and counting unindexed free slots would build
 * plans the reservation then refuses, turning a clean up-front
 * `CompactionCapacityException` into a mid-flight failure.
 * {@see IndexedSlotPredicate} is the shared definition of "indexed", the
 * same one the reserver and the Watcher use.
 *
 * **Only `free` rows are counted**, which is what makes double-occupancy
 * correct for free: a slot a compaction is about to vacate becomes
 * `tombstoned`, not `free`, and does not return until the Liberator
 * sweeps it (ADR 0009).
 *
 * Registry-only — it touches no `entry_data` row and no extension page,
 * so both callers keep the "safe against production at any time"
 * property that `--dry-run` and the daily advisory sweep depend on. One
 * aggregate query per call, grouped by page, covering the whole pool;
 * neither caller needs it per model.
 *
 * **Indexedness is worked out in PHP, from one data-dictionary read.** The
 * SQL form of the predicate runs a dictionary lookup per free row, which is
 * what made the Watcher's capacity query take most of a tick at a thousand
 * pages; see {@see IndexedSlotPredicate}. The free rows are read first and
 * the dictionary second, in that order on purpose.
 */
final class IndexedFreeCapacityReader
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNames $tables = new TableNames(),
    ) {
    }

    /**
     * @return array<int, array<string, int>> pageId ⇒ family ⇒ free indexed slot count
     */
    public function load(): array
    {
        $stmt = $this->pdo->query(
            'SELECT sa.page_id, sa.slot_type, p.table_name, sa.slot_column'
            . ' FROM ' . $this->tables->slotAssignments . ' sa'
            . ' JOIN ' . $this->tables->pages . ' p ON p.id = sa.page_id'
            . " WHERE sa.status = 'free'"
        );
        $free = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_NUM);

        // After the registry read, never before it.
        $indexed = IndexedSlotPredicate::indexedSlotsByPage($this->pdo, $this->tables);

        $capacity = [];
        foreach ($free as [$pageId, $slotType, $pageTable, $slotColumn]) {
            if (! IndexedSlotPredicate::isIndexed($indexed, (string) $pageTable, (string) $slotColumn)) {
                continue;
            }
            $page   = (int) $pageId;
            $family = (string) $slotType;
            $capacity[$page][$family] = ($capacity[$page][$family] ?? 0) + 1;
        }

        return $capacity;
    }
}
