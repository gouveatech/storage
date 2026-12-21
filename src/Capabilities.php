<?php
declare(strict_types=1);

namespace GouveaTech\Storage;

/** What a driver really guarantees. Nothing is promised that is not listed here. */
final class Capabilities
{
    public function __construct(
        /** A reader never observes a partially written object, and a failed write leaves the previous content intact. */
        public readonly bool $atomicWrites,
        /** `move()` is a single atomic step (not copy + delete). */
        public readonly bool $atomicMove,
        /** `WriteOptions::$overwrite = false` is enforced atomically by the backend (no check-then-write race). */
        public readonly bool $noClobberWrites,
        /** Custom user metadata is persisted and returned by `metadata()`. */
        public readonly bool $userMetadata,
        /** The driver implements TemporaryUrlInterface. */
        public readonly bool $temporaryUrls,
        /** `copy()` runs inside the backend without streaming data through PHP. */
        public readonly bool $serverSideCopy,
    ) {
    }
}
