<?php

declare(strict_types=1);

namespace Gearsdigital\Periscope;

final class AccessTest extends \KirbyTestCase
{
    private function files(string $dir): array
    {
        file_put_contents($dir . '/public.log', "line\n");
        file_put_contents($dir . '/secret.log', "line\n");

        return [
            'gearsdigital.periscope.files' => [
                ['label' => 'Public', 'path' => $dir . '/public.log', 'clearable' => true],
                ['label' => 'Secret', 'path' => $dir . '/secret.log', 'roles' => ['editor']],
            ],
        ];
    }

    public function testGuestsAndRolesWithoutAreaAccessHaveNoAccess(): void
    {
        $app = $this->kirbyWithUsers($this->files($this->tempDir()));

        $this->assertFalse(canAccessLogs(null));
        $this->assertFalse(canAccessLogs($app->user('guest@example.com')));
        $this->assertSame([], accessibleFiles($app->user('guest@example.com')));
        $this->assertTrue(canAccessLogs($app->user('author@example.com')));
    }

    public function testRolesOptionRestrictsFilesButNotAdmins(): void
    {
        $app = $this->kirbyWithUsers($this->files($this->tempDir()));

        $ids = fn (string $email) => array_column(accessibleFiles($app->user($email)), 'id');

        $this->assertSame(['public'], $ids('author@example.com'));
        $this->assertSame(['public', 'secret'], $ids('editor@example.com'));
        $this->assertSame(['public', 'secret'], $ids('admin@example.com'));
    }

    public function testResolveFileRejectsFilesTheUserMayNotSee(): void
    {
        $app = $this->kirbyWithUsers($this->files($this->tempDir()));

        $this->expectException(\Kirby\Exception\NotFoundException::class);

        resolveFile('secret', accessibleFiles($app->user('author@example.com')));
    }

    public function testCanClearNeedsOptionAndPermission(): void
    {
        $app   = $this->kirbyWithUsers($this->files($this->tempDir()));
        $files = configuredFiles();

        $this->assertTrue(canClear($files[0], $app->user('admin@example.com')));
        $this->assertTrue(canClear($files[0], $app->user('editor@example.com')));
        $this->assertFalse(canClear($files[0], $app->user('author@example.com')));
        $this->assertFalse(canClear($files[0], null));
        // Not clearable (global default false)
        $this->assertFalse(canClear($files[1], $app->user('admin@example.com')));
    }

    public function testGlobalClearableOptionAndGzipFiles(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir . '/app.log', "line\n");
        file_put_contents($dir . '/old.log.gz', gzencode("line\n"));

        $app = $this->kirbyWithUsers([
            'gearsdigital.periscope.clearable' => true,
            'gearsdigital.periscope.folders'   => [['label' => 'Logs', 'path' => $dir, 'pattern' => '*']],
        ]);

        $files = array_column(configuredFiles(), null, 'label');
        $admin = $app->user('admin@example.com');

        $this->assertTrue(canClear($files['Logs – app.log'], $admin));
        $this->assertFalse(canClear($files['Logs – old.log.gz'], $admin));
    }

    public function testClearFileTruncatesInPlace(): void
    {
        $path = $this->tempDir() . '/app.log';
        file_put_contents($path, "some content\n");
        $inode = fileinode($path);

        $this->assertTrue(clearFile($path));
        clearstatcache();
        $this->assertSame(0, filesize($path));
        $this->assertSame($inode, fileinode($path));
        $this->assertFalse(clearFile($path . '/missing'));
    }
}
