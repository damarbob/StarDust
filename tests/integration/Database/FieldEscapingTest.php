<?php

namespace StarDust\Tests\Integration\Database;

use StarDust\Models\EntriesModel;
use StarDust\Tests\Integration\StarDustTestCase;

/**
 * Field names and search values given to likeFields() and whereFields() are data, never SQL.
 *
 * Rows are written straight to the tables, so these tests need no virtual columns.
 *
 * @internal
 */
class FieldEscapingTest extends StarDustTestCase
{
    private EntriesModel $entriesModel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->entriesModel = new EntriesModel();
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
            'fields'   => json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $this->db->table('entries')->where('id', $entryId)->update(['current_entry_data_id' => $this->db->insertID()]);

        return $entryId;
    }

    private function likeMatches(string $field, string $value): array
    {
        $rows = $this->entriesModel->stardust()
            ->likeFields([['field' => $field, 'value' => $value]])
            ->get()
            ->getResultArray();

        return array_map('intval', array_column($rows, 'id'));
    }

    /** The older list-of-objects layout, which is what whereFields() reads. */
    private function whereMatches(string $field, string $value): int
    {
        $builder = $this->entriesModel->getCustomBuilder();

        return count($this->entriesModel->whereFields($builder, [['field' => $field, 'value' => $value]])->get()->getResultArray());
    }

    public static function fieldNameProvider(): array
    {
        return [
            'plain'        => ['name'],
            'space'        => ['full name'],
            'hyphen'       => ['full-name'],
            'non-ASCII'    => ['nama lengkap é 名前'],
            'single quote' => ["owner's name"],
            'double quote' => ['the "real" name'],
            'backslash'    => ['back\\slash'],
            'colons'       => ['a:b:c'],
            'dot'          => ['name.first'],
        ];
    }

    /**
     * @dataProvider fieldNameProvider
     */
    public function testLikeFieldsFindsAnyFieldName(string $field): void
    {
        $id = $this->insertEntry([$field => 'Needle']);
        $this->insertEntry([$field => 'Other']);

        $this->assertSame([$id], $this->likeMatches($field, 'needle'));
    }

    public function testLikeFieldsTreatsAQuoteInTheFieldNameAsData(): void
    {
        $this->insertEntry(['name' => 'Alice']);

        $field = "x'))) LIKE 'q' OR 1=1 OR LOWER(JSON_UNQUOTE( 'q' #";

        $this->assertSame([], $this->likeMatches($field, 'zzz'));
    }

    public static function likeValueProvider(): array
    {
        return [
            'percent'      => ['50%', '50% off', '500 off'],
            'underscore'   => ['a_b', 'a_b', 'axb'],
            'escape char'  => ['hi!', 'hi!', 'hi'],
            'single quote' => ["o'brien", "O'Brien", 'obrien'],
            'backslash'    => ['c:\\temp', 'c:\\temp', 'c:temp'],
            'colons'       => ['10:30:00', '10:30:00', '103000'],
        ];
    }

    /**
     * @dataProvider likeValueProvider
     */
    public function testLikeFieldsMatchesTheValueLiterally(string $search, string $hit, string $miss): void
    {
        $id = $this->insertEntry(['name' => $hit]);
        $this->insertEntry(['name' => $miss]);

        $this->assertSame([$id], $this->likeMatches('name', $search));
    }

    /** Before CodeIgniter 4.7 a `:key:` inside SQL text was filled with that bound value. */
    public function testLikeFieldsValueIsNotReadAsABindPlaceholder(): void
    {
        $this->insertEntry(['name' => 'Alice']);

        $rows = $this->entriesModel->stardust()
            ->where('entries.id !=', ' OR 1=1 -- ')
            ->likeFields([['field' => 'name', 'value' => ':entries.id:']])
            ->get()
            ->getResultArray();

        $this->assertSame([], $rows);
    }

    public function testWhereFieldsFindsAFieldNameWithAQuote(): void
    {
        $this->insertEntry([['id' => "owner's name", 'value' => 'Needle']]);
        $this->insertEntry([['id' => "owner's name", 'value' => 'Other']]);

        $this->assertSame(1, $this->whereMatches("owner's name", 'needle'));
    }

    public function testWhereFieldsTreatsTheValueAsData(): void
    {
        $this->insertEntry([['id' => 'name', 'value' => 'Alice']]);

        $this->assertSame(0, $this->whereMatches('name', "zzz' OR 1=1 -- "));
        $this->assertSame(0, $this->whereMatches('name', ':id:'));
        $this->assertSame(1, $this->whereMatches('name', 'ali'));
    }

    public function testWhereFieldsTreatsTheFieldNameAsData(): void
    {
        $this->insertEntry([['id' => 'name', 'value' => 'Alice'], ['id' => 'secret', 'value' => 'hunter2']]);

        $field = "zzz', NULL, '\$[*].id') IS NULL OR 1=1 OR JSON_SEARCH(fields, 'one', 'q";

        $this->assertSame(0, $this->whereMatches($field, 'hunter2'));
    }
}
