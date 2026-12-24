<?php

namespace StarDust\Database;

use CodeIgniter\Database\BaseBuilder;
use StarDust\Data\VirtualColumnFilter;
use StarDust\Database\Traits\LegacyAliasTrait;

/**
 * Query Builder for entries table.
 *
 * This builder provides a fluent interface for querying entries with 
 * automatic joining of related tables (entry_data, models, users).
 * 
 * It is primarily obtained via EntriesModel->stardust().
 */
final class EntriesBuilder extends BaseBuilder
{
    /**
     * @var \StarDust\Config\StarDust
     */
    protected $config;

    use LegacyAliasTrait;

    protected $legacyAliasMapping = [
        'id'            => 'entries.id',
        'model_id'      => 'model_data.model_id',
        'model_name'    => 'model_data.name',
        'fields'        => 'entry_data.fields',
        'model_fields'  => 'model_data.fields',
        'user_groups'   => 'model_data.user_groups',
        'created_by'    => 'users.username',
        'edited_by'     => 'editors.username',
        'created_at'    => 'entries.created_at',
        'date_modified' => 'entry_data.created_at',
        'data_id'       => 'entry_data.id',
        'deleted_by'    => 'deleters.username',
        'date_deleted'  => 'entries.deleted_at',
    ];

    public function __construct($tableName, $db, ?array $options = null)
    {
        parent::__construct($tableName, $db, $options);
        $this->config = $options['config'] ?? config('StarDust');
    }

    /**
     * Apply default selection and joins.
     *
     * @return self
     */
    public function default(): self
    {
        return $this->selectDefault()->joinDefault();
    }

    /**
     * Search non-indexed fields using LIKE pattern matching.
     * 
     * ⚠️ Performance Warning: This performs a full table scan inside the JSON blob
     * and is significantly slower than indexed queries. Use only for fields not
     * defined in model_fields or for full-text search requirements.
     * 
     * A field name may hold any character. A value is matched literally, so `%` and `_`
     * in it are not wildcards.
     *
     * @param array $conditions Array of ['field' => 'field_name', 'value' => 'search_term']
     * @return self
     * @throws \InvalidArgumentException If a field name is not valid UTF-8.
     */
    public function likeFields(array $conditions): self
    {
        $this->groupStart();

        foreach ($conditions as $condition) {
            // The name is a quoted member of the JSON path, and the path is a string literal of SQL.
            $member = json_encode((string) $condition['field'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            if ($member === false) {
                throw new \InvalidArgumentException(lang('StarDust.unsupportedFieldName'));
            }

            $path    = SqlEscape::literal($this->db, '$.' . $member);
            $pattern = SqlEscape::likeContains($this->db, strtolower((string) $condition['value']));

            $sql = <<<SQL
                LOWER(
                    JSON_UNQUOTE(
                        JSON_EXTRACT(entry_data.fields, {$path})
                    )
                ) LIKE {$pattern}
                SQL;

            $this->where($sql, null, false);
        }

        $this->groupEnd();

        // Return $this (the wrapper) to allow further chaining
        return $this;
    }

    /**
     * Join with entry_data table
     *
     * @return self
     */
    public function joinEntryData(): self
    {
        return $this->join('entry_data', 'entries.current_entry_data_id = entry_data.id', 'left');
    }

    /**
     * Join with models table
     *
     * @return self
     */
    public function joinModel(): self
    {
        return $this->join('models', 'entries.model_id = models.id', 'left');
    }

    /**
     * Join with model_data table
     * Requires joinModel() to be called first.
     *
     * @return self
     */
    public function joinModelData(): self
    {
        return $this->join('model_data', 'models.current_model_data_id = model_data.id', 'left');
    }

    /**
     * Join with users table as creator
     *
     * @return self
     */
    public function joinCreator(): self
    {
        $table = $this->config->usersTable;
        $id = $this->config->usersIdColumn;
        return $this->join($table, "entries.creator_id = {$table}.{$id}", 'left');
    }

    /**
     * Join with users table as editor
     * Requires joinEntryData() to be called first.
     *
     * @return self
     */
    public function joinEditor(): self
    {
        $table = $this->config->usersTable;
        $id = $this->config->usersIdColumn;
        return $this->join("{$table} as editors", "entry_data.creator_id = editors.{$id}", 'left');
    }

    /**
     * Join with users table as deleter
     *
     * @return self
     */
    public function joinDeleter(): self
    {
        $table = $this->config->usersTable;
        $id = $this->config->usersIdColumn;
        return $this->join("{$table} as deleters", "entries.deleter_id = deleters.{$id}", 'left');
    }

    /**
     * Apply all standard joins for a complete entry record.
     *
     * @return self
     */
    public function joinDefault(): self
    {
        return $this
            ->joinEntryData()
            ->joinModel()
            ->joinModelData()
            ->joinCreator()
            ->joinEditor()
            ->joinDeleter();
    }

    /**
     * Select standard columns (Superset of active and deleted views).
     */
    public function selectDefault(): self
    {
        return $this
            ->selectEntry()
            ->selectModelData()
            ->selectEntryData()
            ->selectUsers();
    }

    /**
     * Select columns from entries table
     */
    public function selectEntry(): self
    {
        return $this->select([
            'entries.id',
            'entries.created_at',
            'entries.deleted_at AS date_deleted'
        ]);
    }

    /**
     * Select columns from model_data table
     */
    public function selectModelData(): self
    {
        return $this->select([
            'model_data.model_id as model_id',
            'model_data.name as model_name',
            'model_data.fields AS model_fields',
            'model_data.user_groups'
        ]);
    }

    /**
     * Select columns from entry_data table
     */
    public function selectEntryData(): self
    {
        return $this->select([
            'entry_data.fields',
            'entry_data.created_at AS date_modified',
            'entry_data.id as data_id'
        ]);
    }

    /**
     * Select columns from users table (creator, editor, deleter)
     */
    public function selectUsers(): self
    {
        $table = $this->config->usersTable;
        $username = $this->config->usersUsernameColumn;

        return $this->select([
            "{$table}.{$username} AS created_by",
            "editors.{$username} AS edited_by",
            "deleters.{$username} AS deleted_by"
        ]);
    }

    /**
     * Filter on a column named by the caller, with a value bound as where() binds it.
     *
     * The operator is taken from VirtualColumnFilter, which allows only a fixed list.
     *
     * @internal Used by EntriesManager for custom filters.
     * @throws \InvalidArgumentException If the column name cannot be quoted safely.
     */
    public function whereVirtualColumn(VirtualColumnFilter $filter, string $column): self
    {
        $sql = SqlEscape::column($column) . ' ';

        if ($filter->value === null && ($filter->operator === '=' || $filter->operator === '!=')) {
            $sql .= $filter->operator === '=' ? 'IS NULL' : 'IS NOT NULL';
        } elseif ($this->isSubquery($filter->value)) {
            $sql .= $filter->operator . ' ' . $this->buildSubquery($filter->value, true);
        } else {
            $sql .= $filter->operator . ' :' . $this->setBind('stardust_filter', $filter->value, true) . ':';
        }

        return $this->where($sql, null, false);
    }

    /**
     * Filter for active entries (not deleted).
     */
    public function whereActive(): self
    {
        return $this->where('entries.deleted_at', null);
    }

    /**
     * Filter for deleted entries.
     */
    public function whereDeleted(): self
    {
        return $this->where('entries.deleted_at IS NOT NULL', null, false);
    }
}
