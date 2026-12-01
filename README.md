# Kirby Periscope

A configurable log file viewer for the Kirby Panel. Gives editors and
developers a "Logs" menu item that tails one or more log files straight in
the browser. No SSH, no FTP client, no tailing logs on a server console.

![periscope-banner.webp](media/periscope-banner.webp)

## Contents

- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
  - [Files](#files)
  - [Folders](#folders)
  - [Minimum log level](#minimum-log-level)
  - [Options reference](#options-reference)
- [Features](#features)
- [Supported log formats](#supported-log-formats)
- [Permissions](#permissions)
- [Clearing log files](#clearing-log-files)
- [Unseen errors](#unseen-errors)
- [Notifications](#notifications)
- [CLI commands](#cli-commands)
- [Security](#security)
- [Development](#development)
- [License](#license)

## Requirements

- Kirby CMS 6 (for Kirby 4 and 5, use the 1.x releases)
- PHP >= 8.3

## Installation

### Composer

```bash
composer require gearsdigital/periscope-for-kirby
```

### Manual

Download and copy this repository to `/site/plugins/periscope-for-kirby`.

## Configuration

```php
// config/config.php
return [
    'gearsdigital.periscope' => [
        'files' => [
            ['label' => 'PHP Errors', 'path' => '/var/log/php_errorlog'],
            ['label' => 'Spam Guard', 'path' => '/var/log/spam.log', 'minLevel' => 'warning'],
        ],
        'folders' => [
            [
                'label'    => 'Kirbylog',
                'path'     => fn () => kirby()->root('logs'),
                'pattern'  => '*.log',
                'minLevel' => 'warning',
            ],
        ],
        'minLevel' => 'error',
    ],
];
```

### Files

Each entry in `files` adds one selectable log file to the panel. Besides
`label` and `path`, every entry (in `files` and `folders`) accepts
`minLevel`, `roles` (see [Permissions](#permissions)) and `clearable` (see
[Clearing log files](#clearing-log-files)). An optional `id` pins the id used
in URLs; by default it's the slug of the label. `path` can
be a string or a closure: use a closure when the path depends on `kirby()`
(which isn't ready yet while `config.php` is being loaded, same caveat as
[`johannschopplich/kirbylog`](https://github.com/johannschopplich/kirbylog)).

### Folders

Instead of listing single files, point at a whole folder, handy for daily
rotating logs (e.g. `johannschopplich/kirbylog` writes one file per day).
Every file in the folder matching `pattern` (glob, default `*.log`) becomes
its own selectable entry, labelled `<label> – <filename>`, newest first. The
folder is re-scanned on every request, so a new day's file shows up without
a restart.

`pattern` is passed straight to PHP's [`glob()`](https://www.php.net/glob),
so standard glob syntax works. `{a,b}` brace expansion is supported too
(`GLOB_BRACE` is only enabled when the pattern actually contains `{`, since
it isn't reliably available on every platform):

| Pattern | Matches |
|---------|---------|
| `*.log` | All `.log` files (default) |
| `kirby-*.log` | Only files starting with `kirby-`, e.g. `kirby-2026-09-08.log` |
| `access.log*` | `access.log`, `access.log.1`, `access.log.gz`, ... |
| `[0-9]*.log` | Files starting with a digit |
| `202?-*.log` | `?` matches a single character, e.g. `2026-01.log` |
| `*.{log,txt}` | Multiple extensions, e.g. `.log` and `.txt` |

### Minimum log level

`minLevel` discards entries below the given severity **on the server**,
before they're counted or paginated. It's not just a UI filter: the browser
never receives them. Set it globally or per file/folder. Values, from most
to least severe: `critical`, `error`, `warning`, `notice`, `info`, `debug`.
`null` (default) disables the filter.

### Options reference

| Option | Default | Description |
|--------|---------|--------------|
| `files` | `[]` | List of `{label, path, id?, minLevel?, roles?, clearable?}` entries, one per log file |
| `folders` | `[]` | List of `{label, path, pattern?, minLevel?, roles?, clearable?}` entries, one per log folder |
| `defaultEntries` | `200` | Entries loaded per page on first load |
| `maxEntries` | `2000` | Hard upper bound for `defaultEntries` and the panel's page-size selector |
| `minLevel` | `null` | Global minimum log level (see above), overridable per file/folder |
| `clearable` | `false` | Allow clearing log files from the panel, overridable per file/folder |
| `badge` | `'error'` | Minimum level counted as an unseen error in the menu, `false` to disable |
| `badgeCache` | `60` | Seconds the unseen counts are cached per user, `0` to disable the cache |
| `notify` | `null` | Notification channels for `kirby periscope:notify` (see [Notifications](#notifications)) |
| `stateRoot` | `site/cache/periscope` | Where unseen/notification cursors are stored (string or closure) |

Example for an environment-specific config file (e.g. `site/config/config.example.com.php`)
using every option:

```php
// site/config/config.example.com.php
return [
    'gearsdigital.periscope' => [
        'files' => [
            ['label' => 'PHP Errors', 'path' => '/var/log/php_errorlog'],
            ['label' => 'Spam Guard', 'path' => '/var/log/spam.log', 'minLevel' => 'warning'],
        ],
        'folders' => [
            [
                'label'    => 'Server-Logs',
                'path'     => fn () => '/home/log',
                'pattern'  => '*.log',
                'minLevel' => 'warning',
            ],
        ],
        'defaultEntries' => 200,
        'maxEntries'     => 2000,
        'minLevel'       => 'error',
    ],
];
```

## Features

- Multi-line entries (e.g. embedded JSON stack traces) are parsed as a
  single entry instead of being cut off at an arbitrary line count.
- Level-aware styling and filter pills (critical/error/warning/notice/info/debug).
- Search across the whole file (server-side, case-insensitive), not only the
  loaded entries.
- Time range filter (last hour, 24 hours, 7 or 30 days), shown for logs
  with timestamps. Entries without a recognizable timestamp never match it.
- Entries grouped by day, with relative times ("5 minutes ago"); hover for
  the exact time.
- JSON Lines logs: the message is shown as the headline, the full
  pretty-printed object as collapsible details.
- Gzip-compressed (rotated) files are read transparently.
- Deep links: copy a link to a single entry and share it. Opening the link
  selects the file, loads older pages until the entry is found and
  highlights it. The view also accepts `?file=…&q=…&level=…`.
- Copy a single entry, or all currently visible entries, to the clipboard.
- Download the raw log file.
- Optional auto-refresh (10s).
- Pagination that reads from the end of the file backwards, without loading
  the whole file into memory.
- Panel UI translated into German, English, French, Dutch and Polish
  (follows the Panel's language setting automatically).

## Supported log formats

Entries are split on header lines, so multi-line entries (stack traces,
embedded JSON) stay together. Recognized:

| Format | Example |
|--------|---------|
| Monolog / Kirby logs | `[2026-01-08 15:22:26] app.ERROR: …` |
| PHP `error_log` | `[08-Jan-2026 15:22:26 UTC] PHP Warning: …` |
| Apache error log | `[Wed Jan 08 15:22:26.123456 2026] [core:error] …` |
| nginx error log | `2026/01/08 15:22:26 [error] 12#0: …` |
| ISO timestamps (Python, many frameworks) | `2026-01-08 15:22:26,123 ERROR …` |
| Access logs | `127.0.0.1 - - [08/Jan/2026:15:22:26 +0000] "GET / …"` |
| JSON Lines | `{"message":"…","level_name":"ERROR","datetime":"…"}` |
| logfmt | `time=… level=error msg="…"` |

Levels are taken from the format's own level field first (e.g. Monolog's
`channel.LEVEL:`, `PHP Deprecated:`, `[core:error]`, JSON `level`/
`level_name`/`severity`, numeric Monolog/pino/syslog levels), and only then
from the leftmost standalone keyword. So `INFO: no errors found` is info, not
error. PHP deprecations and strict-standards messages count as `notice`.

Timestamps without a timezone are interpreted in PHP's default timezone
(`date.timezone`). If the writing process uses another timezone, relative
times and the time range filter are off by that difference.

## Permissions

- The log viewer is a Kirby panel area, so the standard area permission
  applies. To hide it from a role, set this in the role's blueprint:

  ```yaml
  # site/blueprints/users/editor.yml
  permissions:
    access:
      log-viewer: false
  ```

  The permission is checked for the menu, the view **and** every API route
  (entries, download, clear).
- Restrict single files or folders to certain roles with `roles`. Admins
  always have access:

  ```php
  ['label' => 'Server', 'path' => '/var/log/apache2/error.log', 'roles' => ['developer']],
  ```

  Files a user may not see don't show up in the panel and can't be fetched
  through the API.

## Clearing log files

Clearing (truncating) is off by default. Two things are needed:

1. The file is marked as clearable, either globally (`'clearable' => true`) or
   per file/folder entry.
2. The user's role has the plugin permission `gearsdigital.periscope.clear`.
   Admins always have it; enable it for other roles in their blueprint:

   ```yaml
   permissions:
     gearsdigital.periscope:
       clear: true
   ```

The file is truncated in place, so ownership and permissions stay unchanged.
Processes that write with `O_APPEND` (PHP, Monolog, most loggers) continue at
the new end. Gzip-compressed and non-writable files can't be cleared. The
panel asks for confirmation; there is no undo, so download the file first if
you need it.

## Unseen errors

The menu item shows how many new entries at or above the `badge` level
(default `error`) were written since the current user last opened each file,
e.g. `Logs (3)`. The file selector shows the count per file. The first visit
only records where each file ends, so existing history doesn't count. Files
that appear later (like a new daily log) are counted from their start. Set
`'badge' => false` to disable the counter.

The counter runs on every Panel page, so it's kept cheap: the counts are
cached per user for `badgeCache` seconds (default 60), and each changed
file is read at most 256 KB back. New errors can therefore take up to a
minute to show up, and with more new data than that, only the newest
256 KB are counted. Opening a file resets its count right away.

## Notifications

`kirby periscope:notify` sends new entries by email and/or webhook. Run it
from cron:

```bash
* * * * * cd /path/to/site && vendor/bin/kirby periscope:notify
```

```php
'gearsdigital.periscope' => [
    'notify' => [
        'minLevel' => 'error',            // default 'error'
        'files'    => ['php-errors'],     // optional: only these file ids
        'email'    => [
            'from'    => 'logs@example.com',
            'to'      => 'dev@example.com',
            'subject' => 'New errors',    // optional
        ],
        'webhook'  => 'https://hooks.slack.com/services/…',
    ],
],
```

- Email uses Kirby's email setup (`email.transport` option).
- The webhook gets a JSON `POST` with `text` (works as-is with Slack,
  Mattermost and Rocket.Chat incoming webhooks), `site`, `total` and
  `entries`.
- The first run only records where every file ends. Later runs send what
  was added since. If sending fails, the cursors aren't advanced, so the
  next run tries again. Delivery is at-least-once: if only one of two
  channels fails, the other one receives those entries again on the retry.
- The command prints nothing when there was nothing to send, so cron only
  mails you its output when entries were sent or sending failed. Some Kirby
  CLI versions (e.g. 1.7) exit with code 0 even on errors, so don't rely on
  the exit code.
- At most 20 entries per file are listed, each cut to 2000 characters.

## CLI commands

With the [Kirby CLI](https://github.com/getkirby/cli) installed:

```bash
kirby periscope:list                         # configured files and their ids
kirby periscope:tail php-errors -n 50        # newest 50 entries
kirby periscope:tail php-errors -l error -s "Undefined" -f   # filter, then follow
kirby periscope:notify                       # see Notifications
```

The CLI runs as the server user, so panel role restrictions don't apply.

## Security

The panel frontend only ever sends a file `id`, never a path. The actual
path always comes from the server-side config, filtered by what the
current user may see. This rules out arbitrary file reads via the panel API,
regardless of what a client sends. All API routes check the
`access.log-viewer` area permission and per-file `roles`.

## Development

```bash
# Development with watch mode
npm run dev

# Production build
npm run build
```

## License

[MIT](LICENSE)
