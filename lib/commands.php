<?php

declare(strict_types=1);

namespace Gearsdigital\Periscope;

/**
 * Commands for the Kirby CLI (https://github.com/getkirby/cli).
 * The CLI runs as the server user, so every configured file is available -
 * the Panel's role restrictions don't apply here.
 */
return [
    'periscope:list' => [
        'description' => 'Lists all configured log files',
        'args'        => [],
        'command'     => static function ($cli): void {
            $files = configuredFiles();

            if ($files === []) {
                $cli->out('No log files configured.');
                return;
            }

            foreach ($files as $file) {
                $cursor = fileCursor($file['path']);
                $cli->out(sprintf(
                    '%s  %s  %s',
                    $file['id'],
                    $file['label'],
                    $cursor === null ? '(missing)' : '(' . number_format($cursor['size']) . ' bytes)'
                ));
            }
        },
    ],

    'periscope:tail' => [
        'description' => 'Prints the newest entries of a log file',
        'args'        => [
            'file' => [
                'description' => 'File id (see periscope:list)',
                'required'    => true,
            ],
            'entries' => [
                'prefix'       => 'n',
                'longPrefix'   => 'entries',
                'description'  => 'Number of entries (default 20)',
                'castTo'       => 'int',
                'defaultValue' => 20,
            ],
            'level' => [
                'prefix'      => 'l',
                'longPrefix'  => 'level',
                'description' => 'Minimum level: critical, error, warning, notice, info, debug',
            ],
            'search' => [
                'prefix'      => 's',
                'longPrefix'  => 'search',
                'description' => 'Only entries containing this text',
            ],
            'follow' => [
                'prefix'      => 'f',
                'longPrefix'  => 'follow',
                'description' => 'Keep printing new entries as they are written',
                'noValue'     => true,
            ],
        ],
        'command' => static function ($cli): void {
            $file  = resolveFile((string)$cli->arg('file'));
            $level = $cli->arg('level') ?: null;
            $query = $cli->arg('search') ?: null;

            if ($level !== null && in_array($level, LEVELS, true) === false) {
                throw new \InvalidArgumentException('Invalid level: ' . $level);
            }

            if (is_file($file['path']) === false || is_readable($file['path']) === false) {
                throw new \RuntimeException('Log file not available: ' . $file['path']);
            }

            $minLevel = stricterLevel($file['minLevel'], $level);
            $limit    = max(1, (int)($cli->arg('entries') ?: 20));
            $cursor   = fileCursor($file['path']);
            $result   = readEntries($file['path'], $limit, null, $minLevel, $query);

            foreach ($result['entries'] as $entry) {
                $cli->out($entry['raw']);
            }

            if ($cli->arg('follow') !== true || isGzip($file['path'])) {
                return;
            }

            while (true) {
                sleep(1);
                $new    = newEntriesSince($file['path'], $cursor ?? [], $minLevel, MAX_WINDOW);
                $cursor = $new['cursor'];

                foreach (filterEntries($new['entries'], null, $query) as $entry) {
                    $cli->out($entry['raw']);
                }
            }
        },
    ],

    'periscope:notify' => [
        'description' => 'Sends new log entries via the configured notification channels (run from cron)',
        'args'        => [],
        'command'     => static function ($cli): void {
            $result = runNotify();

            // Silent when nothing was sent: cron mails any output, so a
            // per-minute job would otherwise mail every minute.
            if ($result['entries'] > 0) {
                $cli->out(sprintf(
                    'Sent %d new %s from %d %s.',
                    $result['entries'],
                    $result['entries'] === 1 ? 'entry' : 'entries',
                    $result['files'],
                    $result['files'] === 1 ? 'file' : 'files'
                ));
            }
        },
    ],
];
