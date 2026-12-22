<?php
require __DIR__ . '/page.php';
page('Stock', 'stock.php');
$rows = connect(getenv('SHOP_DB_USER'), getenv('SHOP_DB_PASSWORD'))->query(
    "SELECT p.name, p.category, s.name AS supplier, FORMAT(p.price, 2), p.stock, IF(p.discontinued, 'Discontinued', IF(p.stock <= p.reorder_level, 'Reorder', ''))
     FROM products p JOIN suppliers s ON s.id = p.supplier_id ORDER BY p.category, p.name"
)->fetchAll(PDO::FETCH_NUM);
table(['Product', 'Category', 'Supplier', 'Price (LKR)', 'In stock', 'Note'], $rows, [3, 4]);
