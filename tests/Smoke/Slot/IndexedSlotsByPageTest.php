<?php

declare(strict_types=1);

namespace StarDust\Tests\Smoke\Slot;

use PDO;
use StarDust\Slot\IndexedFreeCapacityReader;
use StarDust\Slot\IndexedSlotPredicate;
use StarDust\Support\TableNames;
use StarDust\Tests\Smoke\Support\StatementRecordingPdo;
use StarDust\Tests\Smoke\Support\TestPdo;
use StarDust\Tests\Smoke\WritePathTestCase;
use StarDust\Watcher\CapacityReporter;

/**
 * The one-read form of "is this slot column indexed?" against the SQL form.
 *
 * The reserver asks the question in SQL through `existsSql()`, and the
 * Watcher's capacity reporter asks it in PHP through `indexedSlotsByPage()`
 * and `isIndexed()`, because the SQL form costs one data-dictionary lookup
 * per slot row. The two must give the same answer for every slot row, or the
 * Watcher reports capacity the reserver refuses. This class builds every
 * page shape a deployment can hold and compares them row by row.
 */
final class IndexedSlotsByPageTest extends WritePathTestCase
{
    public function testBothFormsAgreeOnEverySlotRowOfEveryPageShape(): void
    {
        $this->provisionLegacyPage();
        $this->provisionPrefixPage(['i_str_01', 'i_int_01']);
        $this->provisionPage(['i_str_01', 'i_str_02', 'i_dt_01']);

        $sqlForm = [];
        $rows = $this->pdo->query(
            'SELECT sa.id, p.table_name, sa.slot_column,'
            . ' (CASE WHEN ' . IndexedSlotPredicate::existsSql('sa', 'p') . ' THEN 1 ELSE 0 END) AS indexed'
            . ' FROM stardust_slot_assignments sa JOIN stardust_pages p ON p.id = sa.page_id'
        );
        self::assertNotFalse($rows);
        $all = $rows->fetchAll(PDO::FETCH_NUM);
        foreach ($all as [$id, , , $indexed]) {
            $sqlForm[(int) $id] = (bool) $indexed;
        }

        $map = IndexedSlotPredicate::indexedSlotsByPage($this->pdo, new TableNames());
        $phpForm = [];
        foreach ($all as [$id, $table, $column]) {
            $phpForm[(int) $id] = IndexedSlotPredicate::isIndexed($map, (string) $table, (string) $column);
        }

        self::assertSame($sqlForm, $phpForm);
        self::assertContains(true, $phpForm, 'The fixture must hold indexed slots, or the comparison proves nothing.');
        self::assertContains(false, $phpForm, 'The fixture must hold unindexed slots, or the comparison proves nothing.');
        self::assertSame(60 + 2 + 3, count($phpForm));
    }

    public function testItReadsThisInstallationsPageTablesAndNothingElse(): void
    {
        $page = $this->provisionPage(['i_int_01']);
        $this->pdo->exec('DROP TABLE IF EXISTS stardust_probe_unrelated');
        $this->pdo->exec('DROP TABLE IF EXISTS sd_entry_slots_page_1');
        $this->pdo->exec('CREATE TABLE stardust_probe_unrelated (a INT, KEY ix_probe_a (a))');
        $this->pdo->exec('CREATE TABLE sd_entry_slots_page_1 (entry_id BIGINT PRIMARY KEY, i_int_01 BIGINT, KEY ix_probe_int (i_int_01))');

        try {
            $map = IndexedSlotPredicate::indexedSlotsByPage($this->pdo, new TableNames());
            $prefixed = IndexedSlotPredicate::indexedSlotsByPage($this->pdo, new TableNames('sd_'));
        } finally {
            $this->pdo->exec('DROP TABLE stardust_probe_unrelated');
            $this->pdo->exec('DROP TABLE sd_entry_slots_page_1');
        }

        self::assertSame(["entry_slots_page_{$page}"], array_keys($map), 'The prefixed page and the unrelated table are not read.');
        self::assertArrayHasKey('i_int_01', $map["entry_slots_page_{$page}"]);
        self::assertSame(['sd_entry_slots_page_1'], array_keys($prefixed), 'Only pages with this installation\'s prefix are read.');
        self::assertTrue(IndexedSlotPredicate::isIndexed($prefixed, 'sd_entry_slots_page_1', 'i_int_01'));
    }

    /**
     * The free-capacity reader used to count with the SQL form. Its answer
     * over every page shape, with some slots taken, must not have moved.
     */
    public function testTheFreeCapacityReaderMatchesTheSqlFormItReplaced(): void
    {
        $this->provisionLegacyPage();
        $prefix = $this->provisionPrefixPage(['i_str_01', 'i_int_01']);
        $key = $this->provisionPage(['i_str_01', 'i_str_02', 'i_dt_01']);
        $this->pdo->exec(
            "UPDATE stardust_slot_assignments SET status = 'tombstoned'"
            . " WHERE page_id = {$key} AND slot_column = 'i_str_02'"
        );

        $oracle = $this->pdo->query(
            'SELECT sa.page_id, sa.slot_type, COUNT(*) AS free_slots'
            . ' FROM stardust_slot_assignments sa JOIN stardust_pages p ON p.id = sa.page_id'
            . " WHERE sa.status = 'free' AND " . IndexedSlotPredicate::existsSql('sa', 'p')
            . ' GROUP BY sa.page_id, sa.slot_type'
        );
        self::assertNotFalse($oracle);
        $expected = [];
        foreach ($oracle->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $expected[(int) $row['page_id']][(string) $row['slot_type']] = (int) $row['free_slots'];
        }

        $actual = (new IndexedFreeCapacityReader($this->pdo))->load();

        self::assertEquals($expected, $actual);
        self::assertEquals([$prefix => ['str' => 1, 'int' => 1], $key => ['str' => 1, 'dt' => 1]], $actual);
    }

    public function testAnUnknownPageIsNotIndexed(): void
    {
        $map = IndexedSlotPredicate::indexedSlotsByPage($this->pdo, new TableNames());

        self::assertFalse(IndexedSlotPredicate::isIndexed($map, 'entry_slots_page_9', 'i_str_01'));
    }

    /**
     * What the capacity reporter sends does not grow with the pool. Whether
     * the dictionary is read once or once per row is a property of one
     * statement's plan, so `IndexedSlotPredicateTest` also forbids the
     * reporter from calling the SQL form.
     */
    public function testTheCapacityReporterSendsThreeStatementsWhateverThePageCount(): void
    {
        $recording = new StatementRecordingPdo(
            getenv('STARDUST_TEST_DSN') ?: '',
            getenv('STARDUST_TEST_USER') ?: '',
            getenv('STARDUST_TEST_PASS') ?: '',
            TestPdo::options(),
        );

        $this->provisionPage(['i_str_01']);
        $recording->statements = [];
        $recording->prepared = [];
        (new CapacityReporter($recording))->report();
        self::assertCount(3, $recording->statements);
        self::assertSame(1, $recording->countPreparedContaining('information_schema.STATISTICS'));

        $this->provisionPage(['i_str_01', 'i_int_01']);
        $this->provisionPage(['i_dt_01']);
        $this->provisionLegacyPage();
        $recording->statements = [];
        $recording->prepared = [];
        $snapshot = (new CapacityReporter($recording))->report();

        self::assertCount(3, $recording->statements);
        self::assertSame(1, $recording->countPreparedContaining('information_schema.STATISTICS'));
        self::assertSame(4, $snapshot->pagesInspected);
    }
}
