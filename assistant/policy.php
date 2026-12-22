<?php
/**
 * The only thing the assistant can ever see.
 *
 * Anything not listed here does not exist for it: the AI model is never told about it, the query builder refuses it,
 * and the database login has no permission to read it (see bin/setup.php, which turns this file into GRANTs).
 *
 * one:     what to call a single row, such as customer.
 * type:    text | number | money | date | yesno
 * label:   the column that names a row, such as a customer's name. Two rows with the same name stay separate.
 * values:  the only values the column can hold.
 * words:   for yesno fields, everyday words that mean yes. If a question uses one, the answer must use the field.
 * lookup:  for text fields, spot values from the database in the question, such as a city. The AI is told only the ones the user typed.
 * expr:    a calculated field. List the real columns it reads in "uses".
 * parents: this table's column => the table whose id it points to.
 * always:  a condition added when the question is about this table itself. It is a convenience, not a privacy rule.
 */
return [
    'currency' => 'LKR',
    'max_rows' => 100,
    'timeout_ms' => 3000,
    // Questions with these words get a clear "no" at once. This is only for politeness: the data is out of reach anyway.
    'off_limits' => ['salary', 'salaries', 'password', 'passwords', 'phone', 'email', 'emails', 'national id', 'bank account', 'bank accounts', 'cost price', 'profit', 'margin'],
    'tables' => [
        'customers' => [
            'one' => 'customer',
            'about' => 'people and companies who buy from us',
            'columns' => [
                'name' => ['type' => 'text', 'label' => true, 'lookup' => true, 'about' => 'customer name'],
                'city' => ['type' => 'text', 'lookup' => true, 'about' => 'city the customer is in'],
                'joined_on' => ['type' => 'date', 'about' => 'date the customer was added'],
            ],
        ],
        'suppliers' => [
            'one' => 'supplier',
            'about' => 'companies we buy products from',
            'columns' => [
                'name' => ['type' => 'text', 'label' => true, 'lookup' => true, 'about' => 'supplier name'],
            ],
        ],
        'staff' => [
            'one' => 'salesperson',
            'about' => 'our employees who make sales',
            'columns' => [
                'name' => ['type' => 'text', 'label' => true, 'lookup' => true, 'about' => 'salesperson name'],
            ],
        ],
        'products' => [
            'one' => 'product',
            'about' => 'items we stock and sell',
            'parents' => ['supplier_id' => 'suppliers'],
            'always' => ['discontinued' => 0],
            'columns' => [
                'name' => ['type' => 'text', 'label' => true, 'lookup' => true, 'about' => 'product name'],
                'category' => ['type' => 'text', 'about' => 'product category', 'values' => ['Tools', 'Paint', 'Electrical', 'Plumbing', 'Garden']],
                'price' => ['type' => 'money', 'about' => 'selling price of one unit'],
                'stock' => ['type' => 'number', 'about' => 'units in stock now'],
                'needs_reorder' => ['type' => 'yesno', 'words' => ['reorder', 'low stock', 'low on stock', 'running low', 'restock'], 'about' => 'yes when stock is low, at or below the reorder level', 'expr' => '{t}.stock <= {t}.reorder_level', 'uses' => ['stock', 'reorder_level']],
                'stock_value' => ['type' => 'money', 'about' => 'value of the units in stock at selling price', 'expr' => '{t}.stock * {t}.price', 'uses' => ['stock', 'price']],
            ],
        ],
        'invoices' => [
            'one' => 'invoice',
            'about' => 'bills we sent to customers',
            'parents' => ['customer_id' => 'customers', 'staff_id' => 'staff'],
            'columns' => [
                'invoice_no' => ['type' => 'text', 'label' => true, 'about' => 'invoice number, like INV-1001'],
                'issued_on' => ['type' => 'date', 'about' => 'date of the invoice or sale'],
                'due_on' => ['type' => 'date', 'about' => 'date payment is due'],
                'status' => ['type' => 'text', 'about' => 'payment status', 'values' => ['paid', 'part paid', 'unpaid']],
                'total' => ['type' => 'money', 'about' => 'invoice amount; sum it for total sales or revenue'],
                'balance' => ['type' => 'money', 'about' => 'money the customer still owes on the invoice', 'expr' => '{t}.total - {t}.paid', 'uses' => ['total', 'paid']],
                'is_overdue' => ['type' => 'yesno', 'words' => ['overdue', 'late', 'past due'], 'about' => 'yes when payment is late: not fully paid and past the due date', 'expr' => '{t}.paid < {t}.total AND {t}.due_on < CURRENT_DATE', 'uses' => ['total', 'paid', 'due_on']],
            ],
        ],
        'invoice_items' => [
            'one' => 'sale line',
            'about' => 'the products on each invoice; use for sales of a product or category',
            'parents' => ['invoice_id' => 'invoices', 'product_id' => 'products'],
            'columns' => [
                'quantity' => ['type' => 'number', 'about' => 'units sold'],
                'line_total' => ['type' => 'money', 'about' => 'sales amount of one product on an invoice', 'expr' => '{t}.quantity * {t}.unit_price', 'uses' => ['quantity', 'unit_price']],
            ],
        ],
    ],
];
