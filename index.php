<?php

namespace Gearsdigital\Periscope;

use Kirby\Cms\App as Kirby;
use Kirby\Exception\Exception;
use Kirby\Exception\NotFoundException;
use Kirby\Exception\PermissionException;
use Kirby\Http\Response;
use Kirby\Toolkit\Str;

require_once __DIR__ . '/lib/helpers.php';
require_once __DIR__ . '/lib/alerts.php';

/**
 * Custom panel view ("Logs" menu item) that displays log files defined via
 * config. See README.md for all options.
 *
 * Important for security: the frontend only ever sends an `id`, never a
 * path. The actual path comes exclusively from the server config, filtered
 * by what the current user may see (see accessibleFiles() and
 * resolveFile() in lib/helpers.php) - so arbitrary file reads via the
 * panel API are ruled out.
 *
 * Log entries are split into individual entries server-side (see
 * parseEntries() in lib/helpers.php), rather than cut off by physical line
 * count. Monolog & co. write multi-line entries (e.g. embedded JSON); a
 * plain "last N lines" would cut such entries off mid-way and render them
 * broken.
 */
Kirby::plugin('gearsdigital/periscope', [
    'translations' => [
        'de' => require __DIR__ . '/translations/de.php',
        'en' => require __DIR__ . '/translations/en.php',
        'fr' => require __DIR__ . '/translations/fr.php',
        'nl' => require __DIR__ . '/translations/nl.php',
        'pl' => require __DIR__ . '/translations/pl.php',
    ],

    'options' => [
        'files'          => [],
        'folders'        => [],
        'defaultEntries' => 200,
        'maxEntries'     => 2000,
        'minLevel'       => null,
        'badge'          => 'error',
        'badgeCache'     => 60,
        'clearable'      => false,
        'notify'         => null,
        'stateRoot'      => null,
    ],

    // Plugin permission `gearsdigital.periscope.clear` - off for every role
    // except admins, enable per role in its blueprint.
    'permissions' => [
        'clear' => false,
    ],

    'commands' => require __DIR__ . '/lib/commands.php',

    'areas' => [
        'log-viewer' => function () {
            return [
                'label' => t('periscope.logs', 'Logs'),
                'icon'  => 'terminal',
                // Appends the number of unseen errors to the menu label. A
                // failure here must never break the Panel, so it falls back
                // to the plain menu item.
                'menu'  => function () {
                    try {
                        $user  = kirby()->user();
                        $total = $user !== null ? array_sum(unseenCounts($user, accessibleFiles($user))) : 0;
                    } catch (\Throwable) {
                        $total = 0;
                    }

                    if ($total === 0) {
                        return true;
                    }

                    return [
                        'text'  => t('periscope.logs', 'Logs') . ' (' . ($total > 99 ? '99+' : $total) . ')',
                        'title' => str_replace('{count}', (string)$total, t('periscope.unseenErrors', '{count} new errors')),
                    ];
                },
                'link'  => 'log-viewer',
                'views' => [
                    [
                        'pattern' => 'log-viewer',
                        'action'  => function () {
                            $user  = kirby()->user();
                            $files = accessibleFiles($user);

                            try {
                                $unseen = $user !== null ? unseenCounts($user, $files) : [];
                            } catch (\Throwable) {
                                $unseen = [];
                            }

                            // Deep link (?file=…&entry=…&q=…&level=…), validated
                            // here so the client only gets values it can use.
                            $file  = get('file');
                            $entry = get('entry');
                            $level = get('level');
                            $query = get('q');

                            return [
                                'component' => 'k-periscope-view',
                                'title'     => t('periscope.logs', 'Logs'),
                                'props'     => [
                                    'files' => array_map(
                                        fn (array $file) => [
                                            'id'     => $file['id'],
                                            'label'  => $file['label'],
                                            'unseen' => $unseen[$file['id']] ?? 0,
                                        ],
                                        $files
                                    ),
                                    'defaultEntries' => (int)kirby()->option('gearsdigital.periscope.defaultEntries', 200),
                                    'initial'        => [
                                        'file'  => is_string($file) && in_array($file, array_column($files, 'id'), true) ? $file : null,
                                        'entry' => is_string($entry) && preg_match('/^[a-f0-9]{16}$/', $entry) ? $entry : null,
                                        'level' => is_string($level) && in_array($level, LEVELS, true) ? $level : null,
                                        'q'     => is_string($query) ? mb_substr($query, 0, 200) : '',
                                    ],
                                ],
                            ];
                        },
                    ],
                ],
            ];
        },
    ],

    'api' => [
        'routes' => [
            [
                // No 'auth' via the standard API authentication: that also
                // enforces an X-CSRF header on top of the session, which a
                // plain browser download link (<a href> instead of the
                // panel's $api fetch) can't send. The session-based check
                // below is the same access check as the other routes, just
                // without the CSRF requirement, as is common for real file
                // downloads (cf. login.php/system.php in Kirby core).
                'pattern' => 'log-viewer/files/(:any)/download',
                'method'  => 'GET',
                'auth'    => false,
                'action'  => function (string $id) {
                    $user = kirby()->user();
                    if (canAccessLogs($user) === false) {
                        throw new PermissionException(t('periscope.accessDenied', 'Access denied.'));
                    }

                    $file = resolveFile($id, accessibleFiles($user));
                    $path = $file['path'];

                    if (is_file($path) === false || is_readable($path) === false) {
                        throw new NotFoundException(t('periscope.fileNotAvailable', 'Log file not available.'));
                    }

                    $filename = Str::slug($file['label']) . '-' . basename($path);

                    return Response::download($path, $filename);
                },
            ],
            [
                'pattern' => 'log-viewer/files/(:any)/clear',
                'method'  => 'POST',
                'action'  => function (string $id) {
                    $user = kirby()->user();
                    if (canAccessLogs($user) === false) {
                        throw new PermissionException(t('periscope.accessDenied', 'Access denied.'));
                    }

                    $file = resolveFile($id, accessibleFiles($user));

                    if (canClear($file, $user) === false) {
                        throw new PermissionException(t('periscope.notClearable', 'This log file cannot be cleared.'));
                    }

                    if (clearFile($file['path']) === false) {
                        throw new Exception(t('periscope.clearFailed', 'The log file could not be cleared.'));
                    }

                    markSeen($user, $file);

                    return ['status' => 'ok'];
                },
            ],
            [
                'pattern' => 'log-viewer/files/(:any)',
                'method'  => 'GET',
                'action'  => function (string $id) {
                    $user = kirby()->user();
                    if (canAccessLogs($user) === false) {
                        throw new PermissionException(t('periscope.accessDenied', 'Access denied.'));
                    }

                    $file = resolveFile($id, accessibleFiles($user));
                    $path = $file['path'];

                    clearstatcache(true, $path);
                    $exists   = is_file($path);
                    $readable = $exists && is_readable($path);
                    $limit    = clampEntries((int)get('limit', kirby()->option('gearsdigital.periscope.defaultEntries', 200)));
                    // Raw text of the oldest entry the client already has, or
                    // null for the newest window (see readEntries()).
                    $before   = get('before');
                    $before   = is_string($before) ? $before : null;
                    $minLevel = $file['minLevel'] ?? kirby()->option('gearsdigital.periscope.minLevel');
                    $query    = trim((string)get('q', ''));
                    $query    = $query === '' ? null : mb_substr($query, 0, 200);
                    $period   = (int)get('period', 0);
                    $since    = $period > 0 ? time() - $period : null;

                    $result = ['entries' => [], 'hasMore' => false];

                    if ($readable) {
                        $result = readEntries($path, $limit, $before, $minLevel, $query, $since);

                        // Opening a file (not paging back) counts as having seen it.
                        if ($before === null) {
                            try {
                                markSeen($user, $file);
                            } catch (\Throwable) {
                                // The unseen counter is a convenience - never fail the request for it.
                            }
                        }
                    }

                    return [
                        'id'        => $file['id'],
                        'label'     => $file['label'],
                        'exists'    => $exists,
                        'readable'  => $readable,
                        'modified'  => $exists ? date('c', filemtime($path)) : null,
                        'size'      => $exists ? filesize($path) : null,
                        'minLevel'  => $minLevel,
                        'clearable' => canClear($file, $user),
                        'entries'   => array_map(presentEntry(...), $result['entries']),
                        'hasMore'   => $result['hasMore'],
                    ];
                },
            ],
        ],
    ],
]);
