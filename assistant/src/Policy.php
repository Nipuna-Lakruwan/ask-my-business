<?php
namespace Assistant;

final class Policy
{
    public string $currency;
    public int $maxRows;
    public int $timeoutMs;
    /** @var string[] */
    public array $offLimits;
    /** @var array<string, array> */
    public array $tables;

    public function __construct(array $config)
    {
        $this->currency = $config['currency'] ?? '';
        $this->maxRows = $config['max_rows'] ?? 100;
        $this->timeoutMs = $config['timeout_ms'] ?? 3000;
        $this->offLimits = $config['off_limits'] ?? [];
        $this->tables = $config['tables'];
        foreach ($this->tables as $table => $t) {
            foreach (array_merge([$table], array_keys($t['columns']), array_keys($t['parents'] ?? []), array_keys($t['always'] ?? [])) as $name) {
                if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name)) {
                    throw new \InvalidArgumentException("Bad name in policy: $name");
                }
            }
            foreach ($t['parents'] ?? [] as $parent) {
                if (!isset($this->tables[$parent])) {
                    throw new \InvalidArgumentException("$table points to $parent, which is not in the policy");
                }
            }
        }
    }

    /** @return string[] every field the model may use, as table.column */
    public function fields(): array
    {
        $out = [];
        foreach ($this->tables as $table => $t) {
            foreach ($t['columns'] as $column => $_) {
                $out[] = "$table.$column";
            }
        }
        return $out;
    }

    /** @return array the column's settings, plus its table and name */
    public function field($name): array
    {
        $parts = is_string($name) ? explode('.', $name) : [];
        if (count($parts) !== 2 || !isset($this->tables[$parts[0]]['columns'][$parts[1]])) {
            throw new PlanError('That question needs a field I am not allowed to read.');
        }
        return $this->tables[$parts[0]]['columns'][$parts[1]] + ['table' => $parts[0], 'column' => $parts[1]];
    }

    /** @return array<string, string[]> the real columns each table needs, used to grant database access */
    public function realColumns(): array
    {
        $out = [];
        foreach ($this->tables as $table => $t) {
            $cols = array_merge(['id'], array_keys($t['parents'] ?? []), array_keys($t['always'] ?? []));
            foreach ($t['columns'] as $column => $c) {
                $cols = array_merge($cols, $c['uses'] ?? [$column]);
            }
            $out[$table] = array_values(array_unique($cols));
        }
        return $out;
    }

    /** @return array<string, array> child-to-parent joins needed to reach each table, keyed by table */
    public function pathsFrom(string $base): array
    {
        $paths = [$base => []];
        $queue = [$base];
        while ($queue) {
            $table = array_shift($queue);
            foreach ($this->tables[$table]['parents'] ?? [] as $key => $parent) {
                if (!isset($paths[$parent])) {
                    $paths[$parent] = array_merge($paths[$table], [[$table, $key, $parent]]);
                    $queue[] = $parent;
                }
            }
        }
        return $paths;
    }

    public function describe(): string
    {
        $lines = [];
        foreach ($this->tables as $table => $t) {
            $lines[] = "$table: {$t['about']}";
            foreach ($t['columns'] as $column => $c) {
                $lines[] = "- $table.$column ({$c['type']}): {$c['about']}" . (isset($c['values']) ? '. One of: ' . implode(', ', $c['values']) : '');
            }
        }
        return implode("\n", $lines);
    }
}
