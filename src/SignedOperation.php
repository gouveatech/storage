<?php
declare(strict_types=1);

namespace GouveaTech\Storage;

/** The single operation a temporary URL authorizes. */
enum SignedOperation: string
{
    case Read = 'read';
    case Write = 'write';
}
