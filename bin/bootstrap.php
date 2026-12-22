<?php
date_default_timezone_set(getenv('TZ') ?: 'Asia/Colombo');
spl_autoload_register(function ($class) {
    if (strpos($class, 'Assistant\\') === 0) {
        require __DIR__ . '/../assistant/src/' . substr($class, 10) . '.php';
    }
});

function connect(string $user, string $password): PDO
{
    return new PDO('mysql:host=' . getenv('DB_HOST') . ';dbname=' . getenv('DB_NAME') . ';charset=utf8mb4', $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '" . date('P') . "'",
    ]);
}

function assistant(): Assistant\Assistant
{
    return new Assistant\Assistant(
        new Assistant\Policy(require __DIR__ . '/../assistant/policy.php'),
        new Assistant\Model(getenv('AI_URL'), getenv('AI_MODEL'), getenv('AI_KEY') ?: ''),
        connect(getenv('ASSISTANT_DB_USER'), getenv('ASSISTANT_DB_PASSWORD')),
        auditLog()
    );
}

function auditLog(): Assistant\AuditLog
{
    return new Assistant\AuditLog((getenv('AUDIT_DIR') ?: __DIR__ . '/../storage') . '/audit.jsonl');
}
