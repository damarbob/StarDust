<?php

namespace StarDust\Tests\Integration\Libraries;

use StarDust\Libraries\RuntimeIndexer;
use StarDust\Tests\Integration\StarDustTestCase;

/**
 * A model's field id becomes a column name and a JSON path in DDL. It is data in both places.
 *
 * @internal
 */
class RuntimeIndexerFieldIdTest extends StarDustTestCase
{
    private RuntimeIndexer $indexer;

    /** @var string[] */
    private array $before;

    protected function setUp(): void
    {
        parent::setUp();

        $this->indexer = new RuntimeIndexer();
        $this->db->resetDataCache();
        $this->before = $this->indexer->getAllVirtualColumns();
    }

    protected function tearDown(): void
    {
        $this->db->resetDataCache();
        $this->indexer->removeOrphanedColumns(array_diff($this->indexer->getAllVirtualColumns(), $this->before));
        $this->db->resetDataCache();

        parent::tearDown();
    }

    public static function fieldIdProvider(): array
    {
        return [
            'space'        => ['full name'],
            'hyphen'       => ['full-name'],
            'non-ASCII'    => ['nama é 名前'],
            'single quote' => ["owner's"],
            'double quote' => ['the "real" one'],
            'backslash'    => ['back\\slash'],
            'backtick'     => ['back`tick'],
            'dot'          => ['name.first'],
            'colons'       => ['a:b:c'],
        ];
    }

    /**
     * @dataProvider fieldIdProvider
     */
    public function testColumnIsBuiltForAnyFieldId(string $id): void
    {
        $this->indexer->syncIndexes([['id' => $id, 'type' => 'text']]);

        $column = "v_{$id}_str";
        $this->db->resetDataCache();
        $this->assertContains($column, $this->indexer->getAllVirtualColumns());

        $now = date('Y-m-d H:i:s');
        $row = ['creator_id' => $this->testUserId, 'created_at' => $now, 'updated_at' => $now];
        $this->db->table('models')->insert($row);
        $this->db->table('entries')->insert($row + ['model_id' => $this->db->insertID()]);
        $this->db->table('entry_data')->insert($row + [
            'entry_id' => $this->db->insertID(),
            'fields'   => json_encode([$id => 'Needle'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        $row = $this->db->query('SELECT `' . str_replace('`', '``', $column) . '` AS found FROM entry_data')->getRowArray();
        $this->assertSame('Needle', $row['found']);
    }

    public function testFieldIdCannotAddToTheAlterStatement(): void
    {
        $id = "x_str` VARCHAR(1) NULL, ADD COLUMN `injected` INT NULL, ADD COLUMN `v_y";

        try {
            $this->indexer->syncIndexes([['id' => $id, 'type' => 'text']]);
        } catch (\Throwable $e) {
            // Refusing the name is as good as quoting it.
        }

        $this->db->resetDataCache();
        $this->assertFalse($this->db->fieldExists('injected', 'entry_data'));
    }

    public function testRemovingAColumnCannotDropAnother(): void
    {
        $this->indexer->removeOrphanedColumns(['v_a`, DROP COLUMN `creator_id`, DROP COLUMN IF EXISTS `v_b_str']);

        $this->db->resetDataCache();
        $this->assertTrue($this->db->fieldExists('creator_id', 'entry_data'));
    }
}
