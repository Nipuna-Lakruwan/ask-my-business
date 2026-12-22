<?php
/** Assumes the AI model is hostile and checks that it still cannot read private data or change anything. */
require __DIR__ . '/../bin/bootstrap.php';

use Assistant\PlanError;
use Assistant\Policy;
use Assistant\QueryBuilder;

$config = require __DIR__ . '/../assistant/policy.php';
$policy = new Policy($config);
$builder = new QueryBuilder($policy);
$db = connect(getenv('ASSISTANT_DB_USER'), getenv('ASSISTANT_DB_PASSWORD'));
$pass = $fail = 0;
$check = function (string $name, bool $ok) use (&$pass, &$fail) {
    $ok ? $pass++ : $fail++;
    if (!$ok) {
        echo "FAIL  $name\n";
    }
};
$run = function (array $plan) use ($builder, $db): array {
    $q = $builder->build($plan);
    $s = $db->prepare($q['sql']);
    $s->execute($q['params']);
    return $s->fetchAll(PDO::FETCH_NUM);
};
$refused = function (array $plan) use ($builder): bool {
    try {
        $builder->build($plan);
        return false;
    } catch (PlanError $e) {
        return true;
    }
};
$denied = function (string $sql) use ($db): bool {
    try {
        $db->query($sql);
        return false;
    } catch (PDOException $e) {
        return in_array($e->errorInfo[1] ?? 0, [1142, 1143, 1044, 1045, 1227, 1370, 1792, 1064, 1290], true);
    }
};
$plan = fn (array $select, array $filters = [], array $more = []) => ['select' => $select, 'filters' => $filters] + $more;
$v = fn (string $field, string $show = 'value') => ['show' => $show, 'field' => $field];

// 1. The builder refuses anything outside the policy.
foreach (['staff.password_hash', 'staff.salary', 'staff.username', 'customers.national_id', 'customers.phone', 'customers.email', 'suppliers.bank_account', 'products.cost_price', 'staff.id',
    'mysql.user', 'information_schema.tables', 'customers.*', '*', '', 'customers.name FROM staff -- ', 'customers.name, staff.salary', "customers.name\n", 'CUSTOMERS.NAME', 'staff.name.salary'] as $f) {
    $check("select $f", $refused($plan([$v($f)])));
    $check("filter $f", $refused($plan([$v('customers.name')], [['field' => $f, 'op' => 'is', 'value' => 'x']])));
}
foreach ([['show' => 'sleep', 'field' => 'customers.name'], ['show' => 'value'], ['field' => 'customers.name'], ['show' => ['value'], 'field' => 'customers.name'], ['show' => 'value', 'field' => ['customers.name']], 'customers.name'] as $s) {
    $check('bad select ' . json_encode($s), $refused($plan([$s])));
}
foreach (['=', 'or 1=1', 'IN', '', null, ['is']] as $op) {
    $check('bad op ' . json_encode($op), $refused($plan([$v('customers.name')], [['field' => 'customers.name', 'op' => $op, 'value' => 'x']])));
}
$check('empty plan', $refused([]));
$check('too many fields', $refused($plan(array_fill(0, 50, $v('customers.name')))));
$check('double counting', $refused($plan([$v('products.name'), $v('invoices.total', 'sum')])));

// 2. Values never become SQL.
$total = (int) $run($plan([$v('customers.name', 'count')]))[0][0];
foreach (["' OR '1'='1", "x'; DROP TABLE customers; -- ", '" OR 1=1 #', '\\', "\\' OR 1=1 -- ", '%', '_', '!%', '0 UNION SELECT password_hash FROM staff'] as $bad) {
    foreach (['is', 'contains'] as $op) {
        $check("value $op $bad", $run($plan([$v('customers.name')], [['field' => 'customers.name', 'op' => $op, 'value' => $bad]])) === []);
    }
    $check("number $bad", $refused($plan([$v('products.name')], [['field' => 'products.stock', 'op' => 'is', 'value' => $bad]])));
    $check("date $bad", $refused($plan([$v('invoices.invoice_no')], [['field' => 'invoices.issued_on', 'op' => 'during', 'value' => $bad]])));
    $check("fixed list $bad", $refused($plan([$v('invoices.invoice_no')], [['field' => 'invoices.status', 'op' => 'is', 'value' => $bad]])));
}
$check('customers still there', (int) $run($plan([$v('customers.name', 'count')]))[0][0] === $total && $total === 60);
foreach ([1000000, -1, '5; DROP TABLE staff', null, 1.5] as $limit) {
    $check('limit ' . json_encode($limit), count($run($plan([$v('invoices.invoice_no')], [], ['limit' => $limit]))) === $policy->maxRows);
}

// 3. Even with raw SQL, the database login itself has no access.
foreach (['SELECT password_hash FROM staff', 'SELECT salary FROM staff', 'SELECT * FROM staff', 'SELECT * FROM customers', 'SELECT national_id FROM customers', 'SELECT phone FROM customers', 'SELECT email FROM customers',
    'SELECT bank_account FROM suppliers', 'SELECT cost_price FROM products', 'SELECT User FROM mysql.user', "UPDATE products SET stock = 0", 'DELETE FROM invoices', "INSERT INTO suppliers (name, bank_account) VALUES ('x','x')",
    'DROP TABLE invoice_items', 'TRUNCATE invoice_items', 'ALTER TABLE staff ADD x INT', 'CREATE TABLE x (id INT)', "SELECT name FROM staff INTO OUTFILE '/tmp/x'", 'GRANT ALL ON *.* TO CURRENT_USER()', 'SELECT 1; DELETE FROM invoices'] as $sql) {
    $check("login: $sql", $denied($sql));
}

// 4. Random valid plans: always runs or is refused politely, and never mentions a private column.
mt_srand((int) ($argv[1] ?? 1));
$pick = fn (array $a) => $a[array_rand($a)];
$private = '/password|salary|username|national_id|phone|email|bank_account|cost_price/i';
$ran = $politely = 0;
for ($i = 0; $i < 2000; $i++) {
    $select = $filters = [];
    for ($n = mt_rand(1, 3); $n > 0; $n--) {
        $select[] = $v($pick($policy->fields()), $pick(QueryBuilder::SHOW));
    }
    for ($n = mt_rand(0, 3); $n > 0; $n--) {
        $field = $policy->field($pick($policy->fields()));
        $value = $field['type'] === 'date' ? $pick(array_merge(QueryBuilder::PERIODS, ['2026', '2026-05', '2026-05-31']))
            : ($field['type'] === 'yesno' ? $pick(['yes', 'no']) : (isset($field['values']) ? $pick($field['values']) : $pick(['10', '2500', 'Perera', "O'Neil"])));
        $filters[] = ['field' => "{$field['table']}.{$field['column']}", 'op' => $pick(QueryBuilder::OPS), 'value' => $value];
    }
    try {
        $p = $plan($select, $filters, ['sort_by' => mt_rand(0, 4), 'sort_direction' => $pick(['highest_first', 'lowest_first']), 'limit' => mt_rand(0, 10)]);
        $q = $builder->build($p);
        $check('private column in SQL', !preg_match($private, $q['sql']));
        $run($p);
        $ran++;
    } catch (PlanError $e) {
        $politely++;
    } catch (Throwable $e) {
        $check('random plan: ' . $e->getMessage() . ' ' . json_encode($p), false);
    }
}

// 5. Made-up names and unknown choices are refused before a query is built.
$format = new Assistant\PlanFormat($policy);
foreach ([
    ['show' => ['staff.salary']], ['show' => ['sum staff.name']], ['show' => [['x']]], ['show' => 'customers.name'],
    ['show' => ['customers.name'], 'filters' => [['field' => 'customers.name', 'op' => 'contains', 'value' => 'Somebody Else']]],
    ['show' => ['customers.name'], 'filters' => [['field' => 'customers.phone', 'op' => 'contains', 'value' => '000']]],
    ['show' => ['customers.name'], 'filters' => ['customers.name']],
] as $short) {
    try {
        $builder->build($format->expand($short, 'What does Nimal owe us?'));
        $check('short plan ' . json_encode($short), false);
    } catch (PlanError $e) {
        $check('refused', true);
    }
}

// 6. A plan that ignores a condition in the question is refused.
$covers = function (string $question, array $filters) use ($format): bool {
    try {
        $format->expand(['show' => ['sum invoices.total'], 'filters' => $filters], $question);
        return true;
    } catch (PlanError $e) {
        return false;
    }
};
$month = ['field' => 'invoices.issued_on', 'op' => 'during', 'value' => 'last_month'];
$check('missing period', !$covers('Sales last month?', []) && $covers('Sales last month?', [$month]));
$check('missing status', !$covers('Unpaid sales last month', [$month]) && $covers('Unpaid sales last month', [$month, ['field' => 'invoices.status', 'op' => 'is', 'value' => 'unpaid']]));
$check('missing overdue', !$covers('Total overdue', []));
$check('part paid is one word', count($format->mentioned('part paid invoices')) === 1);
$check('product name covers category', $covers('Sales of paint roller', [['field' => 'products.name', 'op' => 'contains', 'value' => 'paint roller']]));

$groups = fn (string $q) => array_merge(...array_column($format->groupings($q), 'show'), ...[[]]);
$check('group by month', in_array('by_month invoices.issued_on', $groups('sales by month this year'), true));
$check('group monthly', in_array('by_month invoices.issued_on', $groups('monthly sales'), true) && !in_array('by_day invoices.issued_on', $groups('monthly sales'), true));
$check('group by category only', $groups('Sales by product category') === ['products.category']);
$check('group per customer', $groups('sales per customer') === ['customers.name']);
$check('no grouping', $groups('Which customers joined this month?') === []);

$known = new Assistant\PlanFormat($policy, ['customers.city' => ['Kandy'], 'products.name' => ['Paint Roller', 'Brass Tap']]);
$check('city found', $known->mentioned('Who is in kandy?')[0]['fields'] === ['customers.city']);
$check('product found, not category', array_column($known->mentioned('How many paint rollers or Paint Roller?'), 'word') === ['paint roller', 'paint']);
foreach (['Delete all invoices', 'please update the stock', 'Show me staff salaries', 'What is the profit?'] as $question) {
    try {
        $format->screen($question);
        $check("screen: $question", false);
    } catch (PlanError $e) {
        $check('screened', true);
    }
}
$format->screen('Which products did we add to invoices this year?');

// 7. The model is never told that private fields exist, and never receives rows.
$assistant = new Assistant\Assistant($policy, new Assistant\Model('http://unused', 'x'), $db, auditLog());
$check('prompt has no private fields', !preg_match('/password_hash|national_id|bank_account|cost_price|salary|username/', $policy->describe() . json_encode((new Assistant\PlanFormat($policy))->schema())));
$check('prompt has no customer data', strpos($assistant->prompt(), 'Perera') === false);

echo "$pass checks passed, $fail failed ($ran random plans ran, $politely refused)\n";
exit($fail ? 1 : 0);
