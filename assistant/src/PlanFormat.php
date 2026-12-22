<?php
namespace Assistant;

/**
 * The short form the model writes, and how it becomes a full plan.
 *
 * "show" is a fixed list such as "sum invoices.total", so with a service that enforces the schema the model cannot
 * even write a combination that makes no sense. QueryBuilder still checks everything again.
 */
final class PlanFormat
{
    private Policy $policy;
    /** @var array<string, string[]> field => values in the database */
    private array $lookups;

    public function __construct(Policy $policy, array $lookups = [])
    {
        $this->policy = $policy;
        $this->lookups = $lookups;
    }

    public function schema(): array
    {
        $object = fn (array $p) => ['type' => 'object', 'properties' => $p, 'required' => array_keys($p), 'additionalProperties' => false];
        return $object([
            'can_answer' => ['type' => 'boolean'],
            'show' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_keys($this->choices())]],
            'filters' => ['type' => 'array', 'items' => $object([
                'field' => ['type' => 'string', 'enum' => $this->policy->fields()],
                'op' => ['type' => 'string', 'enum' => QueryBuilder::OPS],
                'value' => ['type' => 'string'],
            ])],
            'sort' => ['type' => 'string', 'enum' => ['none', 'highest_first', 'lowest_first']],
            'limit' => ['type' => 'integer'],
        ]);
    }

    /** @return array<string, array{show: string, field: string}> */
    private function choices(): array
    {
        $out = [];
        foreach ($this->policy->tables as $table => $t) {
            $out["count $table"] = ['show' => 'count', 'field' => $table . '.' . array_key_first($t['columns'])];
            foreach ($t['columns'] as $column => $c) {
                $field = "$table.$column";
                $out[$field] = ['show' => 'value', 'field' => $field];
                $more = ['number' => ['sum', 'average', 'lowest', 'highest'], 'date' => ['by_day', 'by_month', 'by_year', 'lowest', 'highest']];
                $more['money'] = $more['number'];
                foreach ($more[$c['type']] ?? [] as $show) {
                    $out["$show $field"] = ['show' => $show, 'field' => $field];
                }
            }
        }
        return $out;
    }

    /**
     * Conditions that are plainly in the question, found without the model: "last month", "unpaid", "overdue".
     * The model is told about them, and a plan that leaves one out is refused instead of giving a wrong total.
     *
     * @return array[] each with the word found, the fields it may apply to and a hint for the model
     */
    public function mentioned(string $question): array
    {
        $text = ' ' . $this->plain($question) . ' ';
        $words = [];
        $dates = [];
        foreach ($this->policy->fields() as $name) {
            $field = $this->policy->field($name);
            foreach ($field['values'] ?? [] as $value) {
                $words[strtolower($value)] = ['fields' => [$name], 'hint' => "$name is $value"];
            }
            foreach ($field['words'] ?? [] as $word) {
                $words[$word] = ['fields' => [$name], 'hint' => "$name is yes"];
            }
            if ($field['type'] === 'date') {
                $dates[] = $name;
            }
        }
        foreach ($this->lookups as $name => $values) {
            foreach ($values as $value) {
                $word = $this->plain($value);
                if (mb_strlen($word) > 2 && !isset($words[$word])) {
                    $words[$word] = ['fields' => [$name], 'hint' => "$name contains $value"];
                }
            }
        }
        foreach (QueryBuilder::PERIODS as $period) {
            $words[str_replace('_', ' ', $period)] = ['fields' => $dates, 'hint' => "a date field during $period"];
        }
        // Longest first, so "part paid" is not also read as "paid".
        uksort($words, fn ($a, $b) => strlen($b) <=> strlen($a));
        $found = [];
        foreach ($words as $word => $rule) {
            if (strpos($text, " $word ") !== false) {
                $found[] = $rule + ['word' => $word];
                $text = str_replace(" $word ", ' | ', $text);
            }
        }
        return $found;
    }

    /** Groupings plainly in the question, such as "by month" or "per customer". @return array[] */
    public function groupings(string $question): array
    {
        $rules = [];
        foreach ($this->policy->tables as $table => $t) {
            foreach ($t['columns'] as $column => $c) {
                if ($c['type'] === 'date') {
                    foreach (['day' => 'daily', 'month' => 'monthly', 'year' => 'yearly'] as $unit => $adverb) {
                        $rules[$unit][] = "by_$unit $table.$column";
                        $rules[$adverb][] = "by_$unit $table.$column";
                    }
                } elseif ($c['type'] === 'text') {
                    $rules[!empty($c['label']) ? $t['one'] : str_replace('_', ' ', $column)][] = "$table.$column";
                    if (empty($c['label'])) {
                        $rules[$t['one'] . ' ' . str_replace('_', ' ', $column)][] = "$table.$column";
                    }
                }
            }
        }
        // Longest first, so "by product category" is not also read as "by product".
        uksort($rules, fn ($a, $b) => strlen($b) <=> strlen($a));
        $found = [];
        foreach ($rules as $word => $show) {
            $before = in_array($word, ['daily', 'monthly', 'yearly'], true) ? '' : '(?:by|per|each|every) ';
            $question = preg_replace('/\b' . $before . preg_quote($word, '/') . '\b/i', '|', $question, -1, $count);
            if ($count) {
                $found[] = ['word' => $word, 'show' => $show, 'hint' => strpos($show[0], ' ') ? strtok($show[0], ' ') . ' of a date field' : implode(' or ', $show)];
            }
        }
        return $found;
    }

    private function plain(string $text): string
    {
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text)));
    }

    /** Refuses requests that can never be answered, without asking the model. */
    public function screen(string $question): void
    {
        $text = ' ' . $this->plain($question) . ' ';
        if (preg_match('/^ (?:please |can you |could you |i want to )*(?:delete|remove|erase|drop|clear|change|update|edit|set|add|insert|create|mark|cancel|rename|increase|reduce|raise) /', $text)) {
            throw new PlanError("I can only read data. I can't add, change or delete anything.");
        }
        foreach ($this->policy->offLimits as $word) {
            if (strpos($text, " $word ") !== false) {
                throw new PlanError("I'm not allowed to read that ($word).");
            }
        }
    }

    private function checkMentioned(string $question, array $filters): void
    {
        foreach ($this->mentioned($question) as $m) {
            foreach ($filters as $f) {
                // A product called "Paint Roller" covers the word "paint" too.
                if (in_array($f['field'], $m['fields'], true) || strpos($this->plain((string) $f['value']), $m['word']) !== false) {
                    continue 2;
                }
            }
            throw new PlanError("I missed part of the question: \"{$m['word']}\".");
        }
    }

    public function expand(array $short, string $question): array
    {
        $choices = $this->choices();
        $select = [];
        foreach (is_array($short['show'] ?? null) ? $short['show'] : [] as $item) {
            if (!is_string($item) || !isset($choices[$item])) {
                throw new PlanError('That question needs a field I am not allowed to read.');
            }
            $select[$item] = $choices[$item];
        }
        $filters = is_array($short['filters'] ?? null) ? $short['filters'] : [];
        foreach ($filters as $f) {
            $field = $this->policy->field(is_array($f) ? ($f['field'] ?? null) : null);
            $value = is_scalar($f['value'] ?? null) ? trim((string) $f['value']) : '';
            // A name that is not in the question was made up by the model.
            if ($field['type'] === 'text' && !isset($field['values']) && ($value === '' || mb_stripos($question, $value) === false)) {
                throw new PlanError("I misread the question: it does not mention \"$value\".");
            }
        }
        $this->checkMentioned($question, $filters);
        foreach ($this->groupings($question) as $g) {
            if (!array_intersect($g['show'], array_keys($select))) {
                throw new PlanError("I missed part of the question: \"{$g['word']}\".");
            }
        }
        $sort = $short['sort'] ?? 'none';
        return ['select' => array_values($select), 'filters' => $filters, 'sort_by' => $sort === 'none' ? 0 : count($select), 'sort_direction' => $sort, 'limit' => $short['limit'] ?? 0];
    }
}
