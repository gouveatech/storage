<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Upload;

/**
 * Optional hook for an external malware or content scanner (ClamAV, a SaaS API, a custom check). The package ships
 * no scanner: MIME validation proves the declared type matches the bytes, it does not prove they are harmless.
 *
 * Implementations receive a rewound, readable stream of the complete upload and must either return a verdict or
 * throw. Any exception is treated as "could not scan" and the upload is refused (fail closed).
 */
interface UploadScannerInterface
{
    /** @param resource $stream */
    public function scan($stream, UploadCandidate $candidate): ScanVerdict;
}
