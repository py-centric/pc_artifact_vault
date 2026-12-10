<?php
/**
 * pc_artifact_vault -- ArtifactSpec
 * Strict format validation for installer artifacts.
 */

declare(strict_types=1);

namespace PcArtifactVault;

class ArtifactSpec
{
    /** @var array<string, array{platform: string, mime: string, extensions: string[]}> */
    private static array $formatMap = [
        'apk'      => ['platform' => 'android', 'mime' => 'application/vnd.android.package-archive', 'extensions' => ['.apk']],
        'aab'      => ['platform' => 'android', 'mime' => 'application/x-authorware-bin', 'extensions' => ['.aab']],
        'appimage' => ['platform' => 'linux',   'mime' => 'application/x-executable', 'extensions' => ['.appimage', '.AppImage']],
        'flatpak'  => ['platform' => 'linux',   'mime' => 'application/x-flatpak', 'extensions' => ['.flatpak']],
        'deb'      => ['platform' => 'linux',   'mime' => 'application/vnd.debian.binary-package', 'extensions' => ['.deb']],
        'rpm'      => ['platform' => 'linux',   'mime' => 'application/x-rpm', 'extensions' => ['.rpm']],
        'exe'      => ['platform' => 'windows', 'mime' => 'application/x-msdownload', 'extensions' => ['.exe']],
        'msi'      => ['platform' => 'windows', 'mime' => 'application/x-msi', 'extensions' => ['.msi']],
        'dmg'      => ['platform' => 'macos',   'mime' => 'application/x-apple-diskimage', 'extensions' => ['.dmg']],
        'pkg'      => ['platform' => 'macos',   'mime' => 'application/x-newton-compatible-pkg', 'extensions' => ['.pkg']],
        'zip'      => ['platform' => 'archive', 'mime' => 'application/zip', 'extensions' => ['.zip']],
        'tar.gz'   => ['platform' => 'archive', 'mime' => 'application/gzip', 'extensions' => ['.tar.gz']],
    ];

    /** @var string[] */
    private static array $allowedChannels = ['stable', 'beta', 'nightly'];

    /** @var string[] */
    private static array $allowedPlatforms = ['android', 'linux', 'windows', 'macos', 'archive'];

    /**
     * Validate and normalize a format identifier.
     *
     * @throws \InvalidArgumentException if format is not allowed
     */
    public static function validateFormat(string $format): string
    {
        $normalized = strtolower(trim($format));
        if (!isset(self::$formatMap[$normalized])) {
            throw new \InvalidArgumentException("Invalid format: {$format}. Allowed: " . implode(', ', array_keys(self::$formatMap)));
        }
        return $normalized;
    }

    /**
     * Get platform for a validated format.
     */
    public static function getPlatform(string $format): string
    {
        $format = self::validateFormat($format);
        return self::$formatMap[$format]['platform'];
    }

    /**
     * Get MIME type for a validated format.
     */
    public static function getMimeType(string $format): string
    {
        $format = self::validateFormat($format);
        return self::$formatMap[$format]['mime'];
    }

    /**
     * Get allowed extensions for a validated format.
     *
     * @return string[]
     */
    public static function getExtensions(string $format): array
    {
        $format = self::validateFormat($format);
        return self::$formatMap[$format]['extensions'];
    }

    /**
     * Validate semantic version (SemVer 2.0.0 subset).
     *
     * @throws \InvalidArgumentException if version is invalid
     */
    public static function validateVersion(string $version): string
    {
        $version = trim($version);
        // SemVer regex: major.minor.patch[-prerelease][+build]
        // We allow: 1.0.0, 1.2.3-beta.1, 2.0.0+build.123
        if (!preg_match('/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?(?:\+([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?$/', $version)) {
            throw new \InvalidArgumentException("Invalid semantic version: {$version}. Expected format: MAJOR.MINOR.PATCH[-PRERELEASE][+BUILD]");
        }
        return $version;
    }

    /**
     * Validate release channel.
     *
     * @throws \InvalidArgumentException if channel is not allowed
     */
    public static function validateChannel(string $channel): string
    {
        $normalized = strtolower(trim($channel));
        if (!in_array($normalized, self::$allowedChannels, true)) {
            throw new \InvalidArgumentException("Invalid channel: {$channel}. Allowed: " . implode(', ', self::$allowedChannels));
        }
        return $normalized;
    }

    /**
     * Validate platform.
     *
     * @throws \InvalidArgumentException if platform is not allowed
     */
    public static function validatePlatform(string $platform): string
    {
        $normalized = strtolower(trim($platform));
        if (!in_array($normalized, self::$allowedPlatforms, true)) {
            throw new \InvalidArgumentException("Invalid platform: {$platform}. Allowed: " . implode(', ', self::$allowedPlatforms));
        }
        return $normalized;
    }

    /**
     * Validate SHA-256 checksum (64 hex chars).
     *
     * @throws \InvalidArgumentException if checksum is invalid
     */
    public static function validateSha256(string $checksum): string
    {
        $normalized = strtolower(trim($checksum));
        if (!preg_match('/^[a-f0-9]{64}$/', $normalized)) {
            throw new \InvalidArgumentException("Invalid SHA-256 checksum: must be 64 lowercase hex characters");
        }
        return $normalized;
    }

    /**
     * Sanitize filename -- anti path traversal, safe for filesystem.
     * Returns basename only, stripped of dangerous characters.
     *
     * @throws \InvalidArgumentException if filename becomes empty or unsafe
     */
    public static function sanitizeFilename(string $filename): string
    {
        // Remove any directory components first
        $basename = basename($filename);

        // Remove null bytes
        $basename = str_replace("\0", '', $basename);

        // Replace em/en dashes and other unicode dashes with regular dash
        // U+2013 en-dash, U+2014 em-dash, U+2212 minus sign
        $basename = str_replace([chr(0xE2).chr(0x80).chr(0x93), chr(0xE2).chr(0x80).chr(0x94), chr(0xE2).chr(0x88).chr(0x92)], '-', $basename);

        // Allow only alphanumeric, dash, underscore, dot
        // Keep the last dot for extension
        $basename = preg_replace('/[^a-zA-Z0-9._-]/', '', $basename);

        // Prevent hidden files
        if (str_starts_with($basename, '.')) {
            $basename = 'file' . $basename;
        }

        // Prevent empty or just dots
        $basename = trim($basename, '.');
        if ($basename === '' || $basename === '..' || $basename === '.') {
            $basename = 'file';
        }

        // Length limit (filesystem safe)
        if (strlen($basename) > 255) {
            $ext = '';
            $dotPos = strrpos($basename, '.');
            if ($dotPos !== false) {
                $ext = substr($basename, $dotPos);
                $basename = substr($basename, 0, $dotPos);
            }
            $basename = substr($basename, 0, 255 - strlen($ext)) . $ext;
        }

        return $basename;
    }

    /**
     * Validate device tags array (max 10 tags, each max 64 chars, alphanumeric/dash/underscore).
     *
     * @param string[] $devices
     * @return string[]
     * @throws \InvalidArgumentException if any tag is invalid
     */
    public static function validateDevices(array $devices): array
    {
        $clean = [];
        foreach ($devices as $device) {
            $device = trim($device);
            if ($device === '') {
                continue;
            }
            if (!preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $device)) {
                throw new \InvalidArgumentException("Invalid device tag: {$device}. Allowed: alphanumeric, dash, underscore, max 64 chars");
            }
            $clean[] = $device;
        }
        if (count($clean) > 10) {
            throw new \InvalidArgumentException("Too many device tags (max 10)");
        }
        return $clean;
    }

    /**
     * Validate release notes (max 5000 chars, no control chars except newline/tab).
     *
     * @throws \InvalidArgumentException if notes are invalid
     */
    public static function validateNotes(?string $notes): ?string
    {
        if ($notes === null || $notes === '') {
            return null;
        }
        if (strlen($notes) > 5000) {
            throw new \InvalidArgumentException("Release notes too long (max 5000 characters)");
        }
        // Remove control characters except \n, \r, \t
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $notes);
        return $clean;
    }

    /**
     * Get all allowed formats.
     *
     * @return string[]
     */
    public static function getAllowedFormats(): array
    {
        return array_keys(self::$formatMap);
    }

    /**
     * Get all allowed channels.
     *
     * @return string[]
     */
    public static function getAllowedChannels(): array
    {
        return self::$allowedChannels;
    }

    /**
     * Get all allowed platforms.
     *
     * @return string[]
     */
    public static function getAllowedPlatforms(): array
    {
        return self::$allowedPlatforms;
    }

    /**
     * Detect format from filename extension.
     *
     * @return string|null format key or null if unknown
     */
    public static function detectFormatFromFilename(string $filename): ?string
    {
        $lower = strtolower($filename);
        foreach (self::$formatMap as $format => $info) {
            foreach ($info['extensions'] as $ext) {
                if (str_ends_with($lower, $ext)) {
                    return $format;
                }
            }
        }
        return null;
    }
}