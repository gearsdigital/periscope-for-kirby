<?php

declare(strict_types=1);

use Kirby\Cms\App;
use Kirby\Filesystem\Dir;
use PHPUnit\Framework\TestCase;

abstract class KirbyTestCase extends TestCase
{
    private App $baseApp;

    /** @var array<int, string> */
    private array $tempDirs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->baseApp = App::instance();
    }

    protected function tearDown(): void
    {
        App::instance($this->baseApp);

        foreach ($this->tempDirs as $dir) {
            Dir::remove($dir);
        }

        parent::tearDown();
    }

    /**
     * Clone the current Kirby instance with the given plugin options set,
     * and make the clone the active App::instance() so that kirby()
     * inside the code under test picks it up.
     *
     * @param  array<string, mixed>  $options
     */
    protected function kirbyWithOptions(array $options): App
    {
        return $this->kirbyWith(['options' => $options]);
    }

    /**
     * Same as kirbyWithOptions(), for any App props (roles, users, ...).
     *
     * @param  array<string, mixed>  $props
     */
    protected function kirbyWith(array $props): App
    {
        $app = App::instance()->clone($props);

        App::instance($app);

        return $app;
    }

    /**
     * An app with an admin, an editor (allowed to clear logs) and a guest
     * role (no access to the log viewer area).
     *
     * @param  array<string, mixed>  $options
     */
    protected function kirbyWithUsers(array $options = []): App
    {
        return $this->kirbyWith([
            'options' => $options,
            'roles'   => [
                ['name' => 'admin'],
                ['name' => 'editor', 'permissions' => ['gearsdigital.periscope' => ['clear' => true]]],
                ['name' => 'author'],
                ['name' => 'guest', 'permissions' => ['access' => ['log-viewer' => false]]],
            ],
            'users' => [
                ['id' => 'admin1', 'email' => 'admin@example.com', 'role' => 'admin'],
                ['id' => 'editor1', 'email' => 'editor@example.com', 'role' => 'editor'],
                ['id' => 'author1', 'email' => 'author@example.com', 'role' => 'author'],
                ['id' => 'guest1', 'email' => 'guest@example.com', 'role' => 'guest'],
            ],
        ]);
    }

    protected function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/periscope-test-' . bin2hex(random_bytes(6));
        mkdir($dir);

        return $this->tempDirs[] = $dir;
    }
}
