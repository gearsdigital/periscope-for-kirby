<?php

declare(strict_types=1);

namespace Gearsdigital\Periscope;

use Kirby\Cms\User;
use Kirby\Exception\NotFoundException;
use Kirby\Toolkit\Str;

/**
 * Valid levels, most severe first. 'plain' = no level recognized.
 */
const LEVELS = ['critical', 'error', 'warning', 'notice', 'info', 'debug', 'plain'];

/**
 * Upper bound for how far back a single request reads into a file.
 */
const MAX_WINDOW = 8_000_000;

/**
 * Reads the configured file and folder list and normalizes it into a flat
 * list of files. Rebuilt fresh on every request (including folder globs) -
 * new daily log files therefore show up without a restart.
 *
 * @return array<int, array{id: string, label: string, path: string, minLevel: ?string, roles: ?array, clearable: ?bool}>
 */
function configuredFiles(): array
{
    $files   = [];
    $usedIds = [];

    foreach (kirby()->option('gearsdigital.periscope.files', []) as $entry) {
        if (empty($entry['path']) || empty($entry['label'])) {
            continue;
        }

        $path = $entry['path'] instanceof \Closure ? $entry['path']() : $entry['path'];

        addFile($files, $usedIds, $entry['label'], $path, $entry, $entry['id'] ?? null);
    }

    foreach (kirby()->option('gearsdigital.periscope.folders', []) as $entry) {
        if (empty($entry['path']) || empty($entry['label'])) {
            continue;
        }

        $folder  = $entry['path'] instanceof \Closure ? $entry['path']() : $entry['path'];
        $pattern = $entry['pattern'] ?? '*.log';

        // GLOB_BRACE only when actually needed - not reliably supported on
        // every platform (e.g. some musl/Alpine builds), so a plain pattern
        // like '*.log' must not depend on it.
        $flags   = str_contains($pattern, '{') ? GLOB_BRACE : 0;
        $matches = glob(rtrim($folder, '/') . '/' . $pattern, $flags) ?: [];
        rsort($matches); // Newest first - works for date-based filenames like YYYY-MM-DD.log

        foreach ($matches as $match) {
            if (is_file($match) === false) {
                continue;
            }

            addFile($files, $usedIds, $entry['label'] . ' – ' . basename($match), $match, $entry);
        }
    }

    return $files;
}

/**
 * Appends a file to $files with a unique, stable `id` (slug of the label,
 * numbered on collision). Per-entry options (minLevel, roles, clearable)
 * are taken from the file/folder config entry.
 */
function addFile(array &$files, array &$usedIds, string $label, string $path, array $entry = [], ?string $id = null): void
{
    $id     = $id ?? Str::slug($label);
    $unique = $id;
    for ($i = 2; in_array($unique, $usedIds, true); $i++) {
        $unique = $id . '-' . $i;
    }
    $usedIds[] = $unique;

    $files[] = [
        'id'        => $unique,
        'label'     => $label,
        'path'      => $path,
        'minLevel'  => $entry['minLevel'] ?? null,
        'roles'     => isset($entry['roles']) ? array_values(array_map('strval', (array)$entry['roles'])) : null,
        'clearable' => isset($entry['clearable']) ? (bool)$entry['clearable'] : null,
    ];
}

/**
 * Whether the user may use the log viewer at all: logged in, Panel access
 * and the area permission `access.log-viewer` (which Kirby registers
 * automatically for every custom area, default true - roles can switch it
 * off in their blueprint).
 */
function canAccessLogs(?User $user): bool
{
    if ($user === null) {
        return false;
    }

    $permissions = $user->role()->permissions();

    return $permissions->for('access', 'panel') === true
        && $permissions->for('access', 'log-viewer', true) === true;
}

/**
 * Per-file role restriction (`roles` option). Admins always have access.
 */
function canSeeFile(array $file, ?User $user): bool
{
    if (($file['roles'] ?? null) === null) {
        return true;
    }

    if ($user === null) {
        return false;
    }

    return $user->isAdmin() || in_array($user->role()->name(), $file['roles'], true);
}

/**
 * The configured files the given user is allowed to see.
 *
 * @return array<int, array>
 */
function accessibleFiles(?User $user): array
{
    if (canAccessLogs($user) === false) {
        return [];
    }

    return array_values(array_filter(configuredFiles(), fn (array $file) => canSeeFile($file, $user)));
}

/**
 * Whether the user may truncate this file: the file (or the global config)
 * must be marked `clearable`, the user's role needs the plugin permission
 * `gearsdigital.periscope.clear` (admins have it by default), and the file
 * must be a writable, uncompressed file.
 */
function canClear(array $file, ?User $user): bool
{
    $clearable = $file['clearable'] ?? kirby()->option('gearsdigital.periscope.clearable', false);

    return $clearable === true
        && $user !== null
        // A custom admin blueprint without `permissions` doesn't get plugin
        // permissions automatically, so admins are allowed explicitly.
        && ($user->isAdmin() || $user->role()->permissions()->for('gearsdigital.periscope', 'clear') === true)
        && is_file($file['path'])
        && is_writable($file['path'])
        && isGzip($file['path']) === false;
}

/**
 * Truncates a log file in place (not delete + recreate, so ownership and
 * permissions stay and writers using O_APPEND, like PHP/Monolog, simply
 * continue at the new end).
 */
function clearFile(string $path): bool
{
    $handle = @fopen($path, 'c');
    if ($handle === false) {
        return false;
    }

    $cleared = flock($handle, LOCK_EX) && ftruncate($handle, 0);
    flock($handle, LOCK_UN);
    fclose($handle);

    return $cleared;
}

/**
 * Resolves an `id` sent by the panel against the configured file list on the
 * server (or the given subset, e.g. the files the current user may see).
 * Throws if the id doesn't (or no longer) exist - so the API can never be
 * asked for an arbitrary file path.
 *
 * @return array{id: string, label: string, path: string, minLevel: ?string, roles: ?array, clearable: ?bool}
 */
function resolveFile(string $id, ?array $files = null): array
{
    foreach ($files ?? configuredFiles() as $file) {
        if ($file['id'] === $id) {
            return $file;
        }
    }

    throw new NotFoundException(t('periscope.unknownLogFile', 'Unknown log file: ') . $id);
}

function clampEntries(int $entries): int
{
    $max = (int)kirby()->option('gearsdigital.periscope.maxEntries', 2000);
    return max(1, min($entries, $max));
}

/**
 * Detects gzip-compressed files by their magic bytes (not the extension,
 * so `access.log.1` that happens to be compressed is handled too).
 */
function isGzip(string $path): bool
{
    $handle = @fopen($path, 'rb');
    if ($handle === false) {
        return false;
    }

    $magic = fread($handle, 2);
    fclose($handle);

    return $magic === "\x1f\x8b";
}

/**
 * Reads up to $maxBytes from the end of the file without loading the whole
 * file into memory - chunked, backwards from the end. `truncated` indicates
 * whether older data remains before the read window.
 *
 * @return array{text: string, truncated: bool}
 */
function readTailChunk(string $path, int $maxBytes): array
{
    if (isGzip($path)) {
        return readGzipTail($path, $maxBytes);
    }

    $handle = @fopen($path, 'rb');
    if ($handle === false) {
        return ['text' => '', 'truncated' => false];
    }

    $chunkSize = 8192;
    $pos       = filesize($path);
    $buffer    = '';
    $read      = 0;

    while ($pos > 0 && $read < $maxBytes) {
        $size    = min($chunkSize, $pos);
        $pos    -= $size;
        fseek($handle, $pos);
        $buffer  = fread($handle, $size) . $buffer;
        $read   += $size;
    }

    fclose($handle);

    return ['text' => $buffer, 'truncated' => $pos > 0];
}

/**
 * Gzip streams can't be read backwards, so the whole file is decompressed
 * as a stream, keeping only the newest $maxBytes in memory.
 *
 * @return array{text: string, truncated: bool}
 */
function readGzipTail(string $path, int $maxBytes): array
{
    $handle = function_exists('gzopen') ? @gzopen($path, 'rb') : false;
    if ($handle === false) {
        return ['text' => '', 'truncated' => false];
    }

    $buffer    = '';
    $truncated = false;

    while (gzeof($handle) === false) {
        $data = @gzread($handle, 65536);
        if ($data === false || $data === '') {
            break; // corrupt or unexpectedly ended stream: keep what we have
        }

        $buffer .= $data;
        if (strlen($buffer) > 2 * $maxBytes) {
            $buffer    = substr($buffer, -$maxBytes);
            $truncated = true;
        }
    }

    gzclose($handle);

    if (strlen($buffer) > $maxBytes) {
        $buffer    = substr($buffer, -$maxBytes);
        $truncated = true;
    }

    return ['text' => $buffer, 'truncated' => $truncated];
}

/**
 * Reads entries from the end of a file: at most $limit, filtered, older
 * than the entry $before (raw text of the oldest entry the client already
 * has, or null for the newest window).
 *
 * The read window starts at a rough estimate (~4 KB/entry) and grows until
 * enough entries match or MAX_WINDOW is reached - filters (level, search,
 * period) can make matches sparse, so a fixed window would often return
 * too few.
 *
 * Anchoring on content instead of a position counted from the file's end
 * means a file that keeps growing between requests can't shift what "the
 * next page" points at.
 *
 * @return array{entries: array<int, array{level: string, raw: string, time: ?int}>, hasMore: bool}
 */
function readEntries(
    string $path,
    int $limit,
    ?string $before = null,
    ?string $minLevel = null,
    ?string $query = null,
    ?int $since = null
): array {
    $maxBytes = min(MAX_WINDOW, max(200_000, $limit * 4_000));

    while (true) {
        $chunk  = readTailChunk($path, $maxBytes);
        $parsed = parseEntries($chunk['text'], $chunk['truncated']);

        // Entries are chronological: once the oldest entry in the window is
        // older than $since, reading further back can't add any matches.
        $reachedSince = $since !== null
            && isset($parsed[0])
            && $parsed[0]['time'] !== null
            && $parsed[0]['time'] < $since;

        $entries   = filterEntries($parsed, $minLevel, $query, $since);
        $exhausted = $chunk['truncated'] === false || $reachedSince || $maxBytes >= MAX_WINDOW;

        if ($before !== null) {
            $cut = entryIndexBefore($entries, $before);

            if ($cut === null) {
                // Anchor not in this window: either nothing is left before
                // it, or it's further back than we may read. Either way we
                // can't tell where "before" ends without risking already-
                // shown entries reappearing, so give up cleanly.
                if ($exhausted) {
                    return ['entries' => [], 'hasMore' => false];
                }

                $maxBytes = min(MAX_WINDOW, $maxBytes * 4);
                continue;
            }

            $entries = array_slice($entries, 0, $cut);
        }

        if (count($entries) > $limit || $exhausted) {
            break;
        }

        $maxBytes = min(MAX_WINDOW, $maxBytes * 4);
    }

    return [
        'entries' => array_slice($entries, max(0, count($entries) - $limit)),
        'hasMore' => count($entries) > $limit || ($chunk['truncated'] && $reachedSince === false),
    ];
}

/**
 * Applies the server-side filters. Entries without a recognizable timestamp
 * never match a time filter: they can't be shown to be in range.
 */
function filterEntries(array $entries, ?string $minLevel = null, ?string $query = null, ?int $since = null): array
{
    $minSeverity = $minLevel !== null ? levelSeverity($minLevel) : null;

    return array_values(array_filter(
        $entries,
        fn (array $entry) =>
            ($minSeverity === null || levelSeverity($entry['level']) <= $minSeverity)
            && ($since === null || ($entry['time'] !== null && $entry['time'] >= $since))
            && ($query === null || mb_stripos($entry['raw'], $query) !== false)
    ));
}

/**
 * Splits a text excerpt into individual log entries (oldest first).
 *
 * Recognizes header lines (see isEntryHeader()) and appends subsequent
 * lines without a header (e.g. embedded multi-line JSON, stack traces) to
 * the last entry.
 *
 * If the excerpt contains no such header lines at all (e.g. plain logs
 * without a timestamp), each line is treated as its own entry instead.
 *
 * If the excerpt read was truncated at the start ($truncated), the first
 * entry is discarded since it can only be a fragment.
 *
 * @return array<int, array{level: string, raw: string, time: ?int}>
 */
function parseEntries(string $text, bool $truncated = false): array
{
    if ($text === '') {
        return [];
    }

    $lines = explode("\n", $text);

    $hasHeaders = false;
    foreach ($lines as $line) {
        if (isEntryHeader($line)) {
            $hasHeaders = true;
            break;
        }
    }

    $entries = [];

    if ($hasHeaders === false) {
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $entries[] = finalizeEntry([$line]);
        }
    } else {
        $current = null;

        foreach ($lines as $line) {
            if (isEntryHeader($line)) {
                if ($current !== null) {
                    $entries[] = finalizeEntry($current);
                }
                $current = [$line];
            } elseif ($current !== null) {
                $current[] = $line;
            } elseif (trim($line) !== '') {
                // Text before the first recognized header line: a truncated fragment.
                $current = [$line];
            }
        }

        if ($current !== null) {
            $entries[] = finalizeEntry($current);
        }
    }

    if ($truncated && count($entries) > 0) {
        array_shift($entries);
    }

    return $entries;
}

/**
 * A line that starts a new entry:
 * - `[...something with digits...] ...` (Monolog, PHP error_log, Apache)
 * - a leading ISO-like timestamp `2026-01-08 10:00:00` / `2026/01/08 10:00:00`
 *   (nginx error log, Python logging, many frameworks)
 * - a single-line JSON object (JSON Lines, e.g. Monolog's JsonFormatter)
 */
function isEntryHeader(string $line): bool
{
    return isJsonLine($line)
        || (bool)preg_match('/^\[[^\]\n]{0,40}\d[^\]\n]{0,40}\]/', $line)
        || (bool)preg_match('/^\d{4}[-\/]\d{2}[-\/]\d{2}[ T]\d{2}:\d{2}/', $line);
}

function isJsonLine(string $line): bool
{
    return str_starts_with($line, '{"') && str_ends_with(rtrim($line), '}');
}

/**
 * Decodes a JSON Lines entry, or null if the line isn't a JSON object.
 */
function decodeJsonLine(string $line): ?array
{
    if (isJsonLine($line) === false) {
        return null;
    }

    $data = json_decode(rtrim($line), true, 64);

    return is_array($data) ? $data : null;
}

/**
 * @return array{level: string, raw: string, time: ?int}
 */
function finalizeEntry(array $lines): array
{
    $raw   = rtrim(implode("\n", $lines), "\r\n");
    $first = rtrim($lines[0], "\r");
    $json  = decodeJsonLine($first);

    if ($json !== null) {
        return ['level' => jsonLevel($json), 'raw' => $raw, 'time' => jsonTime($json)];
    }

    return ['level' => detectLevel($first), 'raw' => $raw, 'time' => parseTimestamp($first)];
}

/**
 * Turns an internal entry into what the panel API returns: ISO timestamp,
 * a short content hash (for deep links) and, for JSON entries, the message
 * plus pretty-printed details. Only done for the returned page, not for
 * every parsed entry.
 */
function presentEntry(array $entry): array
{
    $out = [
        'level' => $entry['level'],
        'raw'   => $entry['raw'],
        'time'  => $entry['time'] !== null ? date('c', $entry['time']) : null,
        'hash'  => entryHash($entry['raw']),
    ];

    $firstLine = strtok($entry['raw'], "\n");
    $json      = $firstLine !== false ? decodeJsonLine($firstLine) : null;

    if ($json !== null) {
        $message        = $json['message'] ?? $json['msg'] ?? null;
        $out['message'] = is_scalar($message) ? (string)$message : '';
        $out['details'] = (string)json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    return $out;
}

function entryHash(string $raw): string
{
    return hash('xxh64', $raw);
}

/**
 * Severity rank of a level, 0 = most severe. Unknown levels (including
 * 'plain') sort to the bottom - so with an active minimum level they get
 * discarded too, instead of incorrectly slipping through as "important enough".
 */
function levelSeverity(string $level): int
{
    $index = array_search(strtolower($level), LEVELS, true);

    return $index === false ? count(LEVELS) - 1 : $index;
}

/**
 * The more severe (= stricter as a minimum) of two levels; null = no filter.
 */
function stricterLevel(?string $a, ?string $b): ?string
{
    if ($a === null || $b === null) {
        return $a ?? $b;
    }

    return levelSeverity($a) <= levelSeverity($b) ? $a : $b;
}

/**
 * Finds the last entry whose raw text matches $raw (the oldest entry the
 * client already has), so pagination can anchor on content instead of a
 * position counted from the file's end - a file that keeps growing between
 * requests would otherwise shift what "offset N" points at and produce
 * duplicated/skipped entries on "load older".
 */
function entryIndexBefore(array $entries, string $raw): ?int
{
    for ($i = count($entries) - 1; $i >= 0; $i--) {
        if ($entries[$i]['raw'] === $raw) {
            return $i;
        }
    }

    return null;
}

/**
 * Maps the many spellings of log levels onto our six levels.
 */
function normalizeLevel(string $token): ?string
{
    return match (strtolower(rtrim($token, '0..9'))) {
        'emergency', 'emerg', 'alert', 'critical', 'crit', 'fatal' => 'critical',
        'error', 'err', 'exception', 'severe'                       => 'error',
        'warning', 'warn'                                           => 'warning',
        'notice', 'deprecated'                                      => 'notice',
        'info', 'information', 'informational'                      => 'info',
        'debug', 'trace'                                            => 'debug',
        default                                                     => null,
    };
}

/**
 * Detects the level of an entry from its first line. Known formats are
 * matched first, by position; only then a standalone level keyword - the
 * leftmost one, so `INFO: no ERRORs found` is info, not error.
 */
function detectLevel(string $header): string
{
    // Monolog: "[...] channel.LEVEL: message"
    if (preg_match('/(?:^|[\s\]])[\w-]+\.(EMERGENCY|ALERT|CRITICAL|ERROR|WARNING|NOTICE|INFO|DEBUG):/', $header, $m)) {
        return normalizeLevel($m[1]);
    }

    // PHP error_log: "PHP Fatal error:", "PHP Warning:", "PHP Deprecated:", ...
    if (preg_match('/\bPHP (Fatal error|Parse error|Recoverable fatal error|Catchable fatal error|Core error|Compile error|Core warning|Compile warning|Warning|Notice|Deprecated|Strict Standards)\b/i', $header, $m)) {
        $kind = strtolower($m[1]);

        return match (true) {
            str_contains($kind, 'fatal'), str_contains($kind, 'parse'), str_ends_with($kind, ' error') => 'critical',
            str_contains($kind, 'warning') => 'warning',
            default                        => 'notice', // Notice, Deprecated, Strict Standards
        };
    }

    // Apache/nginx error log: "[core:error]", "[php:warn]", "[error]"
    if (preg_match('/\[(?:[\w-]*:)?(emerg|alert|crit|error|warn|notice|info|debug|trace\d?)\]/i', $header, $m)) {
        return normalizeLevel($m[1]);
    }

    // logfmt: "level=error"
    if (preg_match('/\blevel=["\']?(\w+)/i', $header, $m) && ($level = normalizeLevel($m[1])) !== null) {
        return $level;
    }

    // Leftmost uppercase level keyword ("[...] ERROR something")
    if (preg_match('/\b(EMERGENCY|ALERT|CRITICAL|FATAL|ERROR|EXCEPTION|WARNING|WARN|NOTICE|INFO|DEBUG)\b/', $header, $m)) {
        return normalizeLevel($m[1]);
    }

    // Exception/error class names, e.g. "Kirby\Exception\NotFoundException: ..."
    if (preg_match('/[A-Za-z]+(?:Exception|Error)\b/', $header)) {
        return 'error';
    }

    // Leftmost level keyword in any case
    if (preg_match('/\b(emergency|alert|critical|fatal|error|exception|warning|warn|notice|info|debug)\b/i', $header, $m)) {
        return normalizeLevel($m[1]);
    }

    return 'plain';
}

/**
 * Level of a JSON Lines entry from the usual fields (Monolog `level_name`,
 * `level` as name or number, `severity`, ECS `log.level`).
 */
function jsonLevel(array $data): string
{
    $value = $data['level_name']
        ?? $data['level']
        ?? $data['severity']
        ?? $data['levelname']
        ?? $data['log']['level']
        ?? $data['log.level']
        ?? null;

    if (is_int($value) || is_float($value) || (is_string($value) && ctype_digit($value))) {
        return numericLevel((int)$value);
    }

    if (is_string($value)) {
        return normalizeLevel($value) ?? 'plain';
    }

    return 'plain';
}

/**
 * Numeric levels: syslog severity (0-7, lower = worse), pino/bunyan
 * (10-60) and Monolog (100-600).
 */
function numericLevel(int $value): string
{
    if ($value <= 7) {
        return match (true) {
            $value <= 2  => 'critical',
            $value === 3 => 'error',
            $value === 4 => 'warning',
            $value === 5 => 'notice',
            $value === 6 => 'info',
            default      => 'debug',
        };
    }

    if ($value < 100) {
        return match (true) {
            $value >= 60 => 'critical',
            $value >= 50 => 'error',
            $value >= 40 => 'warning',
            $value >= 30 => 'info',
            default      => 'debug',
        };
    }

    return match (true) {
        $value >= 500 => 'critical',
        $value >= 400 => 'error',
        $value >= 300 => 'warning',
        $value >= 250 => 'notice',
        $value >= 200 => 'info',
        default       => 'debug',
    };
}

/**
 * Timestamp of a JSON Lines entry from the usual fields; numbers are
 * epoch seconds or milliseconds.
 */
function jsonTime(array $data): ?int
{
    foreach (['datetime', '@timestamp', 'timestamp', 'time', 'ts'] as $key) {
        $value = $data[$key] ?? null;

        if (is_int($value) || is_float($value)) {
            return (int)($value > 100_000_000_000 ? $value / 1000 : $value);
        }

        if (is_string($value) && preg_match('/\d{4}|\d{1,2}:\d{2}/', $value)) {
            $time = toTimestamp($value);
            if ($time !== null) {
                return $time;
            }
        }

        // Monolog 1 serializes DateTime as {"date": "...", "timezone": "..."}
        if (is_array($value) && is_string($value['date'] ?? null)) {
            $time = toTimestamp($value['date'] . (is_string($value['timezone'] ?? null) ? ' ' . $value['timezone'] : ''));
            if ($time !== null) {
                return $time;
            }
        }
    }

    return null;
}

/**
 * Timestamp of a plain-text entry from its first line, or null:
 * - leading `[...]` containing a time (Monolog, PHP error_log, Apache)
 * - leading ISO-like date (nginx error log, Python logging, ...)
 * - `[08/Jan/2026:15:22:26 +0000]` anywhere (Apache/nginx access log)
 *
 * Without a timezone in the string, PHP's default timezone is assumed.
 */
function parseTimestamp(string $line): ?int
{
    if (preg_match('/^\[([^\]\n]{0,60})\]/', $line, $m) && preg_match('/\d{1,2}:\d{2}/', $m[1])) {
        // Apache: "Wed Jan 08 15:22:26.123456 2026" - PHP can't parse the year after microseconds
        if (preg_match('/^[A-Za-z]{3} ([A-Za-z]{3}) +(\d{1,2}) (\d{2}:\d{2}:\d{2})(?:\.\d+)? (\d{4})$/', $m[1], $a)) {
            return toTimestamp($a[2] . ' ' . $a[1] . ' ' . $a[4] . ' ' . $a[3]);
        }

        return toTimestamp($m[1]);
    }

    if (preg_match('/^(\d{4})[-\/](\d{2})[-\/](\d{2})[ T](\d{2}:\d{2}:\d{2})(?:[.,](\d+))?(Z|[+-]\d{2}:?\d{2})?/', $line, $m)) {
        return toTimestamp($m[1] . '-' . $m[2] . '-' . $m[3] . 'T' . $m[4] . ($m[6] ?? ''));
    }

    if (preg_match('/\[(\d{2})\/([A-Za-z]{3})\/(\d{4}):(\d{2}:\d{2}:\d{2})(?: ([+-]\d{4}))?\]/', $line, $m)) {
        return toTimestamp($m[1] . ' ' . $m[2] . ' ' . $m[3] . ' ' . $m[4] . (isset($m[5]) ? ' ' . $m[5] : ''));
    }

    return null;
}

function toTimestamp(string $value): ?int
{
    try {
        return (new \DateTimeImmutable($value))->getTimestamp();
    } catch (\Exception) {
        return null;
    }
}
