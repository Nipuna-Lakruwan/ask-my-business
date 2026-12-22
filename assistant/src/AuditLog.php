<?php
namespace Assistant;

/** One JSON line per question: who asked, what ran and how it ended. Never the rows that came back. */
final class AuditLog
{
    private string $file;

    public function __construct(string $file)
    {
        $this->file = $file;
    }

    public function write(array $entry): void
    {
        $line = json_encode(['time' => date('c')] + $entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (file_put_contents($this->file, $line . "\n", FILE_APPEND | LOCK_EX) === false) {
            throw new \RuntimeException('Audit log is not writable');
        }
    }

    /** @return array[] newest first */
    public function latest(int $count): array
    {
        $lines = is_file($this->file) ? file($this->file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
        return array_map(fn ($l) => json_decode($l, true) ?: [], array_reverse(array_slice($lines, -$count)));
    }
}
