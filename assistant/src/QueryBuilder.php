<?php
namespace Assistant;

/**
 * Turns a plan into SQL.
 *
 * The plan is treated as hostile. Names must match the policy exactly, values only ever travel as bound parameters,
 * and no text from the plan is copied into the SQL.
 */
final class QueryBuilder
{
    public const SHOW = ['value', 'count', 'count_different', 'sum', 'average', 'lowest', 'highest', 'by_day', 'by_month', 'by_year'];
    public const OPS = ['is', 'is_not', 'contains', 'more_than', 'at_least', 'less_than', 'at_most', 'during'];
    public const PERIODS = ['today', 'yesterday', 'this_week', 'last_week', 'this_month', 'last_month', 'this_year', 'last_year', 'last_7_days', 'last_30_days', 'last_90_days'];
    private const COMPARE = ['is' => '=', 'is_not' => '<>', 'more_than' => '>', 'at_least' => '>=', 'less_than' => '<', 'at_most' => '<='];
    private const TOTALS = ['count', 'count_different', 'sum', 'average', 'lowest', 'highest'];

    private Policy $policy;
    private \DateTimeImmutable $today;

    public function __construct(Policy $policy, ?\DateTimeImmutable $today = null)
    {
        $this->policy = $policy;
        $this->today = ($today ?? new \DateTimeImmutable('today'))->setTime(0, 0);
    }

    /** @return array{sql: string, params: array, columns: array, summary: string} */
    public function build(array $plan): array
    {
        $select = $this->listOf($plan, 'select', 1, 6);
        $filters = $this->listOf($plan, 'filters', 0, 8);

        $used = [];
        foreach ($select as $i => $s) {
            $select[$i]['field'] = $this->policy->field($s['field'] ?? null);
            if (!in_array($s['show'] ?? null, self::SHOW, true)) {
                throw new PlanError('I could not work out what to show.');
            }
            $used[$select[$i]['field']['table']] = true;
        }
        foreach ($filters as $i => $f) {
            $filters[$i]['field'] = $this->policy->field($f['field'] ?? null);
            if (!in_array($f['op'] ?? null, self::OPS, true) || !is_scalar($f['value'] ?? null)) {
                throw new PlanError('I could not work out one of the conditions.');
            }
            $used[$filters[$i]['field']['table']] = true;
        }

        [$base, $paths] = $this->chooseBase(array_keys($used));

        $columns = $selectSql = $groupBy = $words = [];
        $hasTotals = false;
        foreach ($select as $i => $s) {
            [$sql, $type, $label] = $this->selectItem($s['show'], $s['field'], $base);
            $columns[] = ['label' => $label, 'type' => $type];
            $selectSql[] = "$sql AS c$i";
            $words[] = $label;
            if (in_array($s['show'], self::TOTALS, true)) {
                $hasTotals = true;
            } else {
                $groupBy[] = $sql;
                if (!empty($s['field']['label']) && $s['show'] === 'value') {
                    $groupBy[] = "{$s['field']['table']}.id";
                }
            }
        }

        $where = $params = $conditions = [];
        foreach ($filters as $f) {
            [$sql, $values, $text] = $this->condition($f['field'], $f['op'], trim((string) $f['value']));
            $where[] = $sql;
            array_push($params, ...$values);
            $conditions[] = $text;
        }

        $joins = [];
        foreach (array_keys($used) as $table) {
            foreach ($paths[$table] as [$child, $key, $parent]) {
                $joins[$parent] = "LEFT JOIN $parent ON $parent.id = $child.$key";
            }
        }
        // Past sales of a discontinued product are still sales, so these apply only when the table is the subject.
        foreach ($this->policy->tables[$base]['always'] ?? [] as $column => $value) {
            $where[] = "$base.$column = ?";
            $params[] = $value;
            $conditions[] = str_replace('_', ' ', $column) . ' is ' . ($value === 0 ? 'no' : ($value === 1 ? 'yes' : $value));
        }

        [$orderSql, $orderText] = $this->order($plan, $columns, $select);
        $limit = $plan['limit'] ?? 0;
        $limit = is_int($limit) && $limit > 0 ? min($limit, $this->policy->maxRows) : $this->policy->maxRows;

        $sql = 'SELECT ' . implode(', ', $selectSql) . "\nFROM $base"
            . ($joins ? "\n" . implode("\n", $joins) : '')
            . ($where ? "\nWHERE " . implode(' AND ', $where) : '')
            . ($hasTotals && $groupBy ? "\nGROUP BY " . implode(', ', array_unique($groupBy)) : '')
            . $orderSql
            . "\nLIMIT $limit";

        $summary = ucfirst(implode(', ', $words))
            . ($conditions ? ', where ' . implode(' and ', $conditions) : '')
            . $orderText
            . ($limit < $this->policy->maxRows ? ", first $limit" : '')
            . '.';
        return ['sql' => $sql, 'params' => $params, 'columns' => $columns, 'summary' => $summary];
    }

    private function listOf(array $plan, string $key, int $min, int $max): array
    {
        $list = $plan[$key] ?? [];
        if (!is_array($list) || count($list) < $min || count($list) > $max) {
            throw new PlanError('That question is too vague or too complicated for me.');
        }
        foreach ($list as $item) {
            if (!is_array($item)) {
                throw new PlanError('I could not understand that question.');
            }
        }
        return array_values($list);
    }

    /**
     * Finds the table to start from. Joins only go from a row to the one row it belongs to, so a join can never
     * repeat rows and inflate a total.
     */
    private function chooseBase(array $used): array
    {
        $best = null;
        foreach (array_unique(array_merge($used, array_keys($this->policy->tables))) as $table) {
            $paths = $this->policy->pathsFrom($table);
            if (array_diff($used, array_keys($paths))) {
                continue;
            }
            $cost = in_array($table, $used, true) ? 0 : 1;
            if ($best === null || $cost < $best[2]) {
                $best = [$table, $paths, $cost];
            }
        }
        if ($best === null) {
            throw new PlanError('I cannot link those things together.');
        }
        return $best;
    }

    private function column(array $f): string
    {
        return isset($f['expr']) ? '(' . str_replace('{t}', $f['table'], $f['expr']) . ')' : "{$f['table']}.{$f['column']}";
    }

    private function name(array $f): string
    {
        $one = $this->policy->tables[$f['table']]['one'];
        $column = str_replace('_', ' ', $f['column']);
        return strpos($column, $one) === 0 ? $column : "$one $column";
    }

    private function selectItem(string $show, array $f, string $base): array
    {
        $col = $this->column($f);
        $name = $this->name($f);
        $numeric = in_array($f['type'], ['number', 'money'], true);
        switch ($show) {
            case 'value':
                return [$col, $f['type'], $name];
            case 'count':
                return ["COUNT(DISTINCT {$f['table']}.id)", 'number', 'number of ' . $this->policy->tables[$f['table']]['one'] . 's'];
            case 'count_different':
                return ["COUNT(DISTINCT $col)", 'number', "number of different $name"];
            case 'sum':
            case 'average':
                if (!$numeric) {
                    throw new PlanError("I can't add up $name.");
                }
                if ($f['table'] !== $base) {
                    throw new PlanError("Adding up $name here would count the same amount more than once." . (isset($this->policy->tables[$base]['columns']['line_total']) ? " Use $base.line_total or $base.quantity instead." : ''));
                }
                return $show === 'sum' ? ["SUM($col)", $f['type'], "total $name"] : ["AVG($col)", $f['type'] === 'money' ? 'money' : 'decimal', "average $name"];
            case 'lowest':
            case 'highest':
                if (!$numeric && $f['type'] !== 'date') {
                    throw new PlanError("I can't rank $name.");
                }
                $words = $f['type'] === 'date' ? ['lowest' => 'earliest', 'highest' => 'latest'] : ['lowest' => 'lowest', 'highest' => 'highest'];
                return [($show === 'lowest' ? 'MIN' : 'MAX') . "($col)", $f['type'], "{$words[$show]} $name"];
        }
        if ($f['type'] !== 'date') {
            throw new PlanError("I can't group $name by date.");
        }
        $formats = ['by_day' => ['%Y-%m-%d', 'day'], 'by_month' => ['%Y-%m', 'month'], 'by_year' => ['%Y', 'year']];
        [$format, $unit] = $formats[$show];
        return ["DATE_FORMAT($col, '$format')", 'text', "$unit of $name"];
    }

    private function condition(array $f, string $op, string $value): array
    {
        $col = $this->column($f);
        $name = $this->name($f);
        if ($value === '' || mb_strlen($value) > 100) {
            throw new PlanError("I need a clearer value for $name.");
        }
        if ($f['type'] === 'yesno') {
            $yes = in_array(strtolower($value), ['yes', 'true', '1'], true);
            if ((!$yes && !in_array(strtolower($value), ['no', 'false', '0'], true)) || !in_array($op, ['is', 'is_not'], true)) {
                throw new PlanError("$name can only be yes or no.");
            }
            $yes = $op === 'is' ? $yes : !$yes;
            return [$yes ? $col : "NOT $col", [], "$name is " . ($yes ? 'yes' : 'no')];
        }
        if ($f['type'] === 'date') {
            return $this->dateCondition($col, $name, $op, $value);
        }
        if ($op === 'during') {
            throw new PlanError("$name is not a date.");
        }
        $words = str_replace('_', ' ', $op);
        if ($f['type'] === 'text') {
            if (isset($f['values'])) {
                $match = array_values(array_filter($f['values'], fn ($v) => strcasecmp($v, $value) === 0));
                if (!$match || !in_array($op, ['is', 'is_not', 'contains'], true)) {
                    throw new PlanError("$name must be one of: " . implode(', ', $f['values']) . '.');
                }
                return [$op === 'is_not' ? "$col <> ?" : "$col = ?", [$match[0]], "$name is " . ($op === 'is_not' ? 'not ' : '') . $match[0]];
            }
            if ($op === 'contains') {
                return ["$col LIKE ? ESCAPE '!'", ['%' . strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%'], "$name contains \"$value\""];
            }
            if ($op !== 'is' && $op !== 'is_not') {
                throw new PlanError("I can't compare $name like a number.");
            }
            return ["$col " . self::COMPARE[$op] . ' ?', [$value], "$name $words \"$value\""];
        }
        $number = str_replace([',', ' '], '', $value);
        if (!isset(self::COMPARE[$op]) || !preg_match('/^-?\d{1,12}(\.\d{1,4})?$/D', $number)) {
            throw new PlanError("I need a number for $name.");
        }
        return ["$col " . self::COMPARE[$op] . ' ?', [$number], "$name $words $number"];
    }

    private function dateCondition(string $col, string $name, string $op, string $value): array
    {
        [$from, $to] = $this->period($value);
        $a = $from->format('Y-m-d');
        $b = $to->format('Y-m-d');
        $last = $to->modify('-1 day')->format('Y-m-d');
        $range = $a === $last ? $a : "$a to $last";
        switch ($op) {
            case 'is':
            case 'contains':
            case 'during':
                return ["($col >= ? AND $col < ?)", [$a, $b], "$name is $range"];
            case 'is_not':
                return ["($col < ? OR $col >= ?)", [$a, $b], "$name is not $range"];
            case 'more_than':
                return ["$col >= ?", [$b], "$name is after $last"];
            case 'at_least':
                return ["$col >= ?", [$a], "$name is $a or later"];
            case 'less_than':
                return ["$col < ?", [$a], "$name is before $a"];
        }
        return ["$col < ?", [$b], "$name is $last or earlier"];
    }

    /** @return \DateTimeImmutable[] first day, and the day after the last one */
    private function period(string $value): array
    {
        $t = $this->today;
        $monday = $t->modify('-' . ((int) $t->format('N') - 1) . ' days');
        $month = $t->modify('first day of this month');
        $year = $t->setDate((int) $t->format('Y'), 1, 1);
        switch (strtolower(str_replace(' ', '_', $value))) {
            case 'today': return [$t, $t->modify('+1 day')];
            case 'yesterday': return [$t->modify('-1 day'), $t];
            case 'this_week': return [$monday, $monday->modify('+7 days')];
            case 'last_week': return [$monday->modify('-7 days'), $monday];
            case 'this_month': return [$month, $month->modify('+1 month')];
            case 'last_month': return [$month->modify('-1 month'), $month];
            case 'this_year': return [$year, $year->modify('+1 year')];
            case 'last_year': return [$year->modify('-1 year'), $year];
            case 'last_7_days': return [$t->modify('-6 days'), $t->modify('+1 day')];
            case 'last_30_days': return [$t->modify('-29 days'), $t->modify('+1 day')];
            case 'last_90_days': return [$t->modify('-89 days'), $t->modify('+1 day')];
        }
        if (preg_match('/^(\d{4})(?:-(\d{2}))?(?:-(\d{2}))?$/D', $value, $m) && checkdate((int) ($m[2] ?? 1), (int) ($m[3] ?? 1), (int) $m[1])) {
            $from = $t->setDate((int) $m[1], (int) ($m[2] ?? 1), (int) ($m[3] ?? 1));
            return [$from, $from->modify(isset($m[3]) ? '+1 day' : (isset($m[2]) ? '+1 month' : '+1 year'))];
        }
        throw new PlanError("I don't understand the date \"$value\".");
    }

    private function order(array $plan, array $columns, array $select): array
    {
        $by = $plan['sort_by'] ?? 0;
        if (!is_int($by) || $by < 1 || $by > count($columns)) {
            foreach ($select as $i => $s) {
                if (strpos($s['show'], 'by_') === 0) {
                    return ["\nORDER BY c$i ASC", ''];
                }
            }
            return ['', ''];
        }
        $down = ($plan['sort_direction'] ?? '') === 'highest_first';
        return ["\nORDER BY c" . ($by - 1) . ($down ? ' DESC' : ' ASC'), ', sorted by ' . $columns[$by - 1]['label'] . ($down ? ' from the highest' : ' from the lowest')];
    }
}
