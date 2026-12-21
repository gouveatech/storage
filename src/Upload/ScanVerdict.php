<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Upload;

enum ScanVerdict: string
{
    case Clean = 'clean';
    case Rejected = 'rejected';
}
