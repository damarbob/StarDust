# Reading entries

The two-query bounded read, cursor pagination, point reads, reading several entries by id, filtering a query of your own, and sorting.

```php
use StarDust\Filter\Ast\AndNode;
use StarDust\Filter\Ast\LeafNode;
use StarDust\Filter\Ast\NotNode;
use StarDust\Filter\Ast\OrNode;
use StarDust\Read\EntryQuery;

// Cursor-paginated read. Two-query bounded sequence:
//   1) Paginated Probe selects entry_data.id with LIMIT pageSize+1
//      (the extra row is the sole next-page signal — no COUNT(*),
//      no OFFSET).
//   2) Bounded Fetch materialises only those IDs plus the indexed
//      slot columns needed to assemble the caller's selectFields.
// Filters on fields with is_filterable=false or whose slot is
// backfilling/tombstoned/unmapped are rejected pre-flight with a
// typed exception — no SQL is issued.
//
// Filters are AST trees: leaves carry (operator, field, value);
// composites are AndNode / OrNode / NotNode. Pure-AND chains keep
// the original INNER-JOIN-per-page execution shape; trees that
// contain OR or NOT switch to EXISTS subqueries automatically.
$page = $engine->read(new EntryQuery(
    tenantId:     42,
    modelId:      $modelId,
    filter:       LeafNode::local('name', 'eq', 'Acme'),
    selectFields: ['name', 'employees'],
    pageSize:     100,
));

// Multiple AND-composed leaves:
$page = $engine->read(new EntryQuery(
    tenantId: 42,
    modelId:  $modelId,
    filter:   new AndNode([
        LeafNode::local('status', 'eq', 'active'),
        LeafNode::local('employees', 'gt', 100),
    ]),
));

// Full boolean composition:
$filter = new AndNode([
    new OrNode([
        LeafNode::local('region', 'eq', 'eu'),
        LeafNode::local('region', 'eq', 'us'),
    ]),
    new NotNode(LeafNode::local('status', 'eq', 'archived')),
]);
// $page->rows           — list<Entry>
// $page->nextCursor     — Cursor|null; null means last page
// $page->pageSize       — echo of the requested size

// Page through to exhaustion. The cursor is opaque — pass it back
// unchanged; do not inspect it. It marks only a position, not the
// query, so send the same filter, selectFields and page size with
// every page. A changed sort is refused outright, but a missing
// filter is not: the pages after the first silently come back
// unfiltered.
$cursor = null;
do {
    $page = $engine->read(new EntryQuery(
        tenantId:     42,
        modelId:      $modelId,
        filter:       $filter,
        selectFields: ['name', 'employees'],
        pageSize:     100,
        cursor:       $cursor,
    ));
    // ... use $page->rows
    $cursor = $page->nextCursor;
} while ($cursor !== null);

// Point read by (tenant_id, entry_id). Returns null when the entry
// does not exist for this tenant (or has been soft-deleted).
$entry = $engine->get(tenantId: 42, entryId: $someEntryId);
// $entry?->id, $entry?->fields, $entry?->createdAt
```

Fields are sourced from the joined slot column when the slot's status is `assigned` or `ready`; otherwise — `backfilling`, `tombstoned`, or unmapped — they fall back to the JSON payload stored in `entry_data.fields`. This preserves write-availability on the read side: a field that lacks an indexed slot still surfaces, just without filter or sort capability. The read path emits NDJSON events `search_request`, `pre_flight_rejected`, and `capability_unsupported`; `cache_miss` is emitted by the in-process schema-version cache on registry-version bumps.

How much work the database does to find a page depends on the filter, even though the page you get back is always at most `pageSize` entries. An equality on an integer, numeric or datetime field finds its page by walking that field's index in entry order, so it examines about one page of rows however many entries match. An equality on a text field does the same on a page created since text fields began to be indexed through a computed key (see [Slot](../GLOSSARY.md#slot)), and on an older page it may have to examine every matching entry. Joining an equality to other conditions with `and` keeps the work in proportion to what one equality matches. The equality the read starts from is the first one on an integer, numeric or datetime field, in the order you wrote the filter, and a text equality is used only when the filter has none of those. Write the most selective one first. In a test on 200,000 entries, an equality matching 50,008 of them written before one matching 10 made the read examine 150,025 rows, and with the two swapped it examined 31. A range such as `gt` or `between`, a text prefix, an `in` list, or anything containing `or` or `not` may have to examine every matching entry to produce one page, so its cost grows with the size of the match set.

On a page created since text fields began to be indexed through a computed key (see [Slot](../GLOSSARY.md#slot)), a text prefix or range bound narrows the index for its first 16 Latin letters, or about 8 CJK characters. On a column where every value starts with the same longer text, such as the URLs of one site, a longer bound cannot narrow the index, and the read may examine every entry of the tenant. Pages created earlier index the first 766 characters of each value instead, and are not altered.

## Reading several entries by id

`getMany()` is the point read for a list of ids you already hold, such as the entries a relation field points at. It sends one statement however long the list is, where a loop of `get()` calls sends one for each id:

```php
$entries = $engine->getMany(tenantId: 42, entryIds: [$firstId, $secondId, $thirdId]);
// array<int, Entry>, keyed by entry id, in the order the ids were given

$name = $entries[$secondId]->fields['name'] ?? null;
```

Each entry is the one `get()` returns, so a rename or a field deletion that is still draining is read the same way. An id that does not exist, belongs to another tenant or has been soft-deleted is left out of the result, which is where `get()` returns `null`, so look entries up by id and expect some to be missing. A repeated id comes back once. The ids may belong to different models, and a model that is being deleted contributes nothing.

A call takes at most 1000 ids, counted on the list as you pass it, repeats included. A longer list raises `TooManyEntryIdsException` before any statement is sent. An element that is not an integer raises `InvalidArgumentException`, so cast ids that arrive as strings first. An empty list returns an empty array without touching the database.

A custom search driver does not have to change. One that does not implement `StarDust\Search\BatchPointReadInterface` is asked for each distinct id with its own `get()`, and only the cost differs. See [Custom search drivers](custom-search-drivers.md).

## Filtering a query of your own

`entryIdSubquery()` is for an application that keeps its own table with a column holding an entry id, such as a `products` table whose rows each point at a StarDust entry. It compiles a filter to SQL that selects the ids of the matching entries, and your own query places that SQL inside `WHERE ... IN (...)`. Your query then decides the order, the page size and the other columns, and StarDust only answers which entries match.

```php
use StarDust\Filter\Ast\AndNode;
use StarDust\Filter\Ast\LeafNode;

$fragment = $engine->entryIdSubquery(
    tenantId: 42,
    modelId:  $modelId,
    filter:   new AndNode([
        LeafNode::local('status', 'eq', 'active'),
        LeafNode::local('employees', 'gt', 100),
    ]),
);

// $fragment->sql       selects entry_data.id, with positional placeholders
// $fragment->bindings  the values for those placeholders, in order
$stmt = $pdo->prepare(
    'SELECT products.sku FROM products'
    . ' WHERE products.entry_id IN (' . $fragment->sql . ')'
    . ' ORDER BY products.id LIMIT 20'
);
$stmt->execute($fragment->bindings);
```

The placeholders are positional, so when your own query has placeholders too, the values go in the order the question marks appear in the finished statement. A filter that arrives as JSON goes through the decoder first, as described in [Searching with the JSON wire format](query-filter.md). Passing `null` as the filter matches every entry of the model that has not been deleted.

The filter goes through the same pre-flight as `search()`. A filter on an unknown field raises `UnknownFieldException`, and a filter on a field that is not filterable or not indexed yet raises `FieldNotFilterableException`, in both cases before any SQL is built. A tenant id that is not a positive integer raises `InvalidTenantIdException`. The fragment only ever matches entries of the tenant and model you named, and never a soft-deleted entry.

Four things to know before you use it.

- The fragment names StarDust's own tables, with the table prefix applied, so the query that holds it has to run against the same database.
- It has no order and no limit, so what it costs depends on your query and on how many entries match. The bounded read above does not apply to it.
- Compile one for each query. The fragment begins with a check against the schema version it was compiled at, so once the registry changes, for example when a field is added or a page is provisioned, a fragment you kept matches nothing. You get an empty result instead of values read from a slot that now belongs to another field.
- It always reads the built-in slot pages, so a custom search driver set in `Config` is not consulted. A model that is being deleted matches nothing.

### Choosing a plan

The fourth argument is a `StarDust\Search\Mysql\SubqueryPlan`, which tells MySQL how to run the subquery inside your query.

```php
use StarDust\Search\Mysql\SubqueryPlan;

$fragment = $engine->entryIdSubquery(
    tenantId: 42,
    modelId:  $modelId,
    filter:   LeafNode::local('employees', 'gt', 100),
    plan:     SubqueryPlan::HostDrives,
);
```

`SubqueryPlan::Optimizer` is the default and adds nothing, so MySQL chooses. For a selective filter that is the fast plan, because it starts from the field's index. For a filter that matches most entries it reads and sorts every match before your `LIMIT` applies.

`SubqueryPlan::HostDrives` adds the hint `/*+ NO_SEMIJOIN() */`, so your query reads its own rows in its own order and checks each one against the subquery. A query that walks an index in its `ORDER BY` then stops at its `LIMIT`. In one measurement on MySQL 8.0 with 20,000 entries and one host row for each, a range matching 90% of them under `ORDER BY id LIMIT 20` took 53 ms with the default and 0.2 ms with `HostDrives`. The cost is a few milliseconds more for a selective filter, and a slower query when yours has to read all its rows anyway, so choose it for a broad filter in a query with an indexed order and a `LIMIT`.

The hint is MySQL syntax. MariaDB 10.11 reads it as a comment and plans the subquery exactly as under `Optimizer`, so on MariaDB the choice makes no difference.

## The first read in a process

A `StarDust` object that has not read a model yet loads the model's schema first, and keeps it for as long as the object lives. In a long-running process that happens once. In a process that starts for every request, such as PHP-FPM building a `StarDust` object per request, each request pays for it on its first read of each model, because nothing in the engine keeps the schema between processes.

A point read sends two statements, the entry and one for the model's fields, slots and pages. A batch read by id sends the same two, with one more of the second kind for each further model among the ids. A filtered read sends four, which are the schema version check, that same statement for the model, and the two queries that find and fetch the page. A filter with an equality on an integer, numeric or datetime field, or with any text condition, also reads the table definitions of the model's pages from `information_schema`, one query for their indexes and, for a text condition on a page indexed through a computed key, one for the key columns.

## Sorting

Reads are ordered by insertion order unless you say otherwise. Pass a `SortSpec` to order by an entry's creation, or by any field that currently has an indexed slot:

```php
use StarDust\Read\{EntryQuery, NullPlacement, SortSpec, SortDirection};

// Newest first — the common case, and the cheapest: it resolves to a
// backward index scan, no sorting work at all.
$page = $engine->read(new EntryQuery(
    tenantId: 42,
    modelId:  $modelId,
    sort:     SortSpec::byId(SortDirection::Desc),
));

// By creation time, or by one of your own fields.
SortSpec::byCreatedAt(SortDirection::Desc);
SortSpec::byField('title');                        // ascending
SortSpec::byField('price', SortDirection::Desc);

// Entries with no value for the field come first when ascending and last
// when descending. NullPlacement puts them at the other end, here the
// cheapest first with the unpriced ones after.
SortSpec::byField('price', SortDirection::Asc, NullPlacement::Last);
```

Sorting composes with filters and with cursor pagination — keep passing the `nextCursor` back as usual, together with the same filter and sort.

Four things worth knowing:

- **Only indexed fields are sortable.** A field must be declared filterable and hold a live slot, the same requirement filtering has. Sorting on anything else raises `FieldNotSortableException`, and on an unregistered name `UnknownFieldException`. `describeModel()` reports which fields qualify right now via `ModelDescription::indexedFields()`.
- **Entries with no value for the sort field are never dropped from the page.** They sort first when ascending and last when descending, unless you pass a `NullPlacement` to put them at the other end. Among themselves they follow entry id in the direction of the sort.
- **A cursor belongs to the ordering that produced it.** Change the sort key, its direction or its null placement and the old cursor is refused with `InvalidCursorException`; start again from the first page. This is a guard, not a limitation to work around — reusing it would silently walk a different sequence. **The filter gets no such guard:** a cursor records a position and the ordering, never the filter, so a follow-up request that omits or changes the filter is accepted and walks the unfiltered sequence from that point.
- **On MariaDB, a field sort orders supplementary-plane characters** — mostly emoji, well outside everyday text — **at the opposite end from MySQL.** Every other comparison, and ordinary text in any language, sorts identically on both engines.

Sorting by `id` or by creation time costs nothing extra. Sorting by one of your own fields makes the database order the whole matching set on each page, so it is measurably more expensive on large models — prefer the built-in orderings when either will do.
