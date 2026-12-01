<?php

declare(strict_types=1);

namespace Gearsdigital\Periscope;

/**
 * Minimal stand-in for Kirby\CLI\CLI (getkirby/cli isn't a dependency).
 */
final class FakeCli
{
    public array $output = [];

    public function __construct(private array $args = [])
    {
    }

    public function arg(string $name): mixed
    {
        return $this->args[$name] ?? null;
    }

    public function out(string $text): void
    {
        $this->output[] = $text;
    }
}

final class CommandsTest extends \KirbyTestCase
{
    private array $commands;
    private string $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->commands = require __DIR__ . '/../lib/commands.php';
        $this->log      = $this->tempDir() . '/app.log';
        file_put_contents($this->log, "[x] app.INFO: one\n[x] app.ERROR: two\n[x] app.INFO: three\n");

        $this->kirbyWithOptions(['gearsdigital.periscope.files' => [['label' => 'App', 'path' => $this->log]]]);
    }

    private function runCommand(string $command, array $args = []): array
    {
        $cli = new FakeCli($args);
        $this->commands[$command]['command']($cli);

        return $cli->output;
    }

    public function testCommandsAreRegisteredWithKirby(): void
    {
        $this->assertArrayHasKey('periscope:tail', kirby()->extensions('commands'));
    }

    public function testList(): void
    {
        $this->assertSame(['app  App  (57 bytes)'], $this->runCommand('periscope:list'));
    }

    public function testTailWithFilters(): void
    {
        $this->assertSame(['[x] app.INFO: three'], $this->runCommand('periscope:tail', ['file' => 'app', 'entries' => 1]));
        $this->assertSame(['[x] app.ERROR: two'], $this->runCommand('periscope:tail', ['file' => 'app', 'level' => 'error']));
        $this->assertSame(['[x] app.INFO: one'], $this->runCommand('periscope:tail', ['file' => 'app', 'search' => 'one']));
    }

    public function testNotifyIsSilentWhenNothingWasSent(): void
    {
        $this->kirbyWithOptions([
            'gearsdigital.periscope.notify'    => ['webhook' => 'http://127.0.0.1:1/'],
            'gearsdigital.periscope.stateRoot' => $this->tempDir(),
        ]);

        // First run only records cursors, so nothing is sent (and the unreachable webhook isn't called)
        $this->assertSame([], $this->runCommand('periscope:notify'));
    }

    public function testTailRejectsUnknownFilesAndLevels(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->runCommand('periscope:tail', ['file' => 'app', 'level' => 'loud']);
    }

    public function testTailRejectsUnknownFile(): void
    {
        $this->expectException(\Kirby\Exception\NotFoundException::class);
        $this->runCommand('periscope:tail', ['file' => 'nope']);
    }
}
