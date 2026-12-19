# Deployment requirements

StarDust ships two ways to keep its slot machinery healthy: four persistent background daemons (Watcher, Reconciler, Liberator, Chronicler), or — for a host that cannot run persistent processes — one bounded `bin/stardust tick` command run on a schedule. Pick one deployment mode per installation; don't mix them (see below).

## Persistent-process deployment (the reference mode)

A supported persistent-process deployment target MUST provide all of the following.

1. **Persistent background processes or long-running containers** — systemd, supervisor, Docker / Kubernetes / ECS, or equivalent.
2. **MySQL 8.0.13+ or Percona 8.0.13+, or MariaDB 10.11+** (also covered by [Requirements](../README.md#requirements)). MariaDB older than 10.11 and MySQL/Percona older than 8.0.13 are rejected — StarDust detects the server and version at boot and refuses to run below either floor. It also refuses a server whose InnoDB pages are smaller than 8 KB, and the default is 16 KB.
3. **PHP 8.x with CLI access** for the `bin/stardust` entry point.
4. **Local filesystem write access** for the Chronicler's async export artifacts (a mounted volume in container deployments).
5. **PID-file or orchestrator-level singleton enforcement for the Watcher** — the in-database advisory lock is a safety net, not the primary enforcement mechanism. The Liberator is multi-worker (page-table-granularity `GET_LOCK` exclusion, not a process singleton) — run as many `bin/stardust liberator` processes as you want reclaim throughput.

**Supported deployment tiers:**

| Tier | Verdict |
| :--- | :--- |
| Free shared hosting (no shell, no cron, no persistent processes, no scheduled URL fetch) | Unsupported at any level. |
| Free shared hosting with a scheduled URL fetch (no shell, no cron) | See **Cron-only / shared hosting** below — drive `StarDust::tick()` from the URL fetch instead of a crontab line. |
| Paid shared hosting, cron-only, MySQL 8 or MariaDB 10.11+ | See **Cron-only / shared hosting** below. |
| Paid shared hosting, cron-only, MariaDB older than 10.11 | Unsupported — rejected regardless of deployment mode. |
| VPS with systemd / supervisor | Supported — reference deployment. |
| Containerized (Docker Compose, Kubernetes, ECS) | Supported — recommended for production at scale. |

## Starting a daemon from your own code

`bin/stardust` is one way to start a daemon, and `StarDust::runDaemon()` is the other. It is the method the four daemon commands call, and a framework integration uses it to start a daemon from its own console command without rebuilding the pid file lock and the poll loop.

```php
// One of StarDust::DAEMONS: 'watcher', 'reconciler', 'liberator' or 'chronicler'.
$engine->runDaemon('reconciler');
```

The call runs until the daemon is asked to shut down, then returns. Each daemon polls at its own configured interval. The Watcher takes its pid file lock first and releases it on the way out, and `runDaemon('watcher')` throws `WatcherSingletonViolationException` when another process already holds the lock. The Reconciler, Liberator and Chronicler take no lock, so run as many of them as you want.

By default the method listens for `SIGTERM` and `SIGINT` when `ext-pcntl` is loaded, and for the `.shutdown` flag file described in the [CLI](cli.md) page. To stop it some other way, pass your own `StarDust\Daemon\ShutdownSignal` as the second argument. The Chronicler is given the same signal, so a shutdown request lands at the next chunk boundary of an export and does not wait for the whole job.

A name that is not in `StarDust::DAEMONS` throws `InvalidArgumentException` before anything runs, so a console argument can be passed straight through.

## Cron-only / shared hosting

**The real exclusion is shell-less and cron-less hosting, not "shared hosting" as a category.** A cPanel-style account with a real MySQL 8 (or MariaDB 10.11+) database and a crontab is a supported target, including async exports with `--exports` (below); the exclusion above only bites a host with none of those. **Shared hosting commonly means MariaDB** — check the version with your host: 10.11 or newer works exactly as described in this section, while anything older than 10.11 is rejected outright at boot regardless of deployment mode.

`bin/stardust tick` runs the Watcher, Liberator and Reconciler as one bounded pass over a single database connection, stopping when it runs out of work, runs out of its time budget, or is asked to shut down. One cron line replaces the four persistent daemons above — which matters beyond convenience: four permanently-resident daemon processes hold four MySQL connections continuously, and shared hosts commonly cap the account's total connections in the low tens, shared with the site itself.

**A minimal crontab entry:**

```cron
* * * * * flock -n /home/youraccount/stardust.lock /usr/bin/php /home/youraccount/bin/stardust tick --budget=50 >> /home/youraccount/logs/stardust-tick.log 2>&1
```

- `flock -n` stops an overlapping firing from starting a second run if the previous one is still finishing — belt-and-braces alongside `tick`'s own pid-file check, which only guards the Watcher, not the whole run. This example's lock file sits under the account home directory, which is unreliable for `flock` on some hosts — see the NFS note below before relying on it in production.
- `--budget=50` keeps the run comfortably inside a one-minute cron period; StarDust also clamps this against PHP's own `max_execution_time` when the SAPI reports a nonzero ceiling, so a smaller host-imposed limit is respected automatically.
- Redirect output somewhere the account can actually write — cron's default is to email every line to the account owner, which floods an inbox fast on a per-minute schedule.
- **The cardinality and spread advisories need no crontab line of their own.** The line above reaches them: the advisory schedule lives in the database, so it survives a process that exits after every run, and the roughly-daily sample fires from whichever `tick` invocation first finds it due. The schedule is shared, so one sample runs per interval across the whole deployment rather than one per host. `--advisories` remains available to force a sample immediately, whatever the schedule says:

```cron
0 3 * * * flock -n /home/youraccount/stardust.lock /usr/bin/php /home/youraccount/bin/stardust tick --budget=50 --advisories >> /home/youraccount/logs/stardust-tick.log 2>&1
```

**Exports need an explicit `--exports` flag, and are off by default.** Without it, `bin/stardust tick` never runs the Chronicler at all. With it, `tick` composes the Chronicler last in each round, and a large export cooperatively yields back to `pending` — with its resume anchor intact — once the run's own budget deadline is reached, rather than running to completion regardless of size:

```cron
* * * * * flock -n /home/youraccount/stardust.lock /usr/bin/php /home/youraccount/bin/stardust tick --budget=50 --exports >> /home/youraccount/logs/stardust-tick.log 2>&1
```

A large export therefore completes over several cron firings rather than one — each firing's `tick` picks up wherever the last one's budget ran out, the same way it already resumes any other in-progress work.

**The pre-claim disk gate does see a per-account quota.** It used to check only partition-level free space, which a per-user quota is invisible to — on a measured ext4 account one megabyte from its limit, the filesystem reported itself 91% free while every write failed. The gate now also *writes* a small probe file into your artifact directory each tick and deletes it again, so it declines to claim new export work whenever it genuinely cannot write, whatever the reason — quota exhausted, disk full, or the directory not being writable by the daemon user. Jobs stay `pending` and a `low_disk` warning is emitted each tick, rather than being claimed and then dying. Set `chroniclerDiskProbeBytes` to `0` to disable the probe and get the old free-space-ratio-only behaviour back.

Two things the probe does not do. It proves that *its own* probe size can be written, not that a multi-gigabyte export will fit — an export that outruns the remaining space still ends as `failed:disk_full` mid-write. And garbage collection only runs on idle ticks, so a `tick --exports` schedule that is always busy with in-progress exports never reclaims timed-out artifacts; if you run exports continuously, watch your artifact directory's size rather than assuming the 24-hour cleanup has happened.

**Never run `bin/stardust tick` alongside the individual `watcher` / `reconciler` / `liberator` commands on the same installation.** `tick` takes the Watcher's pid-file lock itself, so a persistent `watcher` process already running makes every `tick` invocation report a harmless no-op skip (exit code 0) rather than doing its job — the two modes are not meant to complement each other, only to substitute for each other. (The Liberator and the Chronicler are the exceptions: both are multi-worker with no pid-file lock, so a `tick --exports` run and a standalone `liberator` or `chronicler` process can coexist without either being skipped — they simply divide the work by whichever rows or pages each claims first. Running either alongside `tick` is harmless, just redundant with what `tick` already covers.)

**Shared `mysqld` needs `lockNamespace` set apart on some hosts.** StarDust takes two MySQL advisory locks, and MySQL scopes advisory lock names to the whole server rather than to your database — so on a shared-hosting `mysqld` serving several accounts, two independent StarDust installations would otherwise compete for the same lock names. `Config::$lockNamespace` defaults to `null`, which derives a private namespace from your database name and your table prefix and needs no action from you; see [Construction & schema bootstrap](configuration.md) for when to set it explicitly. **Upgrading to this version needs a one-time pause**: locks named under the old, unqualified scheme and the new per-installation one do not recognise each other, so stop your `tick` cron line (or your persistent daemons) before deploying rather than letting old and new code race each other — on a cron schedule that costs one skipped run.

**A host that gives you one database usually shares it with other software.** StarDust's tables have fixed names, so set `Config::$tablePrefix` (or `STARDUST_TABLE_PREFIX` for the CLI) before the first bootstrap, and a table of the same name that belongs to another application is left alone. A second StarDust installation in the same database, such as a staging copy, takes a prefix of its own, and the two keep separate lock names, pid files and shutdown flag files, so neither holds up the other's `tick`. See [Construction & schema bootstrap](configuration.md).

**No shell access at all, but scheduled URL fetches are available** (a common paid-tier alternative to cron): drive `StarDust::tick()` from a small script behind a web-accessible URL instead of the CLI. Gate it with a shared secret checked via `hash_equals()` — a public, unauthenticated URL that triggers real database work is a free amplification handle for anyone who finds it — and keep the same budget and single-schedule discipline as the crontab line above.

**A note on `flock` and network filesystems.** Some hosts mount the account's home directory over NFS, where advisory locking has historically been unreliable. If yours does, the `flock -n` line above is not a guarantee — check with your host, or route the lock file to local (non-NFS) storage if one is available.

**Default `artifactDir` and `pidFileDir` must not resolve anywhere web-servable.** The default (`sys_get_temp_dir()`) is usually fine, but confirm it is outside your account's docroot before going live — some shared-hosting layouts put the obvious writable path inside `public_html`.

## Upgrading a running deployment

Finish the rollout of a release that indexes text fields through a computed key (see [Slot](../GLOSSARY.md#slot)) before that release builds its first page. A process from an earlier release cannot claim a text slot on a page built with a key, because it does not know that such a page indexes the slot through a second column. Its Watcher counts none of those slots as usable and provisions another page on every poll until it is replaced. Its reads and writes on such a page stay correct, though a read is not indexed there and a write fills the key as usual.

In practice, replace every process of the old release before the new release's Watcher first provisions a page, since only a page it builds carries a key. That means the four daemons in the reference mode, or the scheduled `tick` in the cron mode. Pages that already exist are never altered, so an upgraded database keeps its text fields on the older pages until their free text slots run out, and a new database builds pages with keys from the start.

## Text fields on older and newer pages

An upgraded database has both kinds of page. A newer page has a key column beside each text column (`i_str_01_k` next to `i_str_01`), and `SHOW CREATE TABLE entry_slots_page_1` shows which kind a page is. New text fields take free text slots on the older pages first, and no command moves an existing field to a newer page, so a field stays on the kind of page it started on.

The older pages have one limit that can surprise you. A row that holds several long values in filterable text fields can be written but then not updated. InnoDB keeps a copy of a row's earlier state for every change, so that the statement can be rolled back, and for an indexed text value stored outside the row's page that copy includes up to 766 characters of the value. When the copy outgrows its limit, the statement fails with MySQL error 1713, "Undo log record is too big". In a test with 25 text fields on 16 KB InnoDB pages, an update failed once more than 4 of them held 4,096 ASCII characters, or more than 16 held 800. Inserting such a row works, so the first sign is usually a failed `updateEntry()`. The same limit stops the background work that updates the row's slots, which covers clearing a slot for reuse, a retype or promotion backfill and the purge after `deleteModel()`. Keep long free text in fields that are not filterable. Those live in the JSON payload only and never take a slot, so the limit does not reach them. On a newer page, the same tests ran without this error for all 25 slots.

A newer page stores a key of about 50 bytes beside every text value, so its rows are wider. What that does to a table depends on the values. With 100,000 entries and three short text fields, the tables grew from 175.6 MB to 206.8 MB. With 400,000 entries and four filled text fields, table data was about 1.5 times the size and index data about the same, and point reads took 1.25 to 1.4 times as long with a 256 MB buffer pool. With 25 text fields of 255 characters, the tables with their indexes were smaller overall, because an index entry on an older page is the value itself and on a newer page a 48 byte key. A row with all 25 text slots filled keeps its values in the row's own page up to about 272 ASCII characters per slot on a newer page, against about 320 on an older one. Bulk writes through the engine cost about the same on MySQL 8.0 in paired runs, although loading 100,000 entries took about 12% longer on MySQL 8.0.13 in one data set. Updates, slot clearing and deletes were not timed through the engine, and MariaDB was not run.
