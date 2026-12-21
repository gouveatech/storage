<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Upload;

use GouveaTech\Storage\Exception\InvalidConfigurationException;

/**
 * What an upload endpoint accepts. Built from an explicit allow-list: extension => the real (content-detected) media
 * types that may carry it. Nothing the browser says about type or name is trusted.
 */
final class UploadPolicy
{
    /** Extensions that mean "executable or server-side code" somewhere; refusing them in configuration prevents a costly mistake. */
    private const FORBIDDEN_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phar', 'phps', 'inc',
        'asp', 'aspx', 'jsp', 'jspx', 'cgi', 'pl', 'py', 'rb', 'sh', 'bash', 'bat', 'cmd', 'com', 'exe', 'dll', 'msi',
        'scr', 'vbs', 'ps1', 'jar', 'htaccess', 'htpasswd', 'ini',
    ];

    /** @var array<string, list<string>> */
    public readonly array $allowed;

    /** @param array<array-key, mixed> $allowed extension (no dot) => list of media types, e.g. ['jpg' => ['image/jpeg'], 'pdf' => ['application/pdf']] */
    public function __construct(
        array $allowed,
        public readonly int $maxBytes = 5242880,
        public readonly bool $allowEmpty = false,
        public readonly bool $requireExtensionMatch = true,
        public readonly ?UploadScannerInterface $scanner = null,
    ) {
        if ($maxBytes < 1) {
            throw new InvalidConfigurationException('The maximum upload size must be positive.');
        }
        $checked = [];
        foreach ($allowed as $extension => $types) {
            $extension = strtolower((string) $extension);
            if (preg_match('/\A[a-z0-9]{1,10}\z/D', $extension) !== 1 || in_array($extension, self::FORBIDDEN_EXTENSIONS, true)) {
                throw new InvalidConfigurationException('The allowed extension "' . $extension . '" is invalid or forbidden.');
            }
            if (!is_array($types) || $types === []) {
                throw new InvalidConfigurationException('Each extension needs at least one allowed media type.');
            }
            $list = [];
            foreach ($types as $type) {
                if (!is_string($type) || preg_match('#\A[a-z0-9][a-z0-9!\#$&^_.+-]{0,126}/[a-z0-9][a-z0-9!\#$&^_.+-]{0,126}\z#D', $type) !== 1) {
                    throw new InvalidConfigurationException('An allowed media type is malformed.');
                }
                $list[] = $type;
            }
            $checked[$extension] = array_values(array_unique($list));
        }
        if ($checked === []) {
            throw new InvalidConfigurationException('At least one allowed extension is required.');
        }
        $this->allowed = $checked;
    }

    /** A ready policy for common web images. */
    public static function images(int $maxBytes = 5242880): self
    {
        return new self([
            'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'png' => ['image/png'],
            'gif' => ['image/gif'], 'webp' => ['image/webp'],
        ], $maxBytes);
    }

    /** @return list<string> extensions whose allowed media types include the given real type, in configured order */
    public function extensionsFor(string $mimeType): array
    {
        $found = [];
        foreach ($this->allowed as $extension => $types) {
            if (in_array($mimeType, $types, true)) {
                $found[] = $extension;
            }
        }

        return $found;
    }
}
