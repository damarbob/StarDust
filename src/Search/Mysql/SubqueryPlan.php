<?php

declare(strict_types=1);

namespace StarDust\Search\Mysql;

/**
 * How MySQL should run the entry id subquery of ADR 0062 inside a host query.
 *
 * MySQL 8.0 turns `WHERE host.entry_id IN (subquery)` into a semi-join. For a
 * selective filter that is the fast plan, because it starts from the slot
 * index. For a filter that matches most entries it reads and sorts every match
 * before the host's `LIMIT` applies. Writing the subquery as a correlated
 * `EXISTS` does not change that, because MySQL turns `EXISTS` into the same
 * semi-join.
 *
 * {@see self::HostDrives} turns the semi-join off, so the host query reads its
 * own rows in its own order and checks each one against the subquery, and a
 * host query that walks an index in its `ORDER BY` stops at its `LIMIT`. The
 * engine cannot see the host query, so the host chooses. ADR 0062 Decision 8
 * has the measurements.
 */
enum SubqueryPlan
{
    /**
     * No hint. The optimiser chooses, which on MySQL 8.0 means a semi-join that
     * reads every match. Best for a selective filter.
     */
    case Optimizer;

    /**
     * The optimizer hint `NO_SEMIJOIN()`. MySQL then either checks each host
     * row through the primary key of `entry_data` or builds the set of matching
     * ids once and looks each host row up in it, choosing by cost. Best for a
     * broad filter in a host query with an indexed order and a `LIMIT`. A few
     * milliseconds slower for a selective filter, and slower still when the
     * host query has to read all its rows anyway.
     *
     * The hint is MySQL only. MariaDB 10.11 reads it as a plain comment and
     * plans the subquery exactly as under {@see self::Optimizer}, with the same
     * rows and the same cost, so on MariaDB this case has no effect.
     */
    case HostDrives;

    /**
     * The text that goes right after the subquery's `SELECT`, with its
     * trailing space, or an empty string.
     */
    public function hint(): string
    {
        return match ($this) {
            self::Optimizer  => '',
            self::HostDrives => '/*+ NO_SEMIJOIN() */ ',
        };
    }
}
