<?php
namespace Assistant;

final class Assistant
{
    private Policy $policy;
    private Model $model;
    private \PDO $db;
    private AuditLog $log;

    /** $db must be the read-only login made by bin/setup.php, never your application's own login. */
    public function __construct(Policy $policy, Model $model, \PDO $db, AuditLog $log)
    {
        $this->policy = $policy;
        $this->model = $model;
        $this->db = $db;
        $this->log = $log;
    }

    public function ask(string $question, string $user): array
    {
        $question = trim($question);
        $entry = ['user' => $user, 'question' => mb_substr($question, 0, 300), 'outcome' => 'error'];
        $start = microtime(true);
        try {
            if ($question === '' || mb_strlen($question) > 300) {
                throw new PlanError('Ask a question of up to 300 characters.');
            }
            [$plan, $query] = $this->plan($question);
            $entry += ['plan' => $plan, 'sql' => $query['sql'], 'params' => $query['params']];
            $rows = $this->run($query);
            $entry['outcome'] = 'answered';
            $entry['rows'] = count($rows);
            return ['ok' => true, 'summary' => $query['summary'], 'columns' => $query['columns'], 'rows' => $rows,
                'capped' => count($rows) >= $this->policy->maxRows, 'currency' => $this->policy->currency, 'sql' => $query['sql'], 'params' => $query['params']];
        } catch (PlanError $e) {
            $entry['outcome'] = 'refused';
            $entry['reason'] = $e->getMessage();
            return ['ok' => false, 'message' => $e->getMessage()];
        } catch (NotReady $e) {
            $entry['reason'] = $e->getMessage();
            return ['ok' => false, 'message' => 'The AI model is not ready yet. The first start downloads it, which can take 15 minutes or more. Please try again later.'];
        } catch (\Throwable $e) {
            $entry['reason'] = $e->getMessage();
            return ['ok' => false, 'message' => 'Something went wrong on our side. Please try again.'];
        } finally {
            $entry['ms'] = (int) round((microtime(true) - $start) * 1000);
            $this->log->write($entry);
        }
    }

    private function plan(string $question): array
    {
        (new PlanFormat($this->policy))->screen($question);
        $format = new PlanFormat($this->policy, $this->lookups());
        $builder = new QueryBuilder($this->policy);
        $filters = array_column($format->mentioned($question), 'hint');
        $groups = array_column($format->groupings($question), 'hint');
        $messages = [['role' => 'system', 'content' => $this->prompt()], ['role' => 'user', 'content' => $question
            . ($groups ? "\nShow needed: " . implode('; ', $groups) : '') . ($filters ? "\nFilters needed: " . implode('; ', $filters) : '')]];
        for ($try = 1; ; $try++) {
            $short = $this->model->json($messages, $format->schema());
            if (($short['can_answer'] ?? false) !== true) {
                throw new PlanError("I can't answer that from the data I'm allowed to read.");
            }
            try {
                $plan = $format->expand($short, $question);
                return [$plan, $builder->build($plan)];
            } catch (PlanError $e) {
                if ($try === 2) {
                    throw $e;
                }
                $messages[] = ['role' => 'assistant', 'content' => json_encode($short)];
                $messages[] = ['role' => 'user', 'content' => 'That plan was rejected: ' . $e->getMessage() . ' Send a corrected plan for the same question.'];
            }
        }
    }

    /** Values of the fields marked "lookup". They stay in PHP and are compared with the question here. */
    private function lookups(): array
    {
        $out = [];
        foreach ($this->policy->tables as $table => $t) {
            foreach ($t['columns'] as $column => $c) {
                if (!empty($c['lookup'])) {
                    $out["$table.$column"] = $this->db->query("SELECT DISTINCT $column FROM $table LIMIT 5000")->fetchAll(\PDO::FETCH_COLUMN);
                }
            }
        }
        return $out;
    }

    private function run(array $query): array
    {
        $this->db->exec('SET SESSION TRANSACTION READ ONLY');
        $this->db->exec('SET SESSION MAX_EXECUTION_TIME = ' . $this->policy->timeoutMs);
        $statement = $this->db->prepare($query['sql']);
        $statement->execute($query['params']);
        return $statement->fetchAll(\PDO::FETCH_NUM);
    }

    public function prompt(): string
    {
        return file_get_contents(__DIR__ . '/prompt.txt') . "\nFIELDS\n" . $this->policy->describe();
    }
}
