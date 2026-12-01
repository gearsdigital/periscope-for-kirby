<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
// Registers the plugin (options, permissions, commands) and loads lib/*.php
require_once __DIR__ . '/../index.php';

// Kirby registers Whoops per App instance; PHPUnit flags leftover handlers as risky.
Kirby\Cms\App::$enableWhoops = false;

new Kirby\Cms\App([
    'roots' => [
        'index'   => dirname(__DIR__),
        'content' => __DIR__ . '/fixtures/content',
    ],
]);
