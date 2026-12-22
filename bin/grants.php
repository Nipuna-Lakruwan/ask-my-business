<?php
/** Read access to exactly the columns in the policy, and nothing else. Run it directly to print the statements. */
require_once __DIR__ . '/bootstrap.php';

$grants = [];
foreach ((new Assistant\Policy(require __DIR__ . '/../assistant/policy.php'))->realColumns() as $table => $columns) {
    $grants[] = 'GRANT SELECT (' . implode(', ', $columns) . ') ON `' . getenv('DB_NAME') . "`.$table";
}
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    foreach ($grants as $grant) {
        echo "$grant TO 'assistant_reader'@'%';\n";
    }
}
return $grants;
