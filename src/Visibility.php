<?php
declare(strict_types=1);

namespace GouveaTech\Storage;

/** Default permission profile of a local root. Public roots are meant to be served directly by a web server. */
enum Visibility: string
{
    case Private = 'private';
    case Public = 'public';

    public function fileMode(): int
    {
        return $this === self::Private ? 0640 : 0644;
    }

    public function directoryMode(): int
    {
        return $this === self::Private ? 0750 : 0755;
    }
}
