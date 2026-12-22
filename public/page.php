<?php
/** The "old system": plain PHP pages. The assistant is added beside it and changes none of them. */
require __DIR__ . '/../bin/bootstrap.php';
session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Strict']);
$_SESSION['user'] = $_SESSION['user'] ?? 'demo';
$_SESSION['token'] = $_SESSION['token'] ?? bin2hex(random_bytes(16));

function e($v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

function page(string $title, string $current): void
{
    header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; base-uri 'none'");
    header('X-Content-Type-Options: nosniff');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . e($title) . ' · Demo Hardware</title><link rel="stylesheet" href="style.css"></head><body><header><b>Demo Hardware</b><nav>';
    foreach (['index.php' => 'Ask', 'invoices.php' => 'Invoices', 'stock.php' => 'Stock', 'audit.php' => 'Question log'] as $file => $label) {
        echo '<a href="' . $file . '"' . ($file === $current ? ' aria-current="page"' : '') . '>' . $label . '</a>';
    }
    echo '</nav></header><main><h1>' . e($title) . '</h1>';
}

function table(array $head, array $rows, array $right = []): void
{
    echo '<div class="scroll"><table><thead><tr>';
    foreach ($head as $i => $h) {
        echo '<th' . (in_array($i, $right, true) ? ' class="num"' : '') . '>' . e($h) . '</th>';
    }
    echo '</tr></thead><tbody>';
    foreach ($rows as $row) {
        echo '<tr>';
        foreach (array_values($row) as $i => $v) {
            echo '<td' . (in_array($i, $right, true) ? ' class="num"' : '') . '>' . e($v) . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}
