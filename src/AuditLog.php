<?php
declare(strict_types=1);

namespace Organilog;

/** One JSON line per request in var/logs/audit-YYYY-MM.jsonl. Never contains a key or the Organilog token. */
final class AuditLog
{
    public const RECENT_SECONDS = 300;
    public const NO_ACTIVITY = ['requests' => 0, 'rate_limited' => 0, 'upstream_calls' => 0];
    private const CHUNK = 65536;
    // Optional write bodies can be large. Never decode an unbounded payload in the admin view.
    private const MAX_LINE = 262144;

    public static function write(array $entry): void
    {
        $entry = ['ts' => date(DATE_ATOM), 'ip' => $_SERVER['REMOTE_ADDR'] ?? null] + $entry;
        $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        @file_put_contents(organilog_var('logs') . '/audit-' . date('Y-m') . '.jsonl', $line, FILE_APPEND | LOCK_EX);
    }

    /**
     * Count recent audited requests by stable id. Older, name-only entries cannot be attributed safely.
     *
     * Reads backwards from the end of the log and stops at the first older line, so the cost
     * depends on recent traffic, not on the size of the month's log. $maxBytes bounds a burst.
     *
     * @return array<string, array{requests: int, rate_limited: int, upstream_calls: int}>
     */
    public static function recent(int $maxBytes = 8_000_000): array
    {
        $now = time();
        $cutoff = $now - self::RECENT_SECONDS;
        $totals = [];
        // Newest month first; the window can start in the previous month's file.
        foreach (array_unique([date('Y-m', $now), date('Y-m', $cutoff)]) as $month) {
            foreach (self::linesBackwards(organilog_var('logs') . "/audit-$month.jsonl", $maxBytes) as $line) {
                $entry = json_decode($line, true);
                if (!is_string($entry['ts'] ?? null) || ($at = strtotime($entry['ts'])) === false) {
                    continue; // Malformed or partially appended line.
                }
                if ($at <= $cutoff) {
                    break;
                }
                $id = $entry['key_id'] ?? null;
                if (!is_string($id) || $at > $now) {
                    continue;
                }
                $totals[$id] ??= self::NO_ACTIVITY;
                $totals[$id]['requests']++;
                $totals[$id]['rate_limited'] += ($entry['error'] ?? null) === 'rate_limited' ? 1 : 0;
                $totals[$id]['upstream_calls'] += (int) ($entry['upstream_calls'] ?? 0);
            }
        }
        return $totals;
    }

    /** Complete lines from the end of $path towards its start, newest first. */
    private static function linesBackwards(string $path, int $maxBytes): \Generator
    {
        $fh = is_file($path) ? @fopen($path, 'rb') : false;
        if ($fh === false) {
            return;
        }
        try {
            $position = (int) fstat($fh)['size'];
            $read = 0;
            $partial = '';
            while ($position > 0 && $read < $maxBytes) {
                $length = min(self::CHUNK, $position, $maxBytes - $read);
                $position -= $length;
                $read += $length;
                if (fseek($fh, $position) !== 0 || ($chunk = fread($fh, $length)) === false || strlen($chunk) !== $length) {
                    return; // Log rotated or truncated during the scan.
                }
                $lines = explode("\n", $chunk . $partial);
                // The first piece may continue in the previous chunk, unless this is the file start.
                $partial = $position > 0 ? array_shift($lines) : '';
                if (strlen($partial) > self::MAX_LINE) {
                    // Preserve an oversize marker until we reach the beginning of this line.
                    $partial = substr($partial, 0, self::MAX_LINE + 1);
                }
                for ($i = count($lines) - 1; $i >= 0; $i--) {
                    if ($lines[$i] !== '' && strlen($lines[$i]) <= self::MAX_LINE) {
                        yield $lines[$i];
                    }
                }
            }
        } finally {
            fclose($fh);
        }
    }
}
