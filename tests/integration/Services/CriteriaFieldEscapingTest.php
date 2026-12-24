<?php

namespace StarDust\Tests\Integration\Services;

use CodeIgniter\Database\Exceptions\DatabaseException;
use StarDust\Data\EntrySearchCriteria;
use StarDust\Data\ModelSearchCriteria;
use StarDust\Services\EntriesManager;
use StarDust\Services\ModelsManager;
use StarDust\Tests\Integration\StarDustTestCase;

/**
 * Filter and sort field names in the search criteria are column names, never SQL.
 *
 * The columns are made with plain DDL, so these tests run without the runtime indexer.
 *
 * @internal
 */
class CriteriaFieldEscapingTest extends StarDustTestCase
{
    private const COLUMNS = ['v_price_num', 'v_full name_str', 'v_nama-é_str'];

    private EntriesManager $entries;
    private ModelsManager $models;

    protected function setUp(): void
    {
        parent::setUp();

        $this->entries = service('entriesManager', false);
        $this->models  = service('modelsManager', false);

        foreach (self::COLUMNS as $column) {
            $key = substr($column, 2, -4);
            $this->db->query("ALTER TABLE entry_data ADD COLUMN `{$column}` VARCHAR(191) GENERATED ALWAYS AS (JSON_UNQUOTE(JSON_EXTRACT(`fields`, '$.\"{$key}\"'))) VIRTUAL");
        }
        $this->db->resetDataCache();
    }

    protected function tearDown(): void
    {
        foreach (self::COLUMNS as $column) {
            $this->db->query("ALTER TABLE entry_data DROP COLUMN `{$column}`");
        }
        $this->db->resetDataCache();

        parent::tearDown();
    }

    private function insertEntry(array $fields): int
    {
        $now = date('Y-m-d H:i:s');
        $row = ['creator_id' => $this->testUserId, 'created_at' => $now, 'updated_at' => $now];

        $this->db->table('models')->insert($row);
        $this->db->table('entries')->insert($row + ['model_id' => $this->db->insertID()]);
        $entryId = $this->db->insertID();

        $this->db->table('entry_data')->insert($row + [
            'entry_id' => $entryId,
            'fields'   => json_encode($fields, JSON_UNESCAPED_UNICODE),
        ]);
        $this->db->table('entries')->where('id', $entryId)->update(['current_entry_data_id' => $this->db->insertID()]);

        return $entryId;
    }

    private function filtered(string $field, mixed $value, string $operator = '='): array
    {
        $criteria = new EntrySearchCriteria();
        $criteria->addCustomFilter($field, $value, $operator);

        return array_map('intval', array_column($this->entries->paginate(1, 20, $criteria), 'id'));
    }

    public static function columnProvider(): array
    {
        return [
            'short name'       => ['price_num', 'price'],
            'full column name' => ['v_price_num', 'price'],
            'space'            => ['full name_str', 'full name'],
            'non-ASCII'        => ['nama-é_str', 'nama-é'],
        ];
    }

    /**
     * @dataProvider columnProvider
     */
    public function testFilterByColumnName(string $field, string $key): void
    {
        $id = $this->insertEntry([$key => '10']);
        $this->insertEntry([$key => '20']);

        $this->assertSame([$id], $this->filtered($field, '10'));
    }

    public function testFilterKeepsOperatorsAndNulls(): void
    {
        $priced = $this->insertEntry(['price' => '10']);
        $bare   = $this->insertEntry(['other' => 'x']);

        $this->assertSame([$priced], $this->filtered('price_num', '1%', 'LIKE'));
        $this->assertSame([$priced], $this->filtered('price_num', 5, '>'));
        $this->assertSame([$bare], $this->filtered('price_num', null));
        $this->assertSame([$priced], $this->filtered('price_num', null, '!='));
    }

    public function testFilterFieldNameCannotAddSql(): void
    {
        $this->insertEntry(['price' => '10']);

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('Unknown column');

        $this->filtered('price_num IS NULL OR 1=1 OR v_price_num', 'nothing');
    }

    public function testCountUsesTheSameFilterEscaping(): void
    {
        $this->insertEntry(['price' => '10']);

        $criteria = new EntrySearchCriteria();
        $criteria->addCustomFilter('price_num', '10');
        $this->assertSame(1, (int) $this->entries->count($criteria));

        $criteria = new EntrySearchCriteria();
        $criteria->addCustomFilter('price_num IS NULL OR 1=1 OR v_price_num', 'nothing');
        $this->expectException(DatabaseException::class);
        $this->entries->count($criteria);
    }

    public function testFilterRefusesABindPlaceholderInTheName(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->filtered('x:entries.id:', '1');
    }

    public function testSortByColumnName(): void
    {
        $second = $this->insertEntry(['full name' => 'b']);
        $first  = $this->insertEntry(['full name' => 'a']);

        $rows = $this->entries->paginate(1, 20, new EntrySearchCriteria(sort: ['v_full name_str' => 'ASC']));

        $this->assertSame([$first, $second], array_map('intval', array_column($rows, 'id')));
    }

    public static function hostileSortProvider(): array
    {
        return [
            'second term' => ['id, (SELECT table_name FROM information_schema.tables)'],
            'expression'  => ['id + (SELECT 1)'],
            'backtick'    => ['id`, (SELECT 1), `id'],
        ];
    }

    /**
     * @dataProvider hostileSortProvider
     */
    public function testEntrySortKeyCannotAddSql(string $sort): void
    {
        $this->insertEntry(['price' => '10']);

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('Unknown column');

        $this->entries->paginate(1, 20, new EntrySearchCriteria(sort: [$sort => 'ASC']));
    }

    /**
     * @dataProvider hostileSortProvider
     */
    public function testModelSortKeyCannotAddSql(string $sort): void
    {
        $this->insertEntry(['price' => '10']);

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('Unknown column');

        $this->models->paginate(1, 20, new ModelSearchCriteria(sort: [$sort => 'ASC']));
    }
}
