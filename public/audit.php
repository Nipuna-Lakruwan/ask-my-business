<?php
require __DIR__ . '/page.php';
page('Question log', 'audit.php');
echo '<p class="note">Every question is recorded with the exact query that ran. Results are never stored.</p>';
$rows = array_map(fn ($r) => [
    str_replace('T', ' ', substr($r['time'] ?? '', 0, 19)), $r['user'] ?? '', $r['question'] ?? '', $r['outcome'] ?? '',
    $r['outcome'] === 'answered' ? $r['sql'] . (empty($r['params']) ? '' : "\n" . json_encode($r['params'], JSON_UNESCAPED_UNICODE)) : ($r['outcome'] === 'refused' ? $r['reason'] : ''),
], auditLog()->latest(50));
if ($rows) {
    table(['Time', 'User', 'Question', 'Outcome', 'Query or reason'], $rows);
} else {
    echo '<p>No questions yet. <a href="index.php">Ask one</a>.</p>';
}
