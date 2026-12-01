<?php

declare(strict_types=1);

namespace Gearsdigital\Periscope;

final class ReadEntriesTest extends \KirbyTestCase
{
    /**
     * Writes $count entries, one per minute ending now; every 50th is an
     * error containing "needle".
     */
    private function writeLog(int $count): string
    {
        $path  = $this->tempDir() . '/app.log';
        $start = time() - $count * 60;
        $lines = '';

        for ($i = 0; $i < $count; $i++) {
            $time   = date('Y-m-d H:i:s', $start + $i * 60);
            $lines .= $i % 50 === 0
                ? "[$time] app.ERROR: needle #$i " . str_repeat('x', 200) . "\n"
                : "[$time] app.INFO: entry #$i " . str_repeat('y', 200) . "\n";
        }

        file_put_contents($path, $lines);

        return $path;
    }

    public function testReturnsNewestEntriesAndHasMore(): void
    {
        $result = readEntries($this->writeLog(500), 10);

        $this->assertCount(10, $result['entries']);
        $this->assertStringContainsString('entry #499', $result['entries'][9]['raw']);
        $this->assertTrue($result['hasMore']);
    }

    public function testSearchFiltersOnTheServerAndGrowsTheWindow(): void
    {
        // ~1.4 MB: more than the initial 200 KB window, so sparse matches
        // require reading further back.
        $result = readEntries($this->writeLog(6000), 50, query: 'NEEDLE');

        $this->assertCount(50, $result['entries']);
        foreach ($result['entries'] as $entry) {
            $this->assertStringContainsString('needle', $entry['raw']);
        }
        $this->assertTrue($result['hasMore']);
    }

    public function testPagingWithFiltersContinuesBeforeTheAnchor(): void
    {
        $path  = $this->writeLog(6000);
        $first = readEntries($path, 50, query: 'needle');
        $next  = readEntries($path, 50, $first['entries'][0]['raw'], query: 'needle');

        // 120 needles (#0, #50, ... #5950): first page #3500-#5950, next #1000-#3450
        $this->assertStringContainsString('needle #3500 ', $first['entries'][0]['raw']);
        $this->assertCount(50, $next['entries']);
        $this->assertStringContainsString('needle #1000 ', $next['entries'][0]['raw']);
        $this->assertStringContainsString('needle #3450 ', $next['entries'][49]['raw']);
        $this->assertTrue($next['hasMore']);
    }

    public function testMinLevelFilter(): void
    {
        $result = readEntries($this->writeLog(500), 100, minLevel: 'error');

        $this->assertCount(10, $result['entries']);
        $this->assertFalse($result['hasMore']);
    }

    public function testSinceFilterStopsAtOlderEntries(): void
    {
        $result = readEntries($this->writeLog(6000), 1000, since: time() - 3600);

        // 60 entries per hour, one per minute
        $this->assertGreaterThanOrEqual(59, count($result['entries']));
        $this->assertLessThanOrEqual(61, count($result['entries']));
        $this->assertFalse($result['hasMore']);
    }

    public function testSinceFilterExcludesEntriesWithoutTimestamp(): void
    {
        $path = $this->tempDir() . '/plain.log';
        file_put_contents($path, "no time\nstill no time\n");

        $this->assertSame([], readEntries($path, 10, since: time() - 3600)['entries']);
    }

    public function testUnknownAnchorReturnsNothing(): void
    {
        $result = readEntries($this->writeLog(100), 10, 'not in the file');

        $this->assertSame([], $result['entries']);
        $this->assertFalse($result['hasMore']);
    }
}
