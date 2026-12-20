<div align="center">

<img src=".github/assets/logo.svg" width="128" height="128" alt="StarDust logo">

# StarDust

**Schemaless dynamic fields, filterable through native SQL indexes, with no separate search cluster and no EAV join swamp.**

[![Packagist](https://img.shields.io/packagist/v/damarbob/stardust?include_prereleases&label=packagist)](https://packagist.org/packages/damarbob/stardust)
[![Smoke Suite](https://github.com/damarbob/StarDust/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/damarbob/StarDust/actions/workflows/ci.yml)
[![Coverage](https://coveralls.io/repos/github/damarbob/StarDust/badge.svg?branch=main)](https://coveralls.io/github/damarbob/StarDust?branch=main)
[![PHP](https://img.shields.io/packagist/dependency-v/damarbob/stardust/php?version=dev-main)](composer.json)
[![PHPStan level 8](https://img.shields.io/badge/PHPStan-level%208-brightgreen)](phpstan.neon.dist)
[![MySQL 8.0.13+](https://img.shields.io/badge/MySQL-8.0.13%2B-4479A1)](docs/deployment.md)
[![MariaDB 10.11+](https://img.shields.io/badge/MariaDB-10.11%2B-003545)](docs/deployment.md)
[![License: MIT](https://img.shields.io/github/license/damarbob/StarDust)](LICENSE)

[Quickstart](#try-it-in-five-minutes) · [Documentation](#contents) · [Glossary](GLOSSARY.md) · [Examples](examples/) · [Website](https://stardust.konstelasi.co.id)

</div>

Give every tenant their own fields, then filter them like first-class columns:

```php
// "industry" and "employees" are user-defined fields, not table columns,
// yet this compiles to an indexed range scan, not a table-scan-and-pray.
$page = $engine->read(new EntryQuery(
    tenantId: 1,
    modelId:  $companyModelId,
    filter:   new AndNode([
        LeafNode::local('industry',  'eq', 'software'),
        LeafNode::local('employees', 'gt', 100),
    ]),
    selectFields: ['name', 'employees'],
));

foreach ($page->rows as $company) {
    echo "{$company->fields['name']}: {$company->fields['employees']}\n";
}
```

If you've ever reached for an EAV table and then watched the self-joins melt your database, StarDust is the engine you wanted instead. The complete JSON payload is always the system of record. Filterable fields are mirrored into pre-provisioned, indexed slot columns, so reads hit real indexes while writes stay available even when capacity runs low.

## Try it in five minutes

```bash
docker compose up
```

This brings up MySQL, bootstraps the schema, seeds a sample `company` model, runs the query above, and starts the four background daemons. The seeded results print in the `init` service logs:

```bash
docker compose logs init
```

Want to tinker? [`docker/seed.php`](docker/seed.php) is the whole flow as readable, copy-pasteable example code. It defines a model, makes fields filterable, writes entries and queries them.

Some StarDust behaviour only makes sense as a sequence in time, and [`examples/`](examples/) covers that. These are small scripts that seed their own data, narrate themselves in the terminal, and clean up after. Start with [`examples/01-field-lifecycle.php`](examples/01-field-lifecycle.php), which answers the question that trips up nearly everyone. Why can't a field you just marked filterable be filtered yet, and what has to happen before it can?

> **Heads up, this is an alpha.** `0.3.0-alpha.3` is part of a ground-up rewrite (**Vertical Schema Partitioning**) of the legacy 0.2.x line, motivated by scalability limits and OOM vulnerabilities in the old Virtual Column design, and it shares no API with it. The public API may still change before 0.3.0. The honest caveats live in [Is StarDust a fit?](#is-stardust-a-fit) and [Status](#status), not buried in the fine print.

StarDust ships as a **framework-neutral Composer library** with zero runtime framework dependencies, only the `psr/log` and `psr/clock` interfaces. Framework adapters (CodeIgniter 4 first) are opt-in companion packages, never core requirements.

---

## Contents

### In this README

- [Try it in five minutes](#try-it-in-five-minutes)
- [Architecture at a glance](#architecture-at-a-glance)
- [Is StarDust a fit?](#is-stardust-a-fit)
- [Status](#status)
- [Requirements](#requirements)
- [Deployment Requirements](#deployment-requirements)
- [Installation](#installation)
- [Complete example](#complete-example)
- [Testing](#testing)
- [Contributing](#contributing)
- [Legacy](#legacy)
- [License](#license)

### Reference docs

- [Deployment requirements](docs/deployment.md)
- [Construction & schema bootstrap](docs/configuration.md)
- [Writing entries](docs/writing-entries.md)
- [Updating and deleting entries](docs/writing-entries.md#updating-and-deleting-entries)
- [Reading entries](docs/reading-entries.md)
- [Searching with the JSON wire format](docs/query-filter.md)
- [Custom search drivers](docs/custom-search-drivers.md)
- [Changing a field's type or filterability](docs/schema-changes.md)
- [Async exports](docs/exports.md)
- [Slot maintenance](docs/slot-maintenance.md)
- [Tracing a request through the logs](docs/observability.md)
- [Errors](docs/errors.md)
- [CLI](docs/cli.md)

---

## Architecture at a glance

Every entry's full payload is stored as JSON in `entry_data`. That's the system of record, and it always holds the complete record. Filterable fields are *mirrored* into typed, indexed slot columns on an extension page, so a filter query reads an index instead of scanning JSON.

```text
                       write(EntryPayload)
                                │
                                ▼
   ┌─────────────────────────────────────────────────────────────┐
   │  entry_data            (system of record, full payload)     │
   │  id │ tenant_id │ model_id │ fields (JSON)                  │
   │   7 │     1     │    42    │ {"name":"Acme","employees":340,│
   │     │           │          │  "city":"Berlin"}              │
   └─────────────────────────────────────────────────────────────┘
                                │  mirror the filterable fields
                                │  into typed slot columns
                                ▼
   ┌─────────────────────────────────────────────────────────────┐
   │  entry_slots_page_1    (indexed 1:1 extension page)         │
   │  entry_id │ i_str_01 │ i_int_01 │ …  (typed slot columns)   │
   │     7     │  "Acme"  │   340    │                           │
   │           │ (name)   │(employees)                           │
   └─────────────────────────────────────────────────────────────┘
        ▲ composite index (tenant_id, i_str_01_k), (tenant_id, i_int_01), …
          (i_str_01_k is a key the database computes from i_str_01)

   "city" was never made filterable → it never occupies a slot
   column at all. It lives in JSON only: still readable, just not
   indexed. A filterable field that outruns slot capacity also
   stays in JSON and is queued for backfill, so the write never
   fails for lack of a slot.
```

Four background daemons keep the slot machinery healthy. They never talk to each other directly, and MySQL is the only coordination point.

```text
        ┌──────────── MySQL, sole coordination point ──────────────┐
        │   entry_data · entry_slots_page_N · stardust_* registry   │
        └───────────────────────────────────────────────────────────┘
             ▲             ▲              ▲                ▲
   provisions│     drains  │    reclaims  │      streams   │
   capacity  │     queues  │    freed     │      exports   │
             │             │    slots     │                │
      ┌──────────┐  ┌────────────┐  ┌────────────┐  ┌────────────┐
      │ Watcher  │  │ Reconciler │  │ Liberator  │  │ Chronicler │
      │ singleton│  │multi-worker│  │multi-worker│  │multi-worker│
      └──────────┘  └────────────┘  └────────────┘  └────────────┘
   adds indexed   backfills the    sweeps tombstoned  writes async
   pages when     sync queue and   slot columns back  CSV/JSON
   capacity is    async imports;   to free for reuse  export
   low            finishes field                      artifacts
                  retypes, renames
                  and deletions
```

Some vocabulary here is specific to StarDust, such as *slot*, *page*, *spread* and *backfill window*. **[GLOSSARY.md](GLOSSARY.md)** defines every term in plain language and opens with a short walkthrough that threads them together, if you would rather get the whole model in one pass before reading on.

---

## Is StarDust a fit?

**A good fit if you:**

- Need user-defined or per-tenant dynamic fields that are still **filterable through native SQL indexes**, without standing up a separate search cluster.
- Already run **MySQL 8.0.13+ (or Percona)**, or **MariaDB 10.11+**, either as persistent background processes (systemd, supervisor, or containers) or as a scheduled `bin/stardust tick` on a host with no persistent-process capability.
- Want a **framework-neutral** engine you can drop into any PHP app via Composer, with no ORM, query builder, or framework pulled in.
- Can tolerate a newly defined or retyped filterable field becoming queryable **shortly after** the fact rather than instantly.

**Probably not a fit if you:**

- Are tied to **MariaDB older than 10.11 or MySQL older than 8.0.13**, both of which are actively rejected (see [Requirements](#requirements)). MariaDB 10.11+ is supported, with one caveat: range filters and field sorts order supplementary-plane characters (rare outside emoji) at the opposite end from MySQL.
- Need **strong read-after-write consistency on filters immediately after a retype or filterability promotion.** The field is served from the JSON payload (and is not filterable) until its backfill completes.
- Need **full-text, fuzzy, or substring search** out of the box. The default MySQL driver ships exact-match, comparison, range, set-membership, and *anchored*-prefix (`LIKE 'x%'`) operators, but no substring/suffix matching, no fuzzy matching, and no relevance ranking. Fuzzy/full-text is a capability you'd supply via a custom driver.
- Need **page numbers, jump-to-page navigation, or a total result count.** Reads are cursor-paginated and forward-sequential: every page hands you an opaque cursor for the next one, and the absence of a cursor means you have reached the end. There is no offset parameter and no total count, and that is deliberate rather than pending, because both require the database to read the entire matching set, so a query that is quick today would slow down purely because the tenant grew. Infinite scroll and a Next button work naturally. A Back button means holding on to the cursors you have already used, and "Page 7 of 214" or a deep link to an arbitrary page cannot be served at all. A driver backed by an external search service can maintain its own index and supply them.

---

## Status

**The current release is `0.3.0-alpha.3`.** Everything listed below is implemented and covered by the test suite, but the public API may still change before 0.3.0. [CHANGELOG.md](CHANGELOG.md) lists what each release contains.

**What works today:**

- **Schema bootstrap** provisions every table the engine needs, idempotently and without touching existing data.
- **A shared database.** Set `tablePrefix` (or `STARDUST_TABLE_PREFIX` for the CLI) and every table, named constraint, advisory lock and daemon file carries it, so StarDust can live in a database that other applications use, and two installations can share one. With no prefix the tables keep their bare names, and the rest of this README writes them that way.
- The **slot and page system** allocates `entry_slots_page_N` extension pages automatically, indexes them according to each field's `is_filterable` flag, and reserves free slots atomically. Reservation keeps a model's filterable fields together on as few pages as it can, so filtered queries stay at fewer joins as a model grows.
- **Writes** come in three forms: single-entry, synchronous chunked bulk (≤ 1 000 per call), and async submission for larger batches. They stay available even when slot capacity is exhausted. The value still lands in the JSON payload and is queued for backfill.
- **Entry updates and deletes.** `updateEntry()` replaces an entry's fields wholesale, rewriting both the JSON payload and the indexed slot columns, and clearing the slot of any field the new payload omits so a filter can never match a stale value. `deleteEntry()` soft-deletes: one timestamp, after which the entry is gone from reads, filters, point-reads, and exports alike.
- **Reads** are cursor-paginated two-query bounded reads, with tenant-isolated SQL on every `WHERE` and `JOIN` and an in-process schema-version cache. An equality on an integer, numeric or datetime field, or on a text field on a newer page, examines about one page of rows however many entries match.
- **Search** goes through a unified `search()` surface. The JSON wire format is decoded into a closed filter AST (twelve operators, full AND/OR/NOT), and the filter tree passes three pre-flight validation stages (field resolution, capability, value type) plus a fourth that validates the sort key and cursor agreement. The driver is swappable. The built-in native driver keeps pure-AND filters on indexed joins and switches to `EXISTS` subqueries for OR/NOT, and you can inject your own to delegate to an external search service.
- **Filtering a query of your own.** `entryIdSubquery()` compiles a filter to SQL that selects the ids of the matching entries, so an application with its own table of entry ids can filter its rows by StarDust fields inside `WHERE ... IN (...)`. It runs the same pre-flight as `search()`, and the fragment it returns matches nothing once the registry changes, so compile one for each query. A `SubqueryPlan` argument lets a host query with an indexed order and a `LIMIT` stop at its limit on a filter that matches most entries, on MySQL.
- **Background daemons** (all runnable via `bin/stardust`, or from your own code with `runDaemon()`). The **Watcher** keeps slot capacity provisioned and indexes each new page for the fields currently waiting on one. The **Reconciler** drains six work sources (sync queue, async imports, retype backfills, rename rewrites, field-deletion purges, and model-deletion purges) and claims a slot for any filterable field still waiting on one. It also has a dead-letter queue with operator replay, and it recovers import jobs abandoned by a crashed worker, resuming from the last committed checkpoint. The **Liberator** reclaims tombstoned slots, and the **Chronicler** streams CSV/JSON exports to disk.
- **Field lifecycle.** Online field retype, and filterability promotion and demotion, go through a type-coercion matrix, with JSON-payload fallback throughout the backfill window. Demotion is registry-only and takes effect immediately: the slot is tombstoned for the Liberator to reclaim, and reads fall straight back to the payload.
- **Model rename.** `renameModel()` is immediate and complete when it returns. A model's name is a label, not an identity, so entries, slots, filters and exports all keep working untouched and there is no background catch-up to wait for. One caveat is that `schemaBuilder()`'s `createModel()` / `defineModel()` find a model by name, so a setup or seed script still using the old name will create a **second** model rather than finding the renamed one, so update those scripts in step with the rename.
- **Online field rename.** `renameField()` returns as soon as the registry is updated, and the stored data catches up in the background. Because each entry's JSON payload is keyed by field name, a rename rewrites every entry in the model, so it needs a running Reconciler to finish. Nothing breaks while it runs. Reads return the value under the new name for every entry, migrated or not. A client still sending the old name keeps working, because inbound writes are rewritten to the new name before they are stored. Filters on the new name work from the moment the call returns, since a rename never disturbs the index. Filters using the *old* name are rejected outright rather than silently returning nothing. A field being renamed cannot be retyped, promoted, demoted, or compacted until the rewrite finishes.
- **Model deletion.** `deleteModel()` removes a model, its fields and all of its entries. It returns as soon as the registry is updated, and from that moment the model is gone from `listModels()` and `describeModel()`, while reads of it go dark and return an empty page, as if it had never existed. Destroying the data happens in the background and needs a running Reconciler. Unlike a field deletion, **writes to the model are refused** rather than quietly dropped, because an entry written to a model being erased has nowhere to live. This is the only operation in the library that physically deletes entry rows: there is no undelete, so export first if you might want the data back.
- **Field deletion.** `deleteField()` removes a field and its stored values. It returns as soon as the registry is updated, and from that moment the field is gone everywhere you can observe it: reads and `describeModel()` stop reporting it, filters against it are rejected, new CSV exports drop its column, and writes still sending its name have the value dropped. Clearing the values out of already-stored entries happens in the background, so it needs a running Reconciler to finish. Until it does, the data is still physically present in the table (and visible in the JSON artifact of an export that runs during the window), just unreachable through the API. The field's name becomes reusable once that pass completes, not before: registering it again in the meantime raises `FieldDeletionInProgressException` rather than silently handing you back the field being deleted. A field cannot be deleted while it is being renamed or retyped, and once deletion starts it cannot be renamed, retyped, promoted, demoted or compacted. There is no undelete.
- **Schema introspection.** `listModels()` and `describeModel()` report a tenant's models and each field's declared type, so a UI can render the schema without hand-written registry SQL. Every field reports both whether it is *declared* filterable and whether it is *currently* indexed. The two differ during a backfill, and gating on the latter is what stops a UI from offering a filter the engine would reject.
- **Slot maintenance.** `spread:report` shows how many extension pages each model's filterable fields occupy versus the fewest they could, so avoidable joins are visible before they cost you. `compact:model` acts on that: it relocates a fragmented model's fields onto a minimal page set, one field at a time so only one field is unfilterable at any moment, and `--dry-run` prints the plan without touching anything. Compaction declines to run (dry run included) while any field of the model is still being retyped, promoted, demoted or relocated, because a field mid-move has no settled location to plan around, so wait for the Reconciler and re-run.

**Not yet available:**

- **Sorting accepts one key.** You can order by entry id, creation time, or a single indexed field, and for a field you choose whether entries with no value come first or last. Ordering by two fields at once ("by status, then by name") is not supported, because a second key would need a different pagination protocol.
- **Exports cannot be filtered.** An export always covers every non-deleted entry in the model. A `submitExport()` call carrying a non-empty `filter` is **rejected** with `ExportFilterNotSupportedException` rather than accepted and quietly ignored, so you find out at submission instead of discovering a full extract in the artifact. The argument is kept on the request DTO so filtering can be added later without a breaking signature change.
- **Keeping an external search index in sync is up to you.** A custom driver can serve reads from a search service such as Meilisearch or Elasticsearch, but drivers are read-only and StarDust does not yet notify you when entries change. Mirroring your own write calls is not enough either: some changes are applied in the background rather than by a write you made. A field rename rewrites every entry, a type change converts stored values, and a deletion removes them. Until a change feed exists, rebuild the external index from a full export rather than by mirroring writes.

---

## Requirements

- **PHP:** 8.1 or later
- **PHP extensions:** `ext-pdo`, `ext-pdo_mysql`
- **Database:** MySQL 8.0.13+ **or** Percona Server 8.0.13+ **or** MariaDB 10.11+

The engine detects which one it's talking to at boot, so there is no configuration flag to set. MySQL's floor is firm: StarDust leans on functional/conditional unique indexes, which don't exist below 8.0.13. MariaDB has no equivalent index type at any version. The same "at most one live slot per field" invariant is instead enforced there by a generated column plus a plain unique index, which is why MariaDB's own floor (10.11) was chosen independently rather than by mirroring MySQL's. We'd rather refuse to start than corrupt your registry on an engine that silently does the wrong thing.

**One documented behavioral difference on MariaDB:** range filters (`lt`, `lte`, `gt`, `gte`, and a `between` whose bounds straddle it) and field sorts order supplementary-plane Unicode characters (mostly emoji, well outside everyday text) at the opposite end from MySQL. Every other comparison, and ordinary text in any language, is unaffected.

**Not supported:**

- **MariaDB older than 10.11**, because a JSON-column collation divergence found below the 10.11 floor has no configuration-only fix.
- **MySQL and Percona older than 8.0.13**, which lack the functional unique indexes the schema registry depends on. This includes the early 8.0 releases (8.0.0 to 8.0.12), not only 5.7.
- **InnoDB pages smaller than 8 KB.** A server fixes its page size when its data directory is created, and the rows of an extension page with a full set of text slots do not fit a 4 KB page. The default is 16 KB.

Each of these is detected and refused at boot, not discovered in production.

---

## Deployment Requirements

Two deployment modes: the reference mode (persistent processes, the MySQL floor, CLI access, artifact disk, and singleton enforcement for the Watcher), or one bounded `bin/stardust tick` on a schedule for a host with no persistent-process capability, plus which hosting tiers qualify for each, and starting a daemon from your own code with `runDaemon()`: [docs/deployment.md](docs/deployment.md).

---

## Installation

```bash
composer require damarbob/stardust:^0.3@alpha
```

The `@alpha` flag is required while StarDust has no stable release: Composer installs only stable versions by default, so a bare `composer require damarbob/stardust` fails with "Could not find a version … matching your minimum-stability". The flag applies to this one package, and the rest of your dependencies stay on stable versions.

The package's only runtime dependencies are `psr/log` and `psr/clock` (both interface-only packages). It does not pull in a framework, an ORM, a query builder, or a logging implementation.

---

## Complete example

A minimal end-to-end walkthrough: bootstrap the schema, define a model, make its fields filterable, write a few entries, filter, and page through results. (This is the same flow as [`docker/seed.php`](docker/seed.php).)

### 1. Bootstrap

```php
use StarDust\Config\Config;
use StarDust\StarDust;

// ERRMODE_EXCEPTION is required. Emulated prepares work too (PHP's
// default); native ones are what this walkthrough and the test suite use
// by default. See docs/configuration.md.
$pdo = new PDO('mysql:host=127.0.0.1;dbname=app', $user, $pass, [
    PDO::ATTR_ERRMODE          => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

$engine = new StarDust(new Config(pdo: $pdo));
$engine->bootstrap(); // idempotent, safe to call on every deploy
```

### 2. Define the model and its fields

`schemaBuilder()` registers the model and its fields, with no raw `INSERT`s. It's get-or-create, so re-running is safe, and it returns the model id plus a field-name → id map.

```php
use StarDust\Schema\FieldDefinition;

$company = $engine->schemaBuilder()->createModel(tenantId: 1, name: 'company', fields: [
    new FieldDefinition('name',      'string', isFilterable: true),
    new FieldDefinition('employees', 'int',    isFilterable: true),
]);

$modelId = $company->modelId;
```

### 3. Make the filterable fields queryable

Registering a field records *intent*. The field becomes filterable once its value lands in an indexed slot column.

**When the model has no entries yet, registration reserves the slot.** `createModel()` and `defineField()` give a new filterable field an indexed slot in the same call, as long as the model has no entries and an indexed free slot exists. `describeModel()` then reports `isIndexed = true`, and a filter on the field is accepted at once and returns nothing until you write. Set `reserveSlotAtRegistration: false` on `Config` to turn this off. A field registered on a model that already has entries, or while no indexed free slot exists, gets its slot as described next.

**In a running deployment the rest is automatic.** The Watcher notices fields waiting on a slot and provisions pages indexed for them, and the Reconciler then claims a slot for any registered filterable field it finds still unmapped while draining the sync queue. Write an entry touching the field and it becomes queryable a moment later, without you reserving anything. Until that first write has been processed, a filter on the field is rejected with `FieldNotFilterableException`, and `describeModel()` reports the field with `isIndexed = false`. Gate a filter control on `isIndexed` rather than on `isFilterable`.

The manual route below is for one-off setup (a seed script, a test fixture, or a deployment where you want the slot in place before the first write). A fresh install has no page when you register the model, so registration reserved nothing and the route applies as written. If an indexed free slot already existed when you registered, the field holds it and reserving again fails with a duplicate key error, so reserve only for a field whose `isIndexed` is false. A page is created with exactly the slot columns you name, and every one of them is indexed, so name the slots your filterable fields will use, then reserve one per field. A text slot is indexed through a second column, a key the database fills in from it on every write, so nothing about writing or reserving changes:

```php
use StarDust\Page\PageProvisioner;
use StarDust\Slot\SlotReserver;

// Provision a page carrying the two slots the filterable fields will use.
// The page is created with exactly these columns, each with its own
// composite (tenant_id, slot) index (for i_str_01 the index is on its
// key column), and the list may not be empty.
(new PageProvisioner($pdo, $engine->config()->clock, $engine->logger(), $engine->serverEngine()))
    ->provision(filterableSlots: ['i_str_01', 'i_int_01']);

// Reserve one slot per field (free → assigned). Reservation takes the
// lowest-numbered free slot of each type, so 'name' lands on i_str_01 and
// 'employees' on i_int_01, exactly the slots we just indexed.
$reserver = new SlotReserver($pdo, $engine->config()->clock, $engine->logger());
$reserver->reserve($company->fieldId('name'));
$reserver->reserve($company->fieldId('employees'));
```

### 4. Write entries

The same entry can be built two ways, so pick whichever fits the caller. A
JSON/array envelope (`{tenantId, modelId, fields}`, camelCase) is handy when
entries arrive off a wire (CMS, HTTP body, queue), and the typed constructor gives
you IDE validation. Both flow through the **identical** write path: field values
coerce the same way (same `UncoercibleSlotValueException`), and `tenant_id` is
validated (`>= 1`) at the boundary regardless of how the payload was built.

```php
use StarDust\Write\EntryPayload;

// Typed (IDE-validated):
$engine->write(new EntryPayload(tenantId: 1, modelId: $modelId,
    fields: ['name' => 'Acme Corp', 'employees' => 340]));

// From a PHP array, e.g. you already decoded a request body:
$engine->write(EntryPayload::fromArray([
    'tenantId' => 1,
    'modelId'  => $modelId,
    'fields'   => ['name' => 'Globex', 'employees' => 85],
]));

// From a raw JSON string, feeding an HTTP request body straight in:
$body = '{"tenantId": 1, "modelId": ' . $modelId . ',
          "fields": {"name": "Initech", "employees": 510}}';
$engine->write(EntryPayload::fromJson($body));

// Bulk: a JSON array of envelopes straight into bulkWrite():
//   $engine->bulkWrite(EntryPayload::listFromJson($jsonArrayBody));
```

### 5. Filter and paginate

```php
use StarDust\Filter\Ast\LeafNode;
use StarDust\Filter\Json\JsonFilterDecoder;
use StarDust\Read\EntryQuery;

// Build the filter in one of two equivalent ways (the JSON form is used below):
//
//  (a) Typed (IDE-validated):
//      $filter = LeafNode::local('employees', 'gt', 100);
//
//  (b) From a JSON wire payload, e.g. decoded straight from an HTTP
//      request. Returns the same FilterNode the typed form produces;
//      rejections carry a closed error code + RFC 6901 pointer.
$filter = (new JsonFilterDecoder($engine->config()->queryFilterLimits))->decode(
    '{"filter": {"op": "gt",
        "field": {"model": "company", "name": "employees"}, "value": 100}}'
);

// Fetch companies with more than 100 employees, 2 per page.
$page = $engine->read(new EntryQuery(
    tenantId:     1,
    modelId:      $modelId,
    filter:       $filter,
    selectFields: ['name', 'employees'],
    pageSize:     2,
));

foreach ($page->rows as $entry) {
    echo $entry->fields['name'] . ': ' . $entry->fields['employees'] . "\n";
}
// Acme Corp: 340
// Initech: 510

// Page through to exhaustion (this dataset fits in one page, so
// nextCursor is null and the loop exits immediately after page 1).
// A cursor only marks a position: send the same filter, selectFields
// and page size with it, or later pages come back unfiltered.
$cursor = $page->nextCursor;
while ($cursor !== null) {
    $page   = $engine->read(new EntryQuery(
        tenantId:     1,
        modelId:      $modelId,
        filter:       $filter,
        selectFields: ['name', 'employees'],
        pageSize:     2,
        cursor:       $cursor,
    ));
    foreach ($page->rows as $entry) { /* ... */ }
    $cursor = $page->nextCursor;
}
```

### 6. Point read

```php
$firstId = $page->rows[0]->id;
$entry   = $engine->get(tenantId: 1, entryId: $firstId);
echo $entry?->fields['name']; // Acme Corp

// Several entries by id, in one statement, keyed by entry id:
$ids     = array_map(static fn ($row) => $row->id, $page->rows);
$entries = $engine->getMany(tenantId: 1, entryIds: $ids);
```

---

## Construction & schema bootstrap

Constructing `StarDust`, `bootstrap()`, `schemaBuilder()`, the `listModels()` / `describeModel()` introspection pair, and the 48 optional `Config` parameters: [docs/configuration.md](docs/configuration.md).

## Writing entries

Single writes, chunked bulk ingest, async submission, and building payloads from JSON or array envelopes: [docs/writing-entries.md](docs/writing-entries.md).

## Updating and deleting entries

Why `updateEntry()` is a full replace rather than a patch, and why `deleteEntry()` returns `false` where `updateEntry()` throws: [docs/writing-entries.md#updating-and-deleting-entries](docs/writing-entries.md#updating-and-deleting-entries).

## Reading entries

Cursor-paginated reads, the AST filter shape, point reads and batch reads by id, filtering a query of your own with `entryIdSubquery()` and `SubqueryPlan`, JSON-payload fallback, and sorting: [docs/reading-entries.md](docs/reading-entries.md).

## Searching with the JSON wire format

Decoding a JSON filter payload into the AST, the 13-code error taxonomy, the datetime-offset rule, and the normative JSON Schema: [docs/query-filter.md](docs/query-filter.md).

## Custom search drivers

`EntrySearchInterface`, the seven methods a driver implements, and how capability is declared to the pre-flight pipeline: [docs/custom-search-drivers.md](docs/custom-search-drivers.md).

## Changing a field's type or filterability

Retype, filterability promotion and demotion, renaming a field or model, removing a field, and deleting a model, with what is immediate and what needs a running Reconciler: [docs/schema-changes.md](docs/schema-changes.md).

## Async exports

Submitting and polling an export, the per-tenant active-job cap, and the Chronicler's claim, resume and failure semantics: [docs/exports.md](docs/exports.md).

---

## Slot maintenance

`spreadSampler()->report()`, `cardinalitySampler()->report()`, and `compactModel()`, the PHP entry points behind `spread:report`, `cardinality:report`, and `compact:model`: [docs/slot-maintenance.md](docs/slot-maintenance.md).

## Tracing a request through the logs

Supplying your own `correlation_id` and following it across process boundaries into background daemon events: [docs/observability.md](docs/observability.md).

## Errors

Every typed exception the engine throws, what triggers it, and how to handle a `QueryFilterValidationException` wire-format rejection: [docs/errors.md](docs/errors.md).

## CLI

The framework-neutral `bin/stardust` entry point, with bootstrap, the four daemons, the bounded combined `tick` command for hosts with no persistent-process capability, DLQ replay, and the operator-initiated `spread:report` / `cardinality:report` / `compact:model` commands: [docs/cli.md](docs/cli.md).

---

## Testing

StarDust is covered by a smoke suite that runs against a **real MySQL or MariaDB**, with no mocked databases. It skips cleanly when no test database is configured, so a fresh clone runs green out of the box:

```bash
composer install
cp phpunit.xml.dist phpunit.xml         # gitignored; edit with your DB creds
vendor/bin/phpunit --testsuite Smoke
```

A handful of the suite's tests need no database at all (e.g. the wire-format decoder, the event-vocabulary guard, and the schema-conformance cross-check), so they run even on a bare clone.

GitHub Actions runs the same suite on every push against MySQL and against MariaDB 10.11+ (both **must pass**), once more against MySQL with PDO's prepared-statement emulation switched on (**must pass**), plus a job that asserts the suite **fails** against MariaDB 10.6, which is below the supported floor.

For the full setup guide and a breakdown of exactly which behaviours the suite proves, see **[TESTING.md](TESTING.md)**.

---

## Contributing

Bug reports, questions, and pull requests are welcome.

Start with **[CONTRIBUTING.md](CONTRIBUTING.md)**. It covers the requirements, the setup, and the three commands to run before pushing. Most of this project's conventions are enforced by tests rather than by review, so you will hear about a mistake immediately instead of days later.

---

## Legacy

The legacy 0.2.x line (a CodeIgniter 4 library built on Virtual Columns) has been removed from the repository and shares no API with 0.3. Its releases remain installable from the `0.2.0-alpha.x` tags on Packagist. There is no upgrade path between the two.

---

## License

MIT License.
