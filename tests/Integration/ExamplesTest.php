<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Every distributed example must run to completion in a clean PHP process. */
final class ExamplesTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function examples(): array
    {
        return [
            'standalone' => ['standalone.php', 'standalone example ok'],
            'upload' => ['upload-psr7.php', 'upload example ok'],
            'tenant' => ['tenant-private.php', 'tenant example ok'],
            'download' => ['download-stream.php', 'download example ok'],
            'signed url' => ['signed-url.php', 'signed url example ok'],
        ];
    }

    #[DataProvider('examples')]
    public function testExampleRuns(string $file, string $marker): void
    {
        [$code, $output] = $this->execute($file);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString($marker, $output);
        self::assertStringNotContainsString('UNEXPECTED', $output);
    }

    public function testS3ExampleRunsAgainstARealServerOrExplainsItself(): void
    {
        [$code, $output] = $this->execute('s3-compatible.php');
        self::assertSame(0, $code, $output);
        self::assertTrue(str_contains($output, 's3 example ok') || str_contains($output, 's3 example skipped'), $output);
        if (getenv('GT_REQUIRE_S3') === '1') {
            self::assertStringContainsString('s3 example ok', $output);
        }
    }

    /** @return array{int, string} */
    private function execute(string $file): array
    {
        $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/examples/' . $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }
}
