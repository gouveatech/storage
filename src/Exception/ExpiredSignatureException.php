<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Exception;

/** The signed URL has expired. */
class ExpiredSignatureException extends SignedUrlException implements StorageExceptionInterface
{
}
