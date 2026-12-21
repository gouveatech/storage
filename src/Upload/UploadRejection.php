<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Upload;

/** Why an upload was refused. */
enum UploadRejection: string
{
    case TransportError = 'transport_error';
    case Empty = 'empty';
    case TooLarge = 'too_large';
    case Unreadable = 'unreadable';
    case TypeDetectionUnavailable = 'type_detection_unavailable';
    case TypeNotAllowed = 'type_not_allowed';
    case ExtensionNotAllowed = 'extension_not_allowed';
    case TypeExtensionMismatch = 'type_extension_mismatch';
    case ScannerRejected = 'scanner_rejected';
    case ScannerFailed = 'scanner_failed';

    public function message(): string
    {
        return match ($this) {
            self::TransportError => 'The upload did not complete.',
            self::Empty => 'The file is empty.',
            self::TooLarge => 'The file is too large.',
            self::Unreadable => 'The file could not be read.',
            self::TypeDetectionUnavailable => 'The file type could not be verified.',
            self::TypeNotAllowed => 'This file type is not allowed.',
            self::ExtensionNotAllowed => 'This file extension is not allowed.',
            self::TypeExtensionMismatch => 'The file extension does not match its content.',
            self::ScannerRejected => 'The file was rejected by the security scan.',
            self::ScannerFailed => 'The file could not be scanned.',
        };
    }
}
