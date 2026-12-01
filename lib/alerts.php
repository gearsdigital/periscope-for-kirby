<?php

declare(strict_types=1);

namespace Gearsdigital\Periscope;

use Kirby\Cms\User;
use Kirby\Exception\Exception;
use Kirby\Exception\InvalidArgumentException;
use Kirby\Http\Remote;

/**
 * "What's new since X" for a log file is tracked with a cursor: the file's
 * size and inode at that point. Used for the panel's unseen-errors counter
 * (per user) and the `periscope:notify` command.
 */

/**
 * Where cursors are stored. Default `site/cache/periscope` - deliberately a
 * plain path instead of a Kirby cache, whose prefix depends on the request
 * URL and therefore differs between Panel and CLI.
 */
function stateRoot(): string
{
    $root = kirby()->option('gearsdigital.periscope.stateRoot');
    if ($root instanceof \Closure) {
        $root = $root();
    }

    return rtrim(is_string($root) && $root !== '' ? $root : kirby()->root('cache') . '/periscope', '/');
}

/**
 * @return array<string, mixed>|null Null if the state has never been written.
 */
function readState(string $name): ?array
{
    $file = stateRoot() . '/' . $name . '.json';
    if (is_file($file) === false) {
        return null;
    }

    $data = json_decode((string)@file_get_contents($file), true);

    return is_array($data) ? $data : [];
}

function writeState(string $name, array $state): bool
{
    $root = stateRoot();
    if (is_dir($root) === false && @mkdir($root, 0775, true) === false && is_dir($root) === false) {
        return false;
    }

    return @file_put_contents($root . '/' . $name . '.json', json_encode($state, JSON_UNESCAPED_SLASHES), LOCK_EX) !== false;
}

function seenStateName(User $user): string
{
    return 'seen-' . preg_replace('/[^a-zA-Z0-9_-]/', '', $user->id());
}

function countsStateName(User $user): string
{
    return 'counts-' . preg_replace('/[^a-zA-Z0-9_-]/', '', $user->id());
}

/**
 * How much of a changed file the unseen counter reads at most. It runs on
 * every Panel page, so a fast-growing log must not make the Panel slow; with
 * more new data than this, only the newest part is counted.
 */
const UNSEEN_MAX_BYTES = 256_000;

/**
 * The current end of a file, or null if it doesn't exist.
 *
 * @return array{size: int, inode: int}|null
 */
function fileCursor(string $path): ?array
{
    clearstatcache(true, $path);

    if (is_file($path) === false) {
        return null;
    }

    return ['size' => (int)filesize($path), 'inode' => (int)fileinode($path)];
}

/**
 * Reads what was appended to $path after $cursor - at most the newest
 * $maxBytes. A file that shrank or was replaced (log rotation, cleared)
 * is read from the start. An incomplete last line (still being written)
 * is left for the next read; the returned cursor points right after the
 * last complete line.
 *
 * @param array{size?: int, inode?: int} $cursor
 * @return array{text: string, truncated: bool, cursor: array{size: int, inode: int}}
 */
function readSince(string $path, array $cursor, int $maxBytes): array
{
    $current = fileCursor($path);
    if ($current === null) {
        return ['text' => '', 'truncated' => false, 'cursor' => ['size' => 0, 'inode' => 0]];
    }

    $sameFile = ($cursor['inode'] ?? null) === $current['inode'] && ($cursor['size'] ?? 0) <= $current['size'];
    $offset   = $sameFile ? (int)($cursor['size'] ?? 0) : 0;

    $truncated = false;
    if ($current['size'] - $offset > $maxBytes) {
        $offset    = $current['size'] - $maxBytes;
        $truncated = true;
    }

    $text   = '';
    $length = $current['size'] - $offset;

    if ($length > 0 && ($handle = @fopen($path, 'rb')) !== false) {
        $text = (string)stream_get_contents($handle, $length, $offset);
        fclose($handle);
    }

    $end = strrpos($text, "\n");
    if ($end === false) {
        // No complete line yet: don't advance past it
        return ['text' => '', 'truncated' => $truncated, 'cursor' => ['size' => $offset, 'inode' => $current['inode']]];
    }

    return [
        'text'      => substr($text, 0, $end + 1),
        'truncated' => $truncated,
        'cursor'    => ['size' => $offset + $end + 1, 'inode' => $current['inode']],
    ];
}

/**
 * Entries appended to $path since $cursor that reach $minLevel.
 *
 * @return array{entries: array, truncated: bool, cursor: array{size: int, inode: int}}
 */
function newEntriesSince(string $path, array $cursor, ?string $minLevel, int $maxBytes): array
{
    $chunk   = readSince($path, $cursor, $maxBytes);
    $entries = filterEntries(parseEntries($chunk['text'], $chunk['truncated']), $minLevel);

    return ['entries' => $entries, 'truncated' => $chunk['truncated'], 'cursor' => $chunk['cursor']];
}

/**
 * Number of entries at or above the `badge` level (default 'error') the
 * user hasn't seen yet, per file id.
 *
 * The very first call for a user only records where every file currently
 * ends - existing history doesn't count as "new". Files that appear later
 * (e.g. a new daily log) are counted from their start.
 *
 * This runs on every Panel page, so the result is cached per user for
 * `badgeCache` seconds (default 60, 0 = off) and each changed file is read
 * at most UNSEEN_MAX_BYTES back.
 *
 * @return array<string, int>
 */
function unseenCounts(User $user, array $files): array
{
    $level = kirby()->option('gearsdigital.periscope.badge', 'error');
    if (is_string($level) === false || in_array($level, LEVELS, true) === false) {
        return [];
    }

    $ttl = (int)kirby()->option('gearsdigital.periscope.badgeCache', 60);

    if ($ttl > 0) {
        $cached = readState(countsStateName($user));

        if (is_array($cached['counts'] ?? null) && (int)($cached['at'] ?? 0) > time() - $ttl) {
            return array_intersect_key($cached['counts'], array_flip(array_column($files, 'id')));
        }
    }

    $name        = seenStateName($user);
    $state       = readState($name);
    $initialized = $state !== null;
    $state     ??= [];
    $counts      = [];

    foreach ($files as $file) {
        $path   = $file['path'];
        $cursor = $state[$path] ?? null;

        if ($initialized === false) {
            if (($current = fileCursor($path)) !== null) {
                $state[$path] = $current;
            }
            continue;
        }

        $current = fileCursor($path);
        if ($current === null || $current === $cursor || isGzip($path)) {
            continue;
        }

        $new   = newEntriesSince($path, $cursor ?? [], stricterLevel($file['minLevel'] ?? null, $level), UNSEEN_MAX_BYTES);
        $count = count($new['entries']);

        if ($count > 0) {
            $counts[$file['id']] = $count;
        }
    }

    if ($initialized === false) {
        writeState($name, $state);
    }

    if ($ttl > 0) {
        writeState(countsStateName($user), ['at' => time(), 'counts' => $counts]);
    }

    return $counts;
}

/**
 * Records that the user has seen the file as it is now.
 */
function markSeen(User $user, array $file): void
{
    $name  = seenStateName($user);
    $state = readState($name) ?? [];

    $current = fileCursor($file['path']);
    if ($current === null || ($state[$file['path']] ?? null) === $current) {
        return;
    }

    $state[$file['path']] = $current;
    writeState($name, $state);

    // The cached counts still include this file
    @unlink(stateRoot() . '/' . countsStateName($user) . '.json');
}

/**
 * Sends new entries of all configured files via the channels in the
 * `notify` option. Meant to run from cron (`kirby periscope:notify`).
 *
 * The first run only records where every file currently ends. Cursors are
 * advanced only after every channel succeeded, so a failed send is retried
 * on the next run instead of losing entries.
 *
 * @return array{files: int, entries: int}
 */
function runNotify(): array
{
    $config = kirby()->option('gearsdigital.periscope.notify');

    if (is_array($config) === false || (empty($config['email']) && empty($config['webhook']))) {
        throw new InvalidArgumentException('No notification channel configured. Set `gearsdigital.periscope.notify.email` and/or `gearsdigital.periscope.notify.webhook`.');
    }

    $level = $config['minLevel'] ?? 'error';
    if (in_array($level, LEVELS, true) === false) {
        throw new InvalidArgumentException('Invalid `gearsdigital.periscope.notify.minLevel`: ' . $level);
    }

    $only        = isset($config['files']) ? (array)$config['files'] : null;
    $state       = readState('notify');
    $initialized = $state !== null;
    $next        = [];
    $report      = [];

    foreach (configuredFiles() as $file) {
        if (($only !== null && in_array($file['id'], $only, true) === false) || isGzip($file['path'])) {
            continue;
        }

        $path = $file['path'];

        if ($initialized === false) {
            if (($current = fileCursor($path)) !== null) {
                $next[$path] = $current;
            }
            continue;
        }

        $new         = newEntriesSince($path, $state[$path] ?? [], stricterLevel($file['minLevel'], $level), MAX_WINDOW);
        $next[$path] = $new['cursor'];

        if ($new['entries'] !== []) {
            $report[] = ['file' => $file, 'entries' => $new['entries'], 'truncated' => $new['truncated']];
        }
    }

    if ($report !== []) {
        sendNotification($config, $report);
    }

    if (writeState('notify', $next) === false) {
        throw new Exception('Could not write notification state to ' . stateRoot());
    }

    return [
        'files'   => count($report),
        'entries' => array_sum(array_map(fn (array $item) => count($item['entries']), $report)),
    ];
}

/**
 * Entries listed per file in a notification; the rest is summarized.
 */
const NOTIFY_MAX_ENTRIES = 20;

/**
 * Longest entry text in a notification.
 */
const NOTIFY_MAX_LENGTH = 2000;

/**
 * @param array<int, array{file: array, entries: array, truncated: bool}> $report
 */
function sendNotification(array $config, array $report): void
{
    $site  = kirby()->site()->title()->value() ?: kirby()->url();
    $total = array_sum(array_map(fn (array $item) => count($item['entries']), $report));
    $body  = notificationText($report, $total, (string)$site);

    if (empty($config['email']) === false) {
        $email = $config['email'];

        if (empty($email['from']) || empty($email['to'])) {
            throw new InvalidArgumentException('`gearsdigital.periscope.notify.email` needs `from` and `to`.');
        }

        kirby()->email([
            'from'    => $email['from'],
            'to'      => $email['to'],
            'subject' => $email['subject'] ?? sprintf('[%s] %d new log %s', $site, $total, $total === 1 ? 'entry' : 'entries'),
            'body'    => $body,
        ]);
    }

    if (empty($config['webhook']) === false) {
        $entries = [];
        foreach ($report as $item) {
            foreach (array_slice($item['entries'], -NOTIFY_MAX_ENTRIES) as $entry) {
                $entries[] = [
                    'file'  => $item['file']['id'],
                    'label' => $item['file']['label'],
                    'level' => $entry['level'],
                    'time'  => $entry['time'] !== null ? date('c', $entry['time']) : null,
                    'raw'   => mb_strimwidth($entry['raw'], 0, NOTIFY_MAX_LENGTH, '…'),
                ];
            }
        }

        // `text` makes the payload work as-is with Slack/Mattermost/Rocket.Chat incoming webhooks.
        $payload  = json_encode(['text' => $body, 'site' => (string)$site, 'total' => $total, 'entries' => $entries], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $response = Remote::request((string)$config['webhook'], [
            'method'  => 'POST',
            'headers' => ['Content-Type' => 'application/json'],
            'data'    => $payload,
        ]);

        $code = $response->code();
        if ($code === null || $code < 200 || $code >= 300) {
            throw new Exception('Webhook request failed with HTTP status ' . ($code ?? 'none'));
        }
    }
}

function notificationText(array $report, int $total, string $site): string
{
    $lines = [sprintf('%d new log %s on %s', $total, $total === 1 ? 'entry' : 'entries', $site), ''];

    foreach ($report as $item) {
        $count   = count($item['entries']);
        $lines[] = '== ' . $item['file']['label'] . ' (' . $count . ') ==';

        if ($count > NOTIFY_MAX_ENTRIES || $item['truncated']) {
            $lines[] = '(older entries omitted, showing the newest ' . min($count, NOTIFY_MAX_ENTRIES) . ')';
        }

        foreach (array_slice($item['entries'], -NOTIFY_MAX_ENTRIES) as $entry) {
            $lines[] = mb_strimwidth($entry['raw'], 0, NOTIFY_MAX_LENGTH, '…');
        }

        $lines[] = '';
    }

    return implode("\n", $lines);
}
