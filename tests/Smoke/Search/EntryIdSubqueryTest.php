<?php

declare(strict_types=1);

namespace StarDust\Tests\Smoke\Search;

use Psr\Log\NullLogger;
use StarDust\Config\Config;
use StarDust\Exception\FieldNotFilterableException;
use StarDust\Exception\UnknownFieldException;
use StarDust\Filter\Ast\AndNode;
use StarDust\Filter\Ast\FilterNode;
use StarDust\Filter\Ast\LeafNode;
use StarDust\Filter\Ast\NotNode;
use StarDust\Filter\Ast\OrNode;
use StarDust\Filter\Operator;
use StarDust\Search\Mysql\SqlFragment;
use StarDust\Search\Mysql\SubqueryPlan;
use StarDust\StarDust;
use StarDust\Support\ServerEngine;
use StarDust\Support\TypedBinding;
use StarDust\Tests\Smoke\ReadPathTestCase;

/**
 * The entry id subquery of ADR 0062, run inside a host query the way an
 * adapter runs it: `SELECT ... FROM host_products WHERE entry_id IN (...)`.
 *
 * `host_products` stands for a host application's own table. It is created
 * here and dropped in `tearDown()`, because `SchemaFixture` sweeps only the
 * engine's tables.
 */
final class EntryIdSubqueryTest extends ReadPathTestCase
{
    private StarDust $stardust;
    private int $modelId = 0;

    /** @var array<string, string> declared type to field name */
    private array $names = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->pdo->exec('DROP TABLE IF EXISTS host_products');
        $this->pdo->exec(
            'CREATE TABLE host_products (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,'
            . ' entry_id BIGINT UNSIGNED NOT NULL, sku VARCHAR(32) NOT NULL, KEY ix_entry (entry_id))'
        );

        $this->stardust = new StarDust(new Config(pdo: $this->pdo, logger: new NullLogger()));
        [$this->modelId, $this->names] = $this->setupSortableModel();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->pdo->exec('DROP TABLE IF EXISTS host_products');
        }
        parent::tearDown();
    }

    /**
     * One entry and one host row pointing at it. Returns the host row's sku.
     *
     * @param array<string, mixed> $fields declared type to value
     */
    private function product(string $sku, array $fields, int $tenantId = 1, ?int $modelId = null): int
    {
        $payload = [];
        foreach ($fields as $type => $value) {
            $payload[$this->names[$type]] = $value;
        }
        $entryId = $this->seedEntry($tenantId, $modelId ?? $this->modelId, $payload);
        $this->pdo->prepare('INSERT INTO host_products (entry_id, sku) VALUES (?, ?)')->execute([$entryId, $sku]);

        return $entryId;
    }

    /**
     * @return list<string> the skus the host query returns, in host order
     */
    private function hostSkus(SqlFragment $fragment): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT host_products.sku FROM host_products WHERE host_products.entry_id IN (' . $fragment->sql . ')'
            . ' ORDER BY host_products.id'
        );
        TypedBinding::bind($stmt, $fragment->bindings);
        $stmt->execute();

        return array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    private function leaf(string $type, string $operator, mixed $value): LeafNode
    {
        return LeafNode::local($this->names[$type], $operator, $value);
    }

    private function subquery(
        ?FilterNode $filter,
        int $tenantId = 1,
        SubqueryPlan $plan = SubqueryPlan::Optimizer,
    ): SqlFragment {
        return $this->stardust->entryIdSubquery($tenantId, $this->modelId, $filter, $plan);
    }

    /**
     * The plan of a host page, `ORDER BY host_products.id LIMIT 20`, as
     * `table => select_type`, in the order EXPLAIN lists the rows.
     *
     * @return array<string, string>
     */
    private function hostPagePlan(SqlFragment $fragment): array
    {
        $stmt = $this->pdo->prepare(
            'EXPLAIN SELECT host_products.sku FROM host_products WHERE host_products.entry_id IN ('
            . $fragment->sql . ') ORDER BY host_products.id LIMIT 20'
        );
        TypedBinding::bind($stmt, $fragment->bindings);
        $stmt->execute();

        $plan = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $plan[(string) $row['table']] ??= (string) $row['select_type'];
        }

        return $plan;
    }

    public function testAnEqualityMatchesTheSameEntriesASearchDoes(): void
    {
        $this->product('a', ['int' => 5, 'string' => 'red']);
        $this->product('b', ['int' => 7, 'string' => 'red']);
        $this->product('c', ['int' => 5, 'string' => 'blue']);

        self::assertSame(['a', 'c'], $this->hostSkus($this->subquery($this->leaf('int', Operator::EQ, 5))));
        self::assertSame(['a', 'b'], $this->hostSkus($this->subquery($this->leaf('string', Operator::EQ, 'red'))));
    }

    public function testAnAndOfRangesUsesTheJoinShape(): void
    {
        $this->product('a', ['int' => 5, 'numeric' => 1.5]);
        $this->product('b', ['int' => 9, 'numeric' => 1.5]);
        $this->product('c', ['int' => 9, 'numeric' => 8.25]);

        $fragment = $this->subquery(new AndNode([
            $this->leaf('int', Operator::GTE, 6),
            $this->leaf('numeric', Operator::LT, 5),
        ]));

        self::assertStringContainsString('INNER JOIN', $fragment->sql);
        self::assertStringNotContainsString('LIMIT', $fragment->sql);
        self::assertStringNotContainsString('ORDER BY', $fragment->sql);
        self::assertSame(['b'], $this->hostSkus($fragment));
    }

    public function testOrAndNotUseTheExistsShape(): void
    {
        $this->product('a', ['int' => 1, 'string' => 'red']);
        $this->product('b', ['int' => 2, 'string' => 'blue']);
        $this->product('c', ['int' => 3, 'string' => 'green']);

        $fragment = $this->subquery(new OrNode([
            $this->leaf('int', Operator::EQ, 1),
            new NotNode($this->leaf('string', Operator::IN, ['red', 'green'])),
        ]));

        self::assertStringContainsString('EXISTS', $fragment->sql);
        self::assertSame(['a', 'b'], $this->hostSkus($fragment));
    }

    public function testADatetimeBoundIsComparedInUtc(): void
    {
        $this->product('early', ['datetime' => '2026-01-01T03:00:00Z']);
        $this->product('late', ['datetime' => '2026-01-01T10:00:00Z']);

        // 10:00 at +07:00 is 03:00 UTC, so only the early entry is at or before it.
        $fragment = $this->subquery($this->leaf('datetime', Operator::LTE, '2026-01-01T10:00:00+07:00'));

        self::assertSame(['early'], $this->hostSkus($fragment));
    }

    public function testNoFilterMatchesEveryLiveEntryOfTheModelAndTenant(): void
    {
        $this->product('a', ['int' => 1]);
        $deleted = $this->product('b', ['int' => 1]);
        $this->product('other-tenant', ['int' => 1], tenantId: 2, modelId: $this->createModel(2));
        $this->product('other-model', ['int' => 1], modelId: $this->createModel(1));
        $this->pdo->prepare('UPDATE entry_data SET deleted_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$deleted]);

        self::assertSame(['a'], $this->hostSkus($this->subquery(null)));
    }

    public function testAnotherTenantsEntriesNeverMatch(): void
    {
        $this->product('mine', ['int' => 5]);

        // The model id is tenant 1's. Asked for as tenant 2, the fragment
        // matches nothing, even though the values agree.
        self::assertSame([], $this->hostSkus($this->subquery(null, tenantId: 2)));
    }

    public function testAnUnknownFieldIsRejectedBeforeAnySql(): void
    {
        $this->expectException(UnknownFieldException::class);
        $this->subquery(LeafNode::local('no_such_field', Operator::EQ, 1));
    }

    public function testAFieldThatIsNotFilterableIsRejected(): void
    {
        $this->createField($this->modelId, 'string', false, 'notes');

        $this->expectException(FieldNotFilterableException::class);
        $this->subquery(LeafNode::local('notes', Operator::EQ, 'x'));
    }

    public function testAFragmentKeptPastARegistryChangeMatchesNothing(): void
    {
        $this->product('a', ['int' => 5]);
        $fragment = $this->subquery($this->leaf('int', Operator::EQ, 5));
        self::assertSame(['a'], $this->hostSkus($fragment));

        // Any registry change raises the version. A slot reassigned after a
        // sweep is the case that matters (ADR 0009), and this stands for it.
        $this->pdo->exec('UPDATE stardust_schema_version SET version = version + 1 WHERE id = 1');

        self::assertSame([], $this->hostSkus($fragment));
        self::assertSame(['a'], $this->hostSkus($this->subquery($this->leaf('int', Operator::EQ, 5))));
    }

    public function testTheHostDrivesPlanMatchesTheSameEntries(): void
    {
        $this->product('a', ['int' => 1, 'string' => 'red']);
        $this->product('b', ['int' => 2, 'string' => 'blue']);
        $this->product('c', ['int' => 3, 'string' => 'green']);

        $filters = [
            'join shape' => new AndNode([$this->leaf('int', Operator::GTE, 2), $this->leaf('string', Operator::NEQ, 'red')]),
            'exists shape' => new OrNode([
                $this->leaf('int', Operator::EQ, 1),
                new NotNode($this->leaf('string', Operator::IN, ['red', 'green'])),
            ]),
            'no filter' => null,
        ];

        foreach ($filters as $label => $filter) {
            $fragment = $this->subquery($filter, plan: SubqueryPlan::HostDrives);

            self::assertStringStartsWith('SELECT /*+ NO_SEMIJOIN() */ entry_data.id FROM', $fragment->sql, $label);
            self::assertSame($this->hostSkus($this->subquery($filter)), $this->hostSkus($fragment), $label);
        }
    }

    public function testTheDefaultPlanCarriesNoHint(): void
    {
        self::assertStringStartsWith('SELECT entry_data.id FROM', $this->subquery(null)->sql);
    }

    public function testTheHostDrivesPlanLeadsWithTheHostTableOnMysql(): void
    {
        if ($this->engine !== ServerEngine::MYSQL) {
            self::markTestSkipped('The hint is MySQL syntax, and MariaDB plans the subquery its own way.');
        }

        for ($i = 0; $i < 30; $i++) {
            $this->product('p' . $i, ['int' => $i % 3]);
        }
        $filter = $this->leaf('int', Operator::GTE, 1);

        // The default is a semi-join, so entry_data joins the host's own query block.
        self::assertSame('PRIMARY', $this->hostPagePlan($this->subquery($filter))['entry_data']);

        // With the hint the host table leads and entry_data stays in a subquery.
        $plan = $this->hostPagePlan($this->subquery($filter, plan: SubqueryPlan::HostDrives));
        self::assertSame('host_products', array_key_first($plan));
        self::assertNotSame('PRIMARY', $plan['entry_data'] ?? null);
    }

    public function testAModelBeingDeletedMatchesNothingWithEitherPlan(): void
    {
        $this->product('a', ['int' => 5]);
        $this->pdo->prepare('UPDATE stardust_models SET deleted_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$this->modelId]);
        $this->pdo->exec('UPDATE stardust_schema_version SET version = version + 1 WHERE id = 1');

        self::assertSame([], $this->hostSkus($this->subquery($this->leaf('int', Operator::EQ, 5))));
        self::assertSame([], $this->hostSkus($this->subquery($this->leaf('int', Operator::EQ, 5), plan: SubqueryPlan::HostDrives)));
    }
}
