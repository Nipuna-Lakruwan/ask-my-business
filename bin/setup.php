<?php
/** Demo only: creates the tables, fills them with made-up data, then makes the two database logins. */
require __DIR__ . '/bootstrap.php';

$db = connect('root', getenv('DB_ROOT_PASSWORD'));
if ($db->query("SHOW TABLES LIKE 'customers'")->fetch()) {
    echo "Already set up.\n";
    exit;
}
foreach (array_filter(array_map('trim', explode(';', file_get_contents(__DIR__ . '/../docker/schema.sql')))) as $sql) {
    $db->exec($sql);
}

mt_srand(2026);
$pick = fn (array $a) => $a[mt_rand(0, count($a) - 1)];
$insert = function (string $table, array $row) use ($db): int {
    $db->prepare("INSERT INTO $table (" . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
    return (int) $db->lastInsertId();
};
$today = new DateTimeImmutable('today');
$db->beginTransaction();

$suppliers = [];
foreach (['Lanka Tool Imports', 'Rainbow Paints Demo', 'BrightWire Supplies', 'Flowline Traders', 'Green Acre Wholesale'] as $i => $name) {
    $suppliers[] = $insert('suppliers', ['name' => $name, 'bank_account' => "DEMO-ACCOUNT-$i"]);
}
$staff = [];
foreach (['Amara Silva', 'Dinesh Kumar', 'Farah Nizam', 'Ruwan Jayasuriya'] as $name) {
    $staff[] = $insert('staff', ['name' => $name, 'username' => strtolower(strtok($name, ' ')), 'password_hash' => 'demo-hash-not-a-real-password', 'salary' => mt_rand(80, 160) * 1000]);
}
$catalogue = [
    'Tools' => ['Claw Hammer', 'Cordless Drill', 'Hand Saw', 'Spanner Set', 'Measuring Tape', 'Angle Grinder'],
    'Paint' => ['White Emulsion 4L', 'Wood Varnish 1L', 'Paint Roller', 'Metal Primer 1L', 'Brush Set'],
    'Electrical' => ['LED Bulb 9W', 'Extension Cord 5m', 'Wall Switch', 'Copper Wire 100m', 'Ceiling Fan'],
    'Plumbing' => ['PVC Pipe 3m', 'Brass Tap', 'Shower Head', 'Pipe Glue', 'Water Pump'],
    'Garden' => ['Garden Hose 20m', 'Pruning Shears', 'Wheelbarrow', 'Watering Can', 'Grass Cutter'],
];
$products = [];
$i = 0;
foreach ($catalogue as $category => $names) {
    foreach ($names as $name) {
        $price = mt_rand(6, 400) * 50;
        $level = mt_rand(5, 20);
        $id = $insert('products', ['supplier_id' => $suppliers[array_search($category, array_keys($catalogue))], 'name' => $name, 'category' => $category,
            'cost_price' => round($price * 0.7, 2), 'price' => $price, 'reorder_level' => $level,
            'stock' => $i % 5 === 0 ? mt_rand(0, $level) : mt_rand($level + 1, 200), 'discontinued' => in_array($name, ['Pipe Glue', 'Hand Saw'], true) ? 1 : 0]);
        $products[] = [$id, $price];
        $i++;
    }
}
$first = ['Nimal', 'Kamala', 'Sunil', 'Priya', 'Ravi', 'Fathima', 'Chamari', 'Suresh', 'Anjali', 'Mohamed', 'Tharindu', 'Lakshmi'];
$last = ['Perera', 'Fernando', 'Silva', 'Rajan', 'Hassan', 'Bandara', 'Nadarajah', 'Wickrama'];
$cities = ['Colombo', 'Kandy', 'Galle', 'Jaffna', 'Negombo', 'Kurunegala'];
$customers = [];
for ($i = 0; $i < 60; $i++) {
    // The first two share a name on purpose: the assistant must not merge them.
    $name = $i < 2 ? 'Nimal Perera' : ($i % 6 === 0 ? $pick($last) . ' ' . $pick(['Hardware', 'Builders', 'Stores']) : $pick($first) . ' ' . $pick($last));
    $customers[] = $insert('customers', ['name' => $name, 'city' => $pick($cities), 'phone' => sprintf('000-%07d', $i), 'email' => "customer$i@example.test",
        'national_id' => sprintf('DEMO%06d', $i), 'joined_on' => $today->modify('-' . mt_rand(30, 900) . ' days')->format('Y-m-d')]);
}
for ($i = 0; $i < 700; $i++) {
    $issued = $today->modify('-' . (int) floor(540 * (700 - $i) / 700) . ' days');
    $lines = [];
    $total = 0;
    foreach ((array) array_rand($products, mt_rand(2, 4)) as $p) {
        $quantity = mt_rand(1, 12);
        $lines[] = [$products[$p][0], $quantity, $products[$p][1]];
        $total += $quantity * $products[$p][1];
    }
    $late = mt_rand(1, 100) <= ($i > 620 ? 55 : 6);
    $part = $late && mt_rand(0, 1);
    $paid = $late ? ($part ? round($total / 2, 2) : 0) : $total;
    $invoice = $insert('invoices', ['invoice_no' => 'INV-' . (1001 + $i), 'customer_id' => $pick($customers), 'staff_id' => $pick($staff), 'issued_on' => $issued->format('Y-m-d'),
        'due_on' => $issued->modify('+30 days')->format('Y-m-d'), 'status' => $late ? ($part ? 'part paid' : 'unpaid') : 'paid', 'total' => $total, 'paid' => $paid]);
    foreach ($lines as [$product, $quantity, $price]) {
        $insert('invoice_items', ['invoice_id' => $invoice, 'product_id' => $product, 'quantity' => $quantity, 'unit_price' => $price]);
    }
}
$db->commit();

$name = getenv('DB_NAME');
$login = function (string $userVar, string $passwordVar) use ($db): string {
    $account = $db->quote(getenv($userVar)) . "@'%'";
    $db->exec("CREATE USER $account IDENTIFIED BY " . $db->quote(getenv($passwordVar)));
    return $account;
};
$shop = $login('SHOP_DB_USER', 'SHOP_DB_PASSWORD');
$db->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON `$name`.* TO $shop");
$reader = $login('ASSISTANT_DB_USER', 'ASSISTANT_DB_PASSWORD');
foreach (require __DIR__ . '/grants.php' as $grant) {
    $db->exec("$grant TO $reader");
}
echo "Ready.\n";
