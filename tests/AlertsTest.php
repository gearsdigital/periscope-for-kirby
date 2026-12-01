<?php

declare(strict_types=1);

namespace Gearsdigital\Periscope;

use Kirby\Email\Email;

final class AlertsTest extends \KirbyTestCase
{
    private string $dir;
    private string $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = $this->tempDir();
        $this->log = $this->dir . '/app.log';
        file_put_contents($this->log, "[2026-01-08 10:00:00] app.ERROR: old\n");

        Email::$debug  = true;
        Email::$emails = [];
    }

    protected function tearDown(): void
    {
        Email::$debug  = false;
        Email::$emails = [];
        parent::tearDown();
    }

    private function app(array $options = []): \Kirby\Cms\App
    {
        return $this->kirbyWithUsers([
            'gearsdigital.periscope.files'     => [['label' => 'App', 'path' => $this->log]],
            'gearsdigital.periscope.stateRoot'  => $this->dir . '/state',
            'gearsdigital.periscope.badgeCache' => 0,
            ...$options,
        ]);
    }

    private function append(string $text): void
    {
        file_put_contents($this->log, $text, FILE_APPEND);
    }

    public function testReadSinceReturnsOnlyCompleteNewLines(): void
    {
        $cursor = fileCursor($this->log);
        $this->append("[x] new\n[x] partial");

        $chunk = readSince($this->log, $cursor, 1_000_000);

        $this->assertSame("[x] new\n", $chunk['text']);
        $this->assertSame($cursor['size'] + 8, $chunk['cursor']['size']);

        $this->append(" done\n");
        $this->assertSame("[x] partial done\n", readSince($this->log, $chunk['cursor'], 1_000_000)['text']);
    }

    public function testReadSinceStartsOverAfterTruncationOrRotation(): void
    {
        $cursor = fileCursor($this->log);

        file_put_contents($this->log, "[x] after clear\n");
        $this->assertSame("[x] after clear\n", readSince($this->log, $cursor, 1_000_000)['text']);

        rename($this->log, $this->log . '.1');
        file_put_contents($this->log, "[x] rotated, much longer than the old file ...\n");
        $this->assertStringStartsWith('[x] rotated', readSince($this->log, fileCursor($this->log . '.1'), 1_000_000)['text']);
    }

    public function testReadSinceKeepsOnlyTheNewestMaxBytes(): void
    {
        $cursor = fileCursor($this->log);
        $this->append(str_repeat("[x] line\n", 100));

        $chunk = readSince($this->log, $cursor, 50);

        $this->assertTrue($chunk['truncated']);
        $this->assertLessThanOrEqual(50, strlen($chunk['text']));
        $this->assertSame(fileCursor($this->log)['size'], $chunk['cursor']['size']);
    }

    public function testUnseenCountsBaselineThenCountsNewErrorsUntilSeen(): void
    {
        $app   = $this->app();
        $user  = $app->user('editor@example.com');
        $files = accessibleFiles($user);

        // First call: existing history isn't "new"
        $this->assertSame([], unseenCounts($user, $files));

        $this->append("[2026-01-08 10:00:01] app.ERROR: one\n[2026-01-08 10:00:02] app.INFO: fine\n[2026-01-08 10:00:03] app.CRITICAL: two\n");
        $this->assertSame(['app' => 2], unseenCounts($user, $files));

        // Per user
        $this->assertSame([], unseenCounts($app->user('admin@example.com'), $files));

        markSeen($user, $files[0]);
        $this->assertSame([], unseenCounts($user, $files));
    }

    public function testUnseenCountsRespectsBadgeLevelAndCanBeDisabled(): void
    {
        $app   = $this->app(['gearsdigital.periscope.badge' => 'critical']);
        $user  = $app->user('editor@example.com');
        $files = accessibleFiles($user);

        unseenCounts($user, $files);
        $this->append("[x] app.ERROR: one\n[x] app.CRITICAL: two\n");
        $this->assertSame(['app' => 1], unseenCounts($user, $files));

        $this->app(['gearsdigital.periscope.badge' => false]);
        $this->assertSame([], unseenCounts($user, $files));
    }

    public function testUnseenCountsCountsFilesThatAppearLaterFromTheStart(): void
    {
        $app  = $this->app(['gearsdigital.periscope.folders' => [['label' => 'Daily', 'path' => $this->dir]]]);
        $user = $app->user('editor@example.com');

        unseenCounts($user, accessibleFiles($user));
        file_put_contents($this->dir . '/new.log', "[x] app.ERROR: fresh\n");

        $counts = unseenCounts($user, accessibleFiles($user));

        $this->assertSame(1, $counts['daily-new-log']);
    }

    public function testUnseenCountsAreCachedPerUserUntilSeen(): void
    {
        $app   = $this->app(['gearsdigital.periscope.badgeCache' => 60]);
        $user  = $app->user('editor@example.com');
        $files = accessibleFiles($user);

        unseenCounts($user, $files);
        $this->append("[x] app.ERROR: one\n");
        // Cached from the first call: the new error isn't counted yet
        $this->assertSame([], unseenCounts($user, $files));

        // Seeing a file drops the cache
        markSeen($user, $files[0]);
        $this->append("[x] app.ERROR: two\n");
        $this->assertSame(['app' => 1], unseenCounts($user, $files));
        $this->assertSame(['app' => 1], unseenCounts($user, $files));

        // Other users have their own cache
        unseenCounts($app->user('admin@example.com'), $files);
        $this->append("[x] app.ERROR: three\n");
        $this->assertSame(['app' => 1], unseenCounts($user, $files));
    }

    public function testUnseenCountsReadAtMostTheNewestPartOfAFile(): void
    {
        $app   = $this->app();
        $user  = $app->user('editor@example.com');
        $files = accessibleFiles($user);

        unseenCounts($user, $files);
        $line = "[x] app.ERROR: " . str_repeat('x', 85) . "\n";
        $this->append(str_repeat($line, 5000)); // ~500 KB, twice the limit

        $count = unseenCounts($user, $files)['app'];
        $max   = intdiv(UNSEEN_MAX_BYTES, strlen($line));

        // Only the newest UNSEEN_MAX_BYTES are parsed; the cut-off first line is dropped
        $this->assertLessThanOrEqual($max, $count);
        $this->assertGreaterThanOrEqual($max - 1, $count);
    }

    public function testNotifyRequiresAChannel(): void
    {
        $this->app(['gearsdigital.periscope.notify' => ['minLevel' => 'error']]);

        $this->expectException(\Kirby\Exception\InvalidArgumentException::class);

        runNotify();
    }

    public function testNotifyBaselinesFirstThenSendsOnlyNewEntriesOnce(): void
    {
        $this->app(['gearsdigital.periscope.notify' => [
            'email' => ['from' => 'logs@example.com', 'to' => 'dev@example.com'],
        ]]);

        $this->assertSame(['files' => 0, 'entries' => 0], runNotify());
        $this->assertSame([], Email::$emails);

        $this->append("[x] app.INFO: ignored\n[x] app.ERROR: boom\n");

        $this->assertSame(['files' => 1, 'entries' => 1], runNotify());
        $this->assertCount(1, Email::$emails);
        $email = Email::$emails[0];
        $this->assertSame('dev@example.com', array_key_first($email->to()));
        $this->assertStringContainsString('app.ERROR: boom', $email->body()->text());
        $this->assertStringNotContainsString('ignored', $email->body()->text());

        // Nothing new: nothing sent
        $this->assertSame(['files' => 0, 'entries' => 0], runNotify());
        $this->assertCount(1, Email::$emails);
    }

    public function testNotifyKeepsStateWhenSendingFails(): void
    {
        $this->app(['gearsdigital.periscope.notify' => ['email' => ['from' => 'logs@example.com', 'to' => 'dev@example.com']]]);
        runNotify();
        $this->append("[x] app.ERROR: boom\n");

        // Missing `to`: sending throws, the cursor must not advance
        $this->app(['gearsdigital.periscope.notify' => ['email' => ['from' => 'logs@example.com', 'to' => '']]]);
        try {
            runNotify();
            $this->fail('Expected an exception');
        } catch (\Kirby\Exception\InvalidArgumentException) {
        }

        $this->app(['gearsdigital.periscope.notify' => ['email' => ['from' => 'logs@example.com', 'to' => 'dev@example.com']]]);
        $this->assertSame(['files' => 1, 'entries' => 1], runNotify());
    }

    public function testNotificationTextLimitsEntries(): void
    {
        $entries = array_fill(0, 25, ['level' => 'error', 'raw' => 'boom', 'time' => null]);
        $text    = notificationText([['file' => ['id' => 'app', 'label' => 'App'], 'entries' => $entries, 'truncated' => false]], 25, 'Site');

        $this->assertStringContainsString('25 new log entries on Site', $text);
        $this->assertStringContainsString('== App (25) ==', $text);
        $this->assertSame(NOTIFY_MAX_ENTRIES, substr_count($text, 'boom'));
    }
}
