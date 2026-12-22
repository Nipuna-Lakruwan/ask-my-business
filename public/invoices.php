<?php
require __DIR__ . '/page.php';
page('Invoices', 'invoices.php');
echo '<p class="note">The 50 latest invoices. All data here is made up.</p>';
$rows = connect(getenv('SHOP_DB_USER'), getenv('SHOP_DB_PASSWORD'))->query(
    'SELECT i.invoice_no, i.issued_on, c.name, s.name AS staff, i.status, FORMAT(i.total, 2), FORMAT(i.total - i.paid, 2)
     FROM invoices i JOIN customers c ON c.id = i.customer_id JOIN staff s ON s.id = i.staff_id ORDER BY i.id DESC LIMIT 50'
)->fetchAll(PDO::FETCH_NUM);
table(['Invoice', 'Date', 'Customer', 'Salesperson', 'Status', 'Total (LKR)', 'Balance (LKR)'], $rows, [5, 6]);
