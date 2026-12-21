<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Exception;

use GouveaTech\Storage\Upload\UploadRejection;

/** A received upload failed validation. `reason` is stable; the message is safe to show to an end user. */
final class UploadRejectedException extends StorageException
{
    public function __construct(public readonly UploadRejection $reason, string $message = '', ?\Throwable $previous = null)
    {
        parent::__construct($message !== '' ? $message : $reason->message(), 0, $previous);
    }
}
