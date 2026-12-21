<?php
declare(strict_types=1);

namespace GouveaTech\Storage;

use GouveaTech\Storage\Exception\InvalidConfigurationException;

/** Immutable paging options for `list()`. */
final class ListOptions
{
    public const MAX_LIMIT = 1000;

    public function __construct(
        /** Maximum number of entries (files plus directories) in one page. */
        public readonly int $limit = 1000,
        /** Opaque cursor from a previous page's `nextCursor`. */
        public readonly ?string $cursor = null,
        /** `false` lists only the direct children and reports sub-directories as `directories`. */
        public readonly bool $recursive = true,
    ) {
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidConfigurationException('The page size must be between 1 and 1000.');
        }
        if ($cursor !== null && ($cursor === '' || strlen($cursor) > 4096 || preg_match('/[\x00-\x1f\x7f]/', $cursor) === 1)) {
            throw new InvalidConfigurationException('The listing cursor is invalid.');
        }
    }
}
