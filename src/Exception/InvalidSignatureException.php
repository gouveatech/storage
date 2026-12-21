<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Exception;

/** The signature, key, binding or format of a signed URL is wrong. */
class InvalidSignatureException extends SignedUrlException implements StorageExceptionInterface
{
}
