<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Internal;

use GouveaTech\Storage\Exception\FileTooLargeException;
use GouveaTech\Storage\Exception\InvalidConfigurationException;
use GouveaTech\Storage\Exception\StorageUnavailableException;

/** @internal */
final class Streams
{
    public const CHUNK = 65536;

    private function __construct()
    {
    }

    /** @param mixed $stream */
    public static function assertReadable($stream): void
    {
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw new InvalidConfigurationException('A readable stream resource is required.');
        }
        $mode = stream_get_meta_data($stream)['mode'];
        if (strpbrk($mode, 'r+') === false) {
            throw new InvalidConfigurationException('The stream is not readable.');
        }
    }

    /**
     * Copies in bounded chunks and returns the number of bytes copied. Memory use is one chunk.
     *
     * @param resource $input
     * @param resource $output
     */
    public static function copy($input, $output, ?int $maxBytes = null): int
    {
        $total = 0;
        while (!feof($input)) {
            $want = $maxBytes === null ? self::CHUNK : min(self::CHUNK, $maxBytes - $total + 1);
            $chunk = fread($input, max(1, $want));
            if ($chunk === false) {
                throw new StorageUnavailableException('The source stream could not be read.');
            }
            if ($chunk === '') {
                if (feof($input)) {
                    break;
                }
                continue;
            }
            $total += strlen($chunk);
            if ($maxBytes !== null && $total > $maxBytes) {
                throw new FileTooLargeException('The data exceeds the configured size limit.');
            }
            self::writeAll($output, $chunk);
        }

        return $total;
    }

    /** @param resource $output */
    public static function writeAll($output, string $data): void
    {
        $length = strlen($data);
        $offset = 0;
        while ($offset < $length) {
            $written = @fwrite($output, $offset === 0 ? $data : substr($data, $offset));
            if (!is_int($written) || $written < 1) {
                throw new StorageUnavailableException('The destination could not be written completely.');
            }
            $offset += $written;
        }
    }
}
