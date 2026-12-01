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

    public function testDeprecationsSurviveAMinimumLevelOfNotice(): void
    {
        $entries = parseEntries('[08-Jan-2026 10:00:00 UTC] PHP Deprecated:  something');

        $this->assertCount(1, filterEntries($entries, 'notice'));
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

    public function testParseTimestampRecognizesCommonFormats(): void
    {
        $expected = strtotime('2026-01-08 15:22:26 UTC');

        $this->assertSame($expected, parseTimestamp('[2026-01-08 15:22:26] app.INFO: x'));
        $this->assertSame($expected, parseTimestamp('[2026-01-08T16:22:26.123456+01:00] app.INFO: x'));
        $this->assertSame($expected, parseTimestamp('[08-Jan-2026 15:22:26 UTC] PHP Warning: x'));
        $this->assertSame($expected, parseTimestamp('[Thu Jan 08 15:22:26.123456 2026] [core:error] x'));
        $this->assertSame(strtotime('2026-01-03 15:22:26 UTC'), parseTimestamp('[Sat Jan  3 15:22:26 2026] [error] x'));
        $this->assertSame($expected, parseTimestamp('2026/01/08 15:22:26 [error] 12#0: x'));
        $this->assertSame($expected, parseTimestamp('2026-01-08 15:22:26,123 ERROR x'));
        $this->assertSame($expected, parseTimestamp('127.0.0.1 - - [08/Jan/2026:16:22:26 +0100] "GET / HTTP/1.1" 200 12'));
    }

    public function testParseTimestampReturnsNullWithoutTimestamp(): void
    {
        $this->assertNull(parseTimestamp('[pid 1234] no time here'));
        $this->assertNull(parseTimestamp('just text'));
    }

    public function testParseEntriesGroupsStackTracesUnderIsoTimestampHeaders(): void
    {
        $text = "2026-01-08 10:00:00,123 ERROR boom\nTraceback (most recent call last):\n  File \"x.py\"\n"
              . "2026-01-08 10:00:01,000 INFO next";

        $entries = parseEntries($text);

        $this->assertCount(2, $entries);
        $this->assertStringContainsString('Traceback', $entries[0]['raw']);
        $this->assertSame('error', $entries[0]['level']);
        $this->assertNotNull($entries[0]['time']);
    }

    public function testParseEntriesReadsJsonLines(): void
    {
        $text = '{"message":"boom","context":{},"level":400,"level_name":"ERROR","channel":"app","datetime":"2026-01-08T15:22:26+00:00"}' . "\n"
              . '{"msg":"hello","level":30,"time":1767885746000}' . "\n"
              . '{"message":"syslog style","level":4,"timestamp":"2026-01-08T15:22:26Z"}';

        $entries = parseEntries($text);

        $this->assertCount(3, $entries);
        $this->assertSame('error', $entries[0]['level']);
        $this->assertSame(strtotime('2026-01-08 15:22:26 UTC'), $entries[0]['time']);
        $this->assertSame('info', $entries[1]['level']);
        $this->assertSame(1767885746, $entries[1]['time']);
        $this->assertSame('warning', $entries[2]['level']);
    }

    public function testJsonLevelHandlesNamesAndNumericScales(): void
    {
        $this->assertSame('critical', jsonLevel(['level' => 'fatal']));
        $this->assertSame('warning', jsonLevel(['level' => 'WARN']));
        $this->assertSame('error', jsonLevel(['log' => ['level' => 'error']]));
        $this->assertSame('critical', jsonLevel(['level' => 550]));
        $this->assertSame('notice', jsonLevel(['level' => 250]));
        $this->assertSame('error', jsonLevel(['level' => 50]));
        $this->assertSame('error', jsonLevel(['level' => 3]));
        $this->assertSame('plain', jsonLevel(['message' => 'no level']));
    }

    public function testJsonTimeIgnoresDurationsAndHandlesMonolog1Dates(): void
    {
        $this->assertNull(jsonTime(['time' => '12ms']));
        $this->assertSame(
            strtotime('2026-01-08 15:22:26 UTC'),
            jsonTime(['datetime' => ['date' => '2026-01-08 15:22:26.000000', 'timezone' => 'UTC']])
        );
    }

    public function testPresentEntryAddsMessageDetailsHashAndIsoTime(): void
    {
        $raw     = '{"message":"boom","level_name":"ERROR","datetime":"2026-01-08T15:22:26+00:00"}';
        $entry   = presentEntry(parseEntries($raw)[0]);

        $this->assertSame('boom', $entry['message']);
        $this->assertStringContainsString('"level_name": "ERROR"', $entry['details']);
        $this->assertSame('2026-01-08T15:22:26+00:00', $entry['time']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{16}$/', $entry['hash']);
        $this->assertSame($entry['hash'], presentEntry(parseEntries($raw)[0])['hash']);
    }

    public function testPresentEntryLeavesPlainEntriesWithoutDetails(): void
    {
        $entry = presentEntry(parseEntries('plain line')[0]);

        $this->assertArrayNotHasKey('details', $entry);
        $this->assertNull($entry['time']);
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

    public function testStricterLevel(): void
    {
        $this->assertSame('error', stricterLevel('warning', 'error'));
        $this->assertSame('critical', stricterLevel('critical', 'error'));
        $this->assertSame('info', stricterLevel(null, 'info'));
        $this->assertNull(stricterLevel(null, null));
    }
}
