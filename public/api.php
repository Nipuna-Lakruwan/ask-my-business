<?php
require __DIR__ . '/../bin/bootstrap.php';
session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Strict']);
header('Content-Type: application/json; charset=utf-8');

$reply = function (int $status, array $body): void {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
// In your own system, replace this with your existing login check.
if (empty($_SESSION['user']) || !hash_equals($_SESSION['token'] ?? '', $_SERVER['HTTP_X_TOKEN'] ?? '')) {
    $reply(403, ['ok' => false, 'message' => 'Your session has ended. Reload the page.']);
}
$user = $_SESSION['user'];
$recent = array_filter($_SESSION['asked'] ?? [], fn ($t) => $t > time() - 60);
if (count($recent) >= 10) {
    $reply(429, ['ok' => false, 'message' => 'Too many questions at once. Wait a minute and try again.']);
}
$_SESSION['asked'] = array_merge($recent, [time()]);
session_write_close();

$question = json_decode(file_get_contents('php://input'), true)['question'] ?? '';
set_time_limit(200);
try {
    $reply(200, assistant()->ask(is_string($question) ? $question : '', $user));
} catch (Throwable $e) {
    error_log((string) $e);
    $reply(500, ['ok' => false, 'message' => 'Something went wrong on our side. Please try again.']);
}
