<?php

declare(strict_types=1);

namespace Gearsdigital\Periscope;

final class ParsingTest extends \KirbyTestCase
{
    private string $timezone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->timezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
        parent::tearDown();
    }

    public function testDetectLevelPrefersMonologLevelOverKeywordsInMessage(): void
    {
        $this->assertSame('info', detectLevel('[2026-01-08 10:00:00] app.INFO: no ERROR found'));
        $this->assertSame('debug', detectLevel('[2026-01-08 10:00:00] app.DEBUG: retrying after error'));
    }

    public function testDetectLevelUsesLeftmostKeyword(): void
    {
        $this->assertSame('info', detectLevel('[2026-01-08 10:00:00] INFO: no errors found'));
        $this->assertSame('warning', detectLevel('[2026-01-08 10:00:00] WARNING disk almost full, INFO follows'));
    }

    public function testDetectLevelDoesNotMatchKeywordsInsideWords(): void
    {
        $this->assertSame('plain', detectLevel('[2026-01-08 10:00:00] user saved information page'));
    }

    public function testDetectLevelRecognizesPhpErrorLog(): void
    {
        $this->assertSame('critical', detectLevel('[08-Jan-2026 10:00:00 UTC] PHP Fatal error:  Uncaught Exception'));
        $this->assertSame('critical', detectLevel('[08-Jan-2026 10:00:00 UTC] PHP Parse error: syntax error'));
        $this->assertSame('warning', detectLevel('[08-Jan-2026 10:00:00 UTC] PHP Warning:  Undefined variable'));
        $this->assertSame('notice', detectLevel('[08-Jan-2026 10:00:00 UTC] PHP Notice:  Undefined index'));
        $this->assertSame('notice', detectLevel('[08-Jan-2026 10:00:00 UTC] PHP Deprecated:  Creation of dynamic property'));
        $this->assertSame('notice', detectLevel('[08-Jan-2026 10:00:00 UTC] PHP Strict Standards:  Only variables'));
    }

    public function testDetectLevelRecognizesApacheNginxAndLogfmt(): void
    {
        $this->assertSame('error', detectLevel('[Wed Jan 08 10:00:00.123456 2026] [core:error] [pid 1] AH00126'));
        $this->assertSame('warning', detectLevel('[Wed Jan 08 10:00:00 2026] [php:warn] [pid 1] something'));
        $this->assertSame('debug', detectLevel('[Wed Jan 08 10:00:00 2026] [ssl:trace5] [pid 1] handshake'));
        $this->assertSame('critical', detectLevel('2026/01/08 10:00:00 [crit] 12#0: *1 open() failed'));
        $this->assertSame('error', detectLevel('time=2026-01-08T10:00:00Z level=error msg="boom"'));
    }

    public function testDetectLevelTreatsExceptionClassNamesAsErrors(): void
    {
        $this->assertSame('error', detectLevel('[2026-01-08 10:00:00] Kirby\Exception\NotFoundException: Page not found'));
        $this->assertSame('error', detectLevel('[2026-01-08 10:00:00] TypeError: Argument #1 must be of type string'));
    }

    public function testReadTailChunkReadsGzipFiles(): void
    {
        $path = $this->tempDir() . '/app.log.gz';
        file_put_contents($path, gzencode(str_repeat("[2026-01-08 10:00:00] app.INFO: line\n", 1000) . "[2026-01-08 10:00:01] app.ERROR: last\n"));

        $this->assertTrue(isGzip($path));

        $chunk = readTailChunk($path, 1_000);
        $this->assertSame(1_000, strlen($chunk['text']));
        $this->assertTrue($chunk['truncated']);
        $this->assertStringEndsWith("app.ERROR: last\n", $chunk['text']);

        $whole = readTailChunk($path, 1_000_000);
        $this->assertFalse($whole['truncated']);
        $this->assertSame(1001, count(parseEntries($whole['text'])));
    }

    public function testIsGzipIsFalseForPlainAndMissingFiles(): void
    {
        $path = $this->tempDir() . '/app.log';
        file_put_contents($path, 'plain');

        $this->assertFalse(isGzip($path));
        $this->assertFalse(isGzip($path . '.missing'));
    }
}
