<?php
/**
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 */

namespace WPS\core;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from plugin constants, $wpdb properties or quoted identifiers, and every value is bound with placeholders or cast to int.

class Query
{
    private $output = OBJECT;

    private string $sql = '';
    private bool $raw_sql = false;
    private bool $single_column = false;

    private string $action = 'SELECT';
    private array $tables = [];
    private array $columns = [];
    private array $where = [];
    private array $values = [];
    private array $orderby = [];
    private array $groupby = [];
    private array $having = [];
    private array $joins = [];
    private int $limit = 0;
    private int $offset = 0;

    private array $table_aliases = [];

    private array $references_map = [];

    private bool $debug = false;

    private bool $use_reference;

    private array $merging_tables = [];

    private function invalidate_sql(): void
    {
        $this->sql = '';
        $this->raw_sql = false;
    }

    private function __construct($output, $useReference)
    {
        $this->use_reference = $useReference;

        $this->output($output);
    }

    public function output($output): Query
    {
        $this->output = $output;
        return $this;
    }

    public static function getInstance($output = OBJECT, $useReference = false): Query
    {
        return new self($output, $useReference);
    }

    public static function withSQL(string $sql): Query
    {
        $q = new self(OBJECT, false);
        $q->sql = trim($sql);
        $q->raw_sql = true;
        return $q;
    }

    public static function recursive($table, $s_id, $p_alias, $start_id, $parent_stop = 0)
    {
        global $wpdb;

        // Creiamo l'istanza della query
        $sq = Query::getInstance()
            ->select([$s_id, $p_alias], $table)
            ->where([$s_id => $start_id])->compile();

        $mq = Query::getInstance(OBJECT, true)
            ->select(["$s_id", "$p_alias"], $table)   // colonne e tabella principale
            ->join(
                $table,              // tabella base (tt)
                't_hierarchy',       // tabella da joinare (th)
                [$s_id => $p_alias], // condizione: tt.id = th.alias
                'INNER JOIN'         // tipo di join
            )
            ->compile();


        $rq = Query::getInstance()
            ->select([$s_id], "t_hierarchy")
            ->where([$p_alias => $parent_stop])->compile();

        $res = "WITH RECURSIVE t_hierarchy AS ($sq UNION ALL $mq) $rq;";

        return $wpdb->get_var($res);
    }

    public function alter($table, $action)
    {
        return $this->wpdb()->query("ALTER TABLE $table $action;");
    }

    public function query($single = false, $use_col = false)
    {
        global $wpdb;

        if ($this->sql === '' && !$this->raw_sql) {
            $this->compile();
        }

        if ($this->sql === '') {
            return false;
        }

        if ($this->debug) {
            print_r($this->sql);
        }

        if ($this->raw_sql) {
            if (!preg_match('/^SELECT\b/i', $this->sql)) {
                return $wpdb->query($this->sql);
            }
            $single_column = ($single || $use_col) && !preg_match('/^SELECT\s+(?:DISTINCT\s+)?(?:[\w`]+\.)?\*\s+FROM\b/i', $this->sql);
        }
        elseif ($this->action !== 'SELECT') {
            return $wpdb->query($this->sql);
        }
        else {
            $single_column = $this->single_column;
        }

        if ($single) {
            return $single_column ? $wpdb->get_var($this->sql) : $wpdb->get_row($this->sql, $this->output);
        }

        return $use_col && $single_column ? $wpdb->get_col($this->sql) : $wpdb->get_results($this->sql, $this->output);
    }

    public function compile($debug = false): string
    {
        global $wpdb;

        if ($this->raw_sql) {
            return $this->sql;
        }

        $action = $this->action;
        if ($action === 'SELECT') {
            $orderby = $this->orderby ? $this->parse_statement($this->orderby, 'ORDER BY', ', ') : '';
            $groupby = $this->groupby ? $this->parse_statement($this->groupby, 'GROUP BY', ', ') : '';
            $having = $this->having ? $this->parse_statement($this->having, 'HAVING', ' ') : '';
            $limit = $this->limit ? "LIMIT $this->limit" : '';
            $offset = '';
            if ($this->offset) {
                $limit = $limit ?: 'LIMIT 18446744073709551615';
                $offset = "OFFSET $this->offset";
            }
        }

        $columns = [];
        if ($action === 'SELECT' || $action === 'INSERT') {
            foreach ($this->columns as $field) {
                $column = $field['name'];
                $prefix = $this->get_table_alias($field['table'], true);
                if ($prefix !== '') {
                    if (strcspn($column, ". \t\r\n(,") === strlen($column)) {
                        $column = $prefix . $column;
                    }
                    elseif (preg_match('/^((?:DISTINCT(?:ROW)?\s+)?(?:\w+\(\s*(?:DISTINCT\s+)?)?)(`[^`]+`|[a-z_][\w$]*)(?=\s*\)?(?:\s+(?:AS\s+)?(?:`[^`]+`|\w+))?\s*$)/i', $column, $parts)) {
                        $column = substr_replace($column, $prefix, strlen($parts[1]), 0);
                    }
                }

                $columns[] = $column;
            }
        }

        $tables = [];
        foreach ($this->tables as $table) {

            $tables[] = ($this->use_reference ? "$table AS " . $this->get_table_alias($table) : $table) . ' ' . ($this->joins[$table] ?? '');
        }
        $tables = implode(', ', $tables);

        $conditions = $this->merging_tables
            ? array_merge($this->where, $this->parse_merging_tables())
            : $this->where;
        $where_clause = count($conditions) > 1 ? self::join_clauses($conditions, ' AND ') : ($conditions[0] ?? []);
        $where_bindings = $where_clause['bindings'] ?? [];
        $where = $where_clause['sql'] ?? '';
        if ($where !== '') {
            $where = "WHERE 1=1 AND $where";

            if ($action === 'INSERT') {
                $action = 'UPDATE';
            }
        }

        if ($tables === '') {
            if (!$debug) {
                $this->sql = '';
            }
            return '';
        }

        $sql = '';
        $bindings = [];
        switch ($action) {
            case 'SELECT':
                $columns_list = implode(', ', $columns) ?: '*';
                $sql = "SELECT $columns_list FROM $tables $where $groupby $having $orderby $limit $offset";
                $bindings = $where_bindings;
                $this->single_column = count($columns) === 1 && !str_ends_with($columns_list, '*');
                break;

            case 'DELETE':
                $sql = "DELETE FROM $tables $where";
                $bindings = $where_bindings;
                break;

            case 'TRUNCATE':
                $sql = "TRUNCATE $tables";
                break;

            case 'INSERT':
                $columns_list = implode(', ', $columns) ?: '*';
                $values = $this->build_insert_values_clause($columns);
                if ($columns_list !== '*' && $values['sql'] !== '') {
                    $sql = "INSERT INTO $tables ($columns_list) VALUES ({$values['sql']})";
                    $bindings = $values['bindings'];
                }
                break;

            case 'UPDATE':
                $values = $this->build_update_values_clause();
                if ($values['sql'] !== '') {
                    $sql = "UPDATE $tables SET {$values['sql']} $where";
                    $bindings = array_merge($values['bindings'], $where_bindings);
                }
                break;
        }

        $sql = trim($sql, ' ');

        if ($sql !== '' && !empty($bindings)) {
            $sql = (string)$wpdb->prepare($sql, $bindings);
        }

        if (!$debug) {
            $this->sql = $sql;
        }

        return $sql;
    }

    private function build_insert_values_clause(array $columns): array
    {
        $rows = [];
        $bindings = [];

        if (empty($columns) || empty($this->values)) {
            return self::new_clause('');
        }

        foreach ($this->values as $tuple) {
            $row = [];
            foreach ($columns as $column) {
                $clause = $tuple[$column] ?? null;
                $row[] = $clause['sql'] ?? 'DEFAULT';
                foreach ($clause['bindings'] ?? [] as $binding) {
                    $bindings[] = $binding;
                }
            }
            $rows[] = implode(', ', $row);
        }

        return self::new_clause(implode('), (', $rows), $bindings);
    }

    private function build_update_values_clause(): array
    {
        $assignments = [];
        $bindings = [];
        $values = $this->values[0] ?? [];

        foreach ($this->columns as $column) {
            $column_name = $column['name'];

            if ($column_name === '' || !array_key_exists($column_name, $values)) {
                continue;
            }

            $clause = $values[$column_name];
            $assignments[] = $column_name . ' = ' . $clause['sql'];
            foreach ($clause['bindings'] as $binding) {
                $bindings[] = $binding;
            }
        }

        return self::new_clause(implode(', ', $assignments), $bindings);
    }

    private function parse_statement(array $groups, string $statement, string $separator): string
    {
        $states = [];
        foreach ($groups as $group) {
            foreach ($group as $maybe_table => $state) {
                if (!is_scalar($state) || trim((string)$state) === '') {
                    continue;
                }

                if ($this->use_reference) {
                    $maybe_table = $this->get_table_alias(is_numeric($maybe_table) ? '' : $maybe_table);
                    $states[] = trim("$maybe_table.$state", '.');
                }
                else {
                    $states[] = $state;
                }
            }
        }

        return $states ? $statement . ' ' . implode($separator, $states) : '';
    }

    private function get_table_alias($table, $dot = false, $auto_set = false)
    {
        if (!$this->use_reference || $table === '' || !is_scalar($table)) {
            return '';
        }

        if ($auto_set && !isset($this->table_aliases[$table])) {
            $this->set_table_alias([$table => 0]);
        }

        $alias = $this->table_aliases[$table] ?? '';
        return $dot && $alias !== '' ? "$alias." : $alias;
    }

    /**
     * Change table reference,
     * Works only before where method call
     */
    public function set_table_alias(array $tables): Query
    {
        $this->invalidate_sql();

        foreach ($tables as $table => $reference) {
            $table = trim((string)$table);

            if ($table === '') {
                continue;
            }

            if (is_numeric($reference)) {
                $index = count($this->table_aliases);
                do {
                    $reference = "T" . $index++;
                } while (isset($this->references_map[$reference]));
            }

            $previous = $this->table_aliases[$table] ?? null;
            if ($previous !== null && ($this->references_map[$previous] ?? null) === $table) {
                unset($this->references_map[$previous]);
            }

            $this->table_aliases[$table] = $reference;
            $this->references_map[$reference] = $table;
        }

        return $this;
    }

    private function parse_merging_tables(): array
    {
        $clauses = [];

        foreach ($this->merging_tables as $conditions) {
            if (!is_array($conditions) || count($conditions) < 2) {
                continue;
            }

            $compare = $conditions['compare'] ?? '=';
            unset($conditions['compare']);

            $tab1 = wps_array_key_next($conditions);
            if ($tab1 === null || !isset($conditions[$tab1])) {
                continue;
            }
            $field1 = $conditions[$tab1];
            $tab1_reference = $this->get_table_alias($tab1);

            $tab2 = wps_array_key_next($conditions);
            if ($tab2 === null || !isset($conditions[$tab2])) {
                continue;
            }
            $field2 = $conditions[$tab2];
            $tab2_reference = $this->get_table_alias($tab2);

            if ($tab1_reference !== '' && $tab2_reference !== '') {
                $clauses[] = self::new_clause("$tab1_reference.$field1 $compare $tab2_reference.$field2", [], true);
            }
        }

        return $clauses;
    }

    private static function new_clause(string $sql, array $bindings = [], bool $raw = false): array
    {
        return [
            'sql' => $sql,
            'bindings' => $bindings,
            'raw' => $raw,
        ];
    }

    private static function join_clauses(array $clauses, string $joiner): array
    {
        $sql = [];
        $bindings = [];

        foreach ($clauses as $clause) {
            $fragment = $clause['sql'];

            if ($fragment === '') {
                continue;
            }

            $sql[] = $fragment;
            foreach ($clause['bindings'] as $binding) {
                $bindings[] = $binding;
            }
        }

        return self::new_clause(implode($joiner, $sql), $bindings);
    }

    private static function render_clause($clause): string
    {
        return self::prepare_sql($clause['sql'], $clause['bindings']);
    }

    private static function prepare_sql(string $sql, array $bindings): string
    {
        global $wpdb;

        if ($sql === '' || empty($bindings)) {
            return $sql;
        }

        return (string)$wpdb->prepare($sql, $bindings);
    }

    private static function placeholder_for_value($value): array
    {
        if (is_bool($value)) {
            $value = $value ? 1 : 0;
        }
        elseif (is_null($value)) {
            $value = '';
        }

        if (is_int($value)) {
            return ['%d', $value];
        }

        if (is_float($value)) {
            return ['%f', $value];
        }

        return ['%s', $value];
    }

    private static function raw_scalar($value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_null($value)) {
            return '';
        }

        return (string)$value;
    }

    private static function build_list_clause(array $value, bool $unquoted): ?array
    {
        $fragments = [];
        $bindings = [];

        foreach ($value as $item) {
            if ($item === null || $item === '') {
                continue;
            }

            if ($unquoted) {
                $fragments[] = self::raw_scalar($item);
            }
            else {
                [$placeholder, $binding] = self::placeholder_for_value($item);
                $fragments[] = $placeholder;
                $bindings[] = $binding;
            }
        }

        return $fragments ? self::new_clause('(' . implode(',', $fragments) . ')', $bindings, $unquoted) : null;
    }

    /**
     * [
     *      ['key' => '', 'value' => '', 'compare' => ''],
     *      ['key' => 'value', 'compare' => ''],
     *      ['key' => 'value']
     * ]
     * ['key' => '', 'value' => '', 'compare' => ''],
     * ['key' => 'value', 'compare' => ''],
     * ['key' => 'value']
     *
     * (column => [table2 => column], table1)
     */
    public function parse_fields($fields, $escape = true, $prefix = '', $unquoted = false): array
    {
        return array_map(
            static function ($clause) {
                return self::render_clause($clause);
            },
            $this->build_fields($fields, $escape, $prefix, $unquoted)
        );
    }

    private function build_fields($fields, $escape = true, $prefix = '', $unquoted = false): array
    {
        $parsed = [];

        if (!is_array($fields)) {
            return $parsed;
        }

        // A flat field map may contain columns named key and value.
        if (isset($fields['compare'])) {
            $fields = [$fields];
        }

        foreach ($fields as $maybe_table => $field) {

            $compare = false;
            $key = $maybe_table;
            $iter_unquoted = $unquoted;

            if (is_array($field)) {
                $compare = $field['compare'] ?? false;

                if ($prx = $this->get_table_alias($maybe_table)) {
                    // handles table_name => [...]
                    $parsed = array_merge($parsed, $this->build_fields($field, true, $prx, $unquoted));
                    continue;
                }

                if ($prx = $this->get_table_alias(key($field))) {

                    // handles ([column => [table2 => column]], table1, ...)
                    $field = "$prx." . $field[key($field)];
                    // allowed to unquote because is prefixed by a table (alias)
                    $iter_unquoted = true;
                }
                else {
                    unset($field['compare']);

                    if (isset($field['key'], $field['value'])) {
                        $key = $field['key'];
                        $field = $field['value'];
                    }
                    elseif (is_numeric($key)) {
                        // handles 1 => [key => value, 'compare'? => '=']
                        $key = key($field);
                        $field = $field[$key] ?? null;
                        if ($field === null) {
                            continue;
                        }
                    }
                    // handles one level array [key => value]
                }
            }
            elseif ($field === null) {
                continue;
            }

            $clause = self::build_field_clause($key, $compare, $field, $escape, $iter_unquoted, $prefix);
            if ($clause !== null) {
                $parsed[] = $clause;
            }
        }

        return $parsed;
    }

    private static function build_field_clause($key, $compare, $value, $escape, $unquoted, $prefix): ?array
    {
        global $wpdb;

        if (!$compare) {
            $compare = (is_array($value) ? 'IN' : '=');
        }
        else {
            $compare = strtoupper($compare);
        }

        $bindings = [];
        if (str_contains($compare, 'BETWEEN')) {
            $range = array_values((array)$value);
            $start = $range[0] ?? '';
            $end = $range[1] ?? '';

            if ($unquoted) {
                $value_sql = self::raw_scalar($start) . ' AND ' . self::raw_scalar($end);
            }
            else {
                list($start_placeholder, $start_binding) = self::placeholder_for_value($start);
                list($end_placeholder, $end_binding) = self::placeholder_for_value($end);
                $value_sql = "$start_placeholder AND $end_placeholder";
                $bindings = [$start_binding, $end_binding];
            }
        }
        elseif (is_array($value)) {
            $value_clause = self::build_list_clause($value, $unquoted);

            if (is_null($value_clause)) {
                return $compare === 'IN' ? self::new_clause('0=1') : null;
            }

            $value_sql = $value_clause['sql'];
            $bindings = $value_clause['bindings'];
        }
        elseif (is_bool($value)) {
            if ($unquoted) {
                $value_sql = $value ? '1' : '0';
            }
            else {
                $value_sql = '%d';
                $bindings = [$value ? 1 : 0];
            }
        }
        elseif (is_string($value) && $unquoted && 1 === preg_match('#^[(\s]*SELECT\s+#i', $value)) {
            $value = trim($value);

            if (!str_starts_with($value, '(')) {
                $value = "($value)";
            }

            $value_sql = $value;
        }
        else {
            $is_like_compare = str_contains($compare, 'LIKE');

            if ($unquoted) {
                $value_sql = $is_like_compare ? "%" . trim(self::raw_scalar($value), "' %") . "%" : self::raw_scalar($value);
            }
            else {
                if ($is_like_compare) {
                    $string_value = trim((string)$value, "' %");
                    $value = $escape ? "%" . $wpdb->esc_like($string_value) . "%" : "%" . $string_value . "%";
                }

                [$value_sql, $binding] = self::placeholder_for_value($value);
                $bindings = [$binding];
            }
        }

        if ($prefix !== '' && !str_contains((string)$key, '.')) {
            $key = "$prefix.$key";
        }

        return self::new_clause("$key $compare $value_sql", $bindings, $unquoted);
    }

    public function wpdb()
    {
        global $wpdb;
        return $wpdb;
    }

    public function query_one()
    {
        return $this->query(true);
    }

    public function query_multi(): array
    {
        return (array)$this->query(false, true) ?: [];
    }

    public function get_row()
    {
        return $this->query(true);
    }

    public function get_results()
    {
        return $this->query(false);
    }

    public function get_var()
    {
        return $this->query(true);
    }

    public function get_col(): array
    {
        return (array)$this->query(false, true) ?: [];
    }

    public function first()
    {
        return $this->limit(1)->query(true);
    }

    public function select($columns, $table = ''): Query
    {
        return $this->action('SELECT')->tables($table)->columns($columns, $table);
    }

    /**
     * $columns = [ 'field1', 'field2' ];
     * $columns = [ 'table1'=> 'field1', 'table1' => 'field2' ];
     * $columns = 'field'
     */
    public function columns($columns, $table = '', $append = false): Query
    {
        $this->invalidate_sql();

        if (!is_array($columns)) {
            $columns = [$columns];
        }

        $reference_ALL = $this->get_table_alias($table);

        $_columns = [];

        foreach ($columns as $reference => $field) {
            if (!is_scalar($field)) {
                continue;
            }

            if ($append) {
                foreach ($this->columns as $item) {
                    if ($item['name'] === $field) {
                        continue 2;
                    }
                }
            }

            $field = trim((string)$field);

            if ($field === '') {
                continue;
            }

            if ($field != '*') {
                $as_table = $reference_ALL ?: (is_numeric($reference) ? "T$reference" : $this->get_table_alias($reference));
            }
            else {
                $as_table = '';
            }

            $_columns[] = [
                'table' => $this->get_table($as_table),
                'name'  => $field,
            ];
        }

        $this->columns = $append ? array_merge($this->columns, $_columns) : $_columns;

        return $this;
    }

    private function get_table($reference)
    {
        return $this->references_map[$reference] ?? $reference;
    }

    /**
     * $from = [ 'table1', 'table2' ]
     * $from = ['T1' => 'table1', 'T2' => 'table2' ]
     * $from = 'table'
     */
    public function tables($tables, array ...$joining_tables): Query
    {
        $this->invalidate_sql();

        if (!empty($tables)) {

            if (!is_array($tables)) {
                $tables = [$tables];
            }

            foreach ($tables as $key => $table) {
                if (!is_scalar($table)) {
                    continue;
                }

                $table = trim((string)$table);

                if ($table === '') {
                    continue;
                }

                if (str_starts_with($table, 'SELECT')) {
                    $table = "($table)";
                    $this->use_reference = true;
                }

                $this->tables[] = $table;

                $this->set_table_alias([$table => $key]);
            }

            $this->merge_tables(...$joining_tables);
        }

        return $this;
    }

    public function merge_tables(array ...$joining_tables): Query
    {
        $this->invalidate_sql();

        if (!empty($joining_tables)) {

            foreach ($joining_tables as $joining_table) {
                $this->merging_tables[] = $joining_table;
            }
        }

        return $this;
    }

    public function action($action): Query
    {
        $this->invalidate_sql();
        $this->action = strtoupper($action) ?: 'SELECT';

        return $this;
    }

    public function export(): string
    {
        if ($this->sql === '') {
            $this->compile();
        }

        return $this->sql;
    }

    /**
     * 'field'
     * [table2 => 'field']
     */
    public function orderby($field, $order = 'ASC', $table = ''): Query
    {
        $this->invalidate_sql();

        if (!empty($field)) {
            if (is_array($field)) {
                $table = key($field);
                $field = $field[$table];
            }

            if (!is_scalar($field)) {
                return $this;
            }

            $field = trim((string)$field);

            if ($field === '') {
                return $this;
            }

            $this->orderby[] = [$table => $field . ' ' . $this->parse_order($order)];
        }

        return $this;
    }

    private function parse_order(string $order): string
    {
        if (preg_match("#^\s*(asc|desc)\s*$#i", $order)) {
            return strtoupper($order);
        }

        return '';
    }

    private function qualify_field_name(string $field, string $table = ''): string
    {
        if ($field === '' || preg_match('#[.\s()]#', $field)) {
            return $field;
        }

        if ($this->use_reference && $table) {
            $prefix = $this->get_table_alias($table);

            if ($prefix) {
                return "$prefix.$field";
            }
        }

        return $field;
    }

    public function latest($field = 'id', $table = ''): Query
    {
        return $this->orderby($field, 'DESC', $table);
    }

    public function oldest($field = 'id', $table = ''): Query
    {
        return $this->orderby($field, 'ASC', $table);
    }

    public function limit($limit): Query
    {
        $this->invalidate_sql();
        if (is_numeric($limit)) {
            $this->limit = absint($limit);
        }

        return $this;
    }

    public function offset($offset): Query
    {
        $this->invalidate_sql();
        if (is_numeric($offset)) {
            $this->offset = absint($offset);
        }

        return $this;
    }

    /**
     * [table => condition],
     * condition
     */
    public function having($condition): Query
    {
        $this->invalidate_sql();
        if (!empty($condition)) {
            $this->having[] = is_array($condition) ? $condition : [$condition];
        }

        return $this;
    }

    /**
     * [table => field]
     * [field1, field2]
     */
    public function groupby($groupby): Query
    {
        $this->invalidate_sql();
        if (empty($groupby)) {
            return $this;
        }

        if (!is_array($groupby)) {
            $groupby = [$groupby];
        }

        $groupby = array_filter($groupby, static function ($field) {
            return is_scalar($field) && trim((string)$field) !== '';
        });

        if (empty($groupby)) {
            return $this;
        }

        $this->groupby[] = $groupby;

        return $this;
    }

    public function join_sql(string $base_table, string $join_sql): Query
    {
        $this->invalidate_sql();
        $this->joins[$base_table] = $join_sql;
        return $this;
    }

    /**
     * join( tb1, tb2, [id => user_id]... )
     * join( tb1, join sql, []... )
     */
    public function join(string $base_table, string $joining_table, array $on, $type = 'INNER JOIN'): Query
    {
        $this->invalidate_sql();

        if ($base_table === '' || $joining_table === '' || empty($on)) {
            return $this;
        }

        $join_alias = '';
        if ($this->use_reference) {
            $base_reference = $this->get_table_alias($base_table) ?: $base_table;
            $join_alias = $this->get_table_alias($joining_table, false, true);
            $join_reference = $join_alias ?: $joining_table;
        }
        else {
            $base_reference = strpbrk($base_table, " \t\r\n") === false ? $base_table : self::table_qualifier($base_table);
            $join_reference = strpbrk($joining_table, " \t\r\n") === false ? $joining_table : self::table_qualifier($joining_table);
        }

        $conditions = '';
        foreach ($on as $base_column => $join_column) {
            if (!is_string($base_column) || !is_string($join_column) || $base_column === '' || $join_column === '') {
                continue;
            }
            $left = str_contains($base_column, '.') ? $base_column : "$base_reference.$base_column";
            $right = str_contains($join_column, '.') ? $join_column : "$join_reference.$join_column";
            $conditions .= " AND $left = $right";
        }

        if ($conditions === '') {
            return $this;
        }

        if ($join_alias !== '') {
            $joining_table .= " AS $join_alias";
        }

        $join_statement = " $type $joining_table ON " . substr($conditions, 5);
        $this->joins[$base_table] = trim(($this->joins[$base_table] ?? '') . $join_statement, ' ');

        return $this;
    }

    private static function table_qualifier(string $table): string
    {
        $table = trim($table);
        if (preg_match('/\S\s+(?:AS\s+)?(`(?:[^`]|``)+`|[a-z_][\w$]*)$/iD', $table, $parts)) {
            return $parts[1];
        }

        return $table;
    }

    public function debug(): Query
    {
        $this->debug = true;
        return $this;
    }

    public function delete($conditions = [], $table = '', $relation = 'AND'): Query
    {
        return $this->action('DELETE')->tables($table)->where($conditions, $relation, $table);
    }

    public function where_compare(string $key, $value, string $compare = '=', string $table = ''): Query
    {
        return $this->where([
            [
                'key' => $key,
                'value' => $value,
                'compare' => $compare,
            ]
        ], 'AND', $table);
    }

    public function where_like(string $key, $value, string $table = ''): Query
    {
        return $this->where_compare($key, $value, 'LIKE', $table);
    }

    public function where_not_like(string $key, $value, string $table = ''): Query
    {
        return $this->where_compare($key, $value, 'NOT LIKE', $table);
    }

    public function where_in(string $key, array $value, string $table = ''): Query
    {
        return $this->where_compare($key, $value, 'IN', $table);
    }

    public function where_not_in(string $key, array $value, string $table = ''): Query
    {
        if (empty($value)) {
            return $this;
        }

        return $this->where_compare($key, $value, 'NOT IN', $table);
    }

    public function where_between(string $key, array $value, string $table = ''): Query
    {
        if (count($value) < 2) {
            return $this;
        }

        return $this->where_compare($key, $value, 'BETWEEN', $table);
    }

    public function where_not_between(string $key, array $value, string $table = ''): Query
    {
        if (count($value) < 2) {
            return $this;
        }

        return $this->where_compare($key, $value, 'NOT BETWEEN', $table);
    }

    public function where_null(string $key, string $table = ''): Query
    {
        return $this->where($this->qualify_field_name($key, $table) . ' IS NULL');
    }

    public function where_not_null(string $key, string $table = ''): Query
    {
        return $this->where($this->qualify_field_name($key, $table) . ' IS NOT NULL');
    }

    /**
     * $where = ['table1' => 'constraints', 'table2' => ['key' => '', 'value' => '', 'compare' => '']]
     * $where = ''
     * $where = [key => value] only if not using reference
     */
    public function where($wheres, $relation = 'AND', $table = '', $unquoted = false): Query
    {
        return $this->add_where($wheres, $relation, $table, $unquoted, false);
    }

    private function add_where($wheres, $relation, $table, $unquoted, bool $raw_group): Query
    {
        $this->invalidate_sql();
        if (empty($wheres)) {
            return $this;
        }

        if (is_array($wheres)) {
            $prefix = $this->use_reference ? $this->get_table_alias($table) : '';
            $fields = $this->build_fields($wheres, true, $prefix, $unquoted);
            $clause = self::join_clauses($fields, ' ' . strtoupper($relation) . ' ');

            if ($clause['sql'] === '') {
                return $this;
            }

            $clause['sql'] = '(' . $clause['sql'] . ')';
            $clause['raw'] = $raw_group;
        }
        else {
            $clause = self::new_clause("($wheres)", [], true);
        }

        $this->where[] = $clause;
        return $this;
    }

    /**
     * works only over last where set
     */
    public function placeholders($placeholders): Query
    {
        global $wpdb;

        $this->invalidate_sql();

        $lastIndex = count($this->where) - 1;

        if ($lastIndex < 0) {
            return $this;
        }

        $clause = $this->where[$lastIndex];

        if (!$clause['raw'] || $clause['bindings']) {
            return $this;
        }

        $sql = $wpdb->prepare($clause['sql'], $placeholders);
        $this->where[$lastIndex] = self::new_clause($sql ?: '0=1');

        return $this;
    }

    public function recompile(): Query
    {
        if (!$this->raw_sql) {
            $this->invalidate_sql();
        }
        return $this;
    }

    private function has_column(string $column): bool
    {
        foreach ($this->columns as $item) {
            if ($item['name'] === $column) {
                return true;
            }
        }

        return false;
    }

    private static function build_insert_value_clause($value, bool $quoted = true): array
    {
        $value = maybe_serialize($value);

        if (!$quoted) {
            return self::new_clause((string)$value, [], true);
        }

        list($placeholder, $binding) = self::placeholder_for_value($value);

        return self::new_clause($placeholder, [$binding]);
    }

    public function insert_multi(array $columns, array $values = []): Query
    {
        $this->invalidate_sql();
        $this->use_reference = false;
        $this->action('insert');

        if (empty($columns)) {
            return $this;
        }

        $row = [];
        $indexed_values = array_values(array_filter($values, 'is_int', ARRAY_FILTER_USE_KEY));

        foreach (array_values($columns) as $index => $column) {
            $column = trim((string)$column);

            if ($column === '') {
                continue;
            }

            if (!$this->has_column($column)) {
                $this->columns($column, '', true);
            }

            $value = array_key_exists($column, $values) ? $values[$column] : ($indexed_values[$index] ?? '');
            $row[$column] = self::build_insert_value_clause($value);
        }

        if (empty($row)) {
            return $this;
        }

        $this->values[] = $row;

        return $this;
    }

    public function update(array $items, array $wheres): Query
    {
        $this->where($wheres);
        if (!$this->where || !$items) {
            $this->values = [];
            return $this->action('UPDATE');
        }

        return $this->insert($items)->action('UPDATE');
    }

    /**
     * [[key => value]]
     * [key => value]
     */
    public function insert(array $fields, $quoted = true): Query
    {
        $this->invalidate_sql();
        $this->use_reference = false;
        $this->action('insert');

        if (empty($fields)) {
            return $this;
        }

        $last_row = count($this->values) - 1;

        foreach ($fields as $column => $value) {
            $column = trim((string)$column);

            if ($column === '') {
                continue;
            }

            if (!$this->has_column($column)) {
                $this->columns($column, '', true);
            }

            // Fill the next row for this column, independent of the order of the fields.
            $row = $last_row;
            while ($row >= 0 && !isset($this->values[$row][$column])) {
                $row--;
            }
            $this->values[$row + 1][$column] = self::build_insert_value_clause($value, $quoted);
        }

        return $this;
    }

    public function begin_transaction(): Query
    {
        $this->wpdb()->query('START TRANSACTION');
        return $this;
    }

    public function commit(): Query
    {
        $this->wpdb()->query('COMMIT');
        return $this;
    }

    public function rollback(): Query
    {
        $this->wpdb()->query('ROLLBACK');
        return $this;
    }

    public function where_unquoted($wheres, $relation = 'AND', $table = ''): Query
    {
        return $this->add_where($wheres, $relation, $table, true, true);
    }
}

// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
