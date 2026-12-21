<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Tests\Integration;

use GouveaTech\Storage\Local\LocalStorage;
use GouveaTech\Storage\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

/** Real parallel PHP processes writing the same file: readers must only ever see one complete version. */
final class LocalConcurrencyTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = TempDir::create();
    }

    protected function tearDown(): void
    {
        TempDir::remove($this->root);
    }

    /** One complete version: 100000 copies of one character, a pipe, and that character again. */
    private static function isWholeVersion(string $data): bool
    {
        return strlen($data) === 100002 && $data[100000] === '|' && $data[100001] === $data[0]
            && strspn($data, $data[0], 0, 100000) === 100000;
    }

    /**
     * @param list<string> $chars
     * @return list<array{int, string}> exit code and output of each child
     */
    private function runWriters(array $chars, int $rounds, bool $noClobber): array
    {
        $processes = [];
        foreach ($chars as $char) {
            $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $process = proc_open([
                PHP_BINARY, dirname(__DIR__) . '/Fixture/writer.php', dirname(__DIR__, 2) . '/vendor/autoload.php',
                $this->root, 'shared.bin', (string) $rounds, $char, $noClobber ? '1' : '0',
            ], $descriptors, $pipes);
            self::assertIsResource($process);
            $processes[] = [$process, $pipes];
        }
        $results = [];
        // Observe the file while the writers are running.
        $reader = new LocalStorage($this->root);
        $deadline = microtime(true) + 60;
        $running = true;
        /** @var array<int, int> $exitCodes The first status call after a child exits is the only reliable source (proc_close returns -1 after it on PHP < 8.3). */
        $exitCodes = [];
        while ($running && microtime(true) < $deadline) {
            $running = false;
            foreach ($processes as $index => [$process]) {
                $status = proc_get_status($process);
                if ($status['running']) {
                    $running = true;
                } elseif (!isset($exitCodes[$index])) {
                    $exitCodes[$index] = $status['exitcode'];
                }
            }
            try {
                $data = $reader->read('shared.bin');
                self::assertTrue(self::isWholeVersion($data), 'a reader saw a torn or mixed file');
            } catch (\GouveaTech\Storage\Exception\StorageException) {
                // not yet written, or briefly unavailable while renamed on Windows
            }
        }
        foreach ($processes as $index => [$process, $pipes]) {
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $closed = proc_close($process);
            $results[] = [$exitCodes[$index] ?? $closed, $out . $err];
        }

        return $results;
    }

    public function testConcurrentOverwritesNeverTearTheFileOrLeaveTemporaryFiles(): void
    {
        foreach ($this->runWriters(['a', 'b', 'c', 'd'], 40, false) as [$code, $out]) {
            self::assertSame(0, $code, $out);
        }
        $data = (new LocalStorage($this->root))->read('shared.bin');
        self::assertTrue(self::isWholeVersion($data));
        self::assertSame(['shared.bin'], array_values(array_diff(scandir($this->root) ?: [], ['.', '..'])));
    }

    public function testNoClobberHasExactlyOneWinnerAcrossProcesses(): void
    {
        $wins = 0;
        foreach ($this->runWriters(['a', 'b', 'c', 'd'], 1, true) as [$code, $out]) {
            self::assertSame(0, $code, $out);
            $wins += (int) $out;
        }
        self::assertSame(1, $wins);
        self::assertSame(['shared.bin'], array_values(array_diff(scandir($this->root) ?: [], ['.', '..'])));
    }
}
