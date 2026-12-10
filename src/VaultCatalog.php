<?php
/**
 * pc_artifact_vault -- VaultCatalog
 * Atomic JSON catalog store with file locking, CRUD, search, stats, and auto-seed.
 */

declare(strict_types=1);

namespace PcArtifactVault;

use JsonException;

class VaultCatalog
{
    /** @var array<int, array<string, mixed>> */
    private array $catalog = [];

    private string $catalogPath;
    private string $storagePath;
    private bool $loaded = false;
    private bool $seedOnEmpty = true;

    /**
     * @param string $catalogPath Absolute path to catalog.json
     * @param string $storagePath Absolute path to storage directory
     * @param bool $seedOnEmpty Whether to seed with sample data when catalog is empty (default: true)
     */
    public function __construct(string $catalogPath, string $storagePath, bool $seedOnEmpty = true)
    {
        $this->catalogPath = $catalogPath;
        $this->storagePath = $storagePath;
        $this->seedOnEmpty = $seedOnEmpty;
    }

    /**
     * Load catalog from disk (with file locking).
     *
     * @throws \RuntimeException on lock or decode failure
     */
    private function load(): void
    {
        if ($this->loaded) {
            return;
        }

        $dir = dirname($this->catalogPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $fp = fopen($this->catalogPath, 'c+');
        if ($fp === false) {
            throw new \RuntimeException("Cannot open catalog file: {$this->catalogPath}");
        }

        if (!flock($fp, LOCK_SH)) {
            fclose($fp);
            throw new \RuntimeException("Cannot acquire shared lock on catalog");
        }

        $content = stream_get_contents($fp);
        flock($fp, LOCK_UN);
        fclose($fp);

        if ($content === '' || $content === false) {
            $this->catalog = [];
            $this->loaded = true;
            $this->maybeSeed();
            return;
        }

        try {
            $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new \RuntimeException("Catalog JSON decode error: " . $e->getMessage());
        }

        if (!is_array($decoded)) {
            $this->catalog = [];
        } else {
            $this->catalog = $decoded;
        }

        $this->loaded = true;
        $this->maybeSeed();
    }

    /**
     * Persist catalog to disk atomically (with file locking).
     *
     * @throws \RuntimeException on lock or write failure
     */
    private function save(): void
    {
        $this->load();

        $dir = dirname($this->catalogPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $tmpPath = $this->catalogPath . '.tmp.' . bin2hex(random_bytes(8));
        $fp = fopen($tmpPath, 'w');
        if ($fp === false) {
            throw new \RuntimeException("Cannot create temporary catalog file");
        }

        if (!flock($fp, LOCK_EX)) {
            fclose($fp);
            unlink($tmpPath);
            throw new \RuntimeException("Cannot acquire exclusive lock on catalog");
        }

        $json = json_encode($this->catalog, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $written = fwrite($fp, $json);
        if ($written === false) {
            flock($fp, LOCK_UN);
            fclose($fp);
            unlink($tmpPath);
            throw new \RuntimeException("Failed to write catalog");
        }

        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);

        if (!rename($tmpPath, $this->catalogPath)) {
            unlink($tmpPath);
            throw new \RuntimeException("Failed to atomic rename catalog");
        }

        @chmod($this->catalogPath, 0644);
    }

    /**
     * Seed catalog with realistic PyCentric sample releases if empty.
     */
    private function maybeSeed(): void
    {
        if (!$this->seedOnEmpty) {
            return;
        }
        if (!empty($this->catalog)) {
            return;
        }

        $now = time();
        $seed = [
            [
                'id' => 'meshpit-apk-1.2.3',
                'app' => 'The Mesh Pit',
                'version' => '1.2.3',
                'channel' => 'stable',
                'platform' => 'android',
                'format' => 'apk',
                'filename' => 'meshpit-1.2.3.apk',
                'size' => 42_512_384,
                'sha256' => 'a1b2c3d4e5f67890123456789abcdef0123456789abcdef0123456789abcdef0',
                'devices' => ['SM-S918', 'SM-S938', 'SM-G998'],
                'notes' => "Stable release with bug fixes and performance improvements.\n- Fixed mesh sync latency on Samsung S23/S24 series\n- Improved battery optimization for background scanning\n- Updated Material 3 components",
                'downloads' => 1_247,
                'created_at' => $now - 86400 * 14,
                'updated_at' => $now - 86400 * 14,
            ],
            [
                'id' => 'meshpit-appimage-1.2.3',
                'app' => 'The Mesh Pit',
                'version' => '1.2.3',
                'channel' => 'stable',
                'platform' => 'linux',
                'format' => 'appimage',
                'filename' => 'meshpit-1.2.3-x86_64.AppImage',
                'size' => 68_214_528,
                'sha256' => 'b2c3d4e5f67890123456789abcdef0123456789abcdef0123456789abcdef01',
                'devices' => ['x86_64', 'amd64'],
                'notes' => "Linux AppImage build matching 1.2.3 stable.\n- Bundled Qt 6.6 runtime\n- Wayland and X11 compatible\n- No installation required, just chmod +x and run",
                'downloads' => 892,
                'created_at' => $now - 86400 * 14,
                'updated_at' => $now - 86400 * 14,
            ],
            [
                'id' => 'apexview-apk-2.0.0-beta.2',
                'app' => 'Apex View',
                'version' => '2.0.0-beta.2',
                'channel' => 'beta',
                'platform' => 'android',
                'format' => 'apk',
                'filename' => 'apexview-2.0.0-beta.2.apk',
                'size' => 38_912_768,
                'sha256' => 'c3d4e5f67890123456789abcdef0123456789abcdef0123456789abcdef012',
                'devices' => ['SM-S918', 'SM-S938', 'pixel-8-pro'],
                'notes' => "Beta 2 of the 2.0 redesign.\n- New dashboard with real-time analytics\n- Dark mode improvements\n- Experimental AR viewport (enable in settings)\n- Known issue: export to PDF may crash on Android 13",
                'downloads' => 341,
                'created_at' => $now - 86400 * 3,
                'updated_at' => $now - 86400 * 1,
            ],
            [
                'id' => 'budgetapp-apk-1.5.1',
                'app' => 'Budget App',
                'version' => '1.5.1',
                'channel' => 'stable',
                'platform' => 'android',
                'format' => 'apk',
                'filename' => 'budgetapp-1.5.1.apk',
                'size' => 12_345_678,
                'sha256' => 'd4e5f67890123456789abcdef0123456789abcdef0123456789abcdef0123',
                'devices' => ['SM-S918', 'SM-S938', 'SM-A546', 'SM-A346'],
                'notes' => "Maintenance release.\n- Fixed CSV import for European number formats\n- Added category icons for 20 new categories\n- Improved backup/restore reliability",
                'downloads' => 2_156,
                'created_at' => $now - 86400 * 30,
                'updated_at' => $now - 86400 * 5,
            ],
            [
                'id' => 'cordon-flatpak-0.9.4',
                'app' => 'Cordon',
                'version' => '0.9.4',
                'channel' => 'nightly',
                'platform' => 'linux',
                'format' => 'flatpak',
                'filename' => 'cordon-0.9.4-nightly.flatpak',
                'size' => 156_789_012,
                'sha256' => 'e5f67890123456789abcdef0123456789abcdef0123456789abcdef01234',
                'devices' => ['x86_64', 'aarch64'],
                'notes' => "Nightly Flatpak build from main branch.\n- Sandboxed filesystem access via portals\n- Auto-updates via Flathub (when published)\n- Includes latest libadwaita and GTK 4.12\n- This is a nightly build -- expect instability",
                'downloads' => 128,
                'created_at' => $now - 86400 * 1,
                'updated_at' => $now - 86400 * 1,
            ],
            [
                'id' => 'pycentric-cli-win-3.1.0',
                'app' => 'PyCentric CLI',
                'version' => '3.1.0',
                'channel' => 'stable',
                'platform' => 'windows',
                'format' => 'exe',
                'filename' => 'pycentric-cli-3.1.0-windows-x64.exe',
                'size' => 24_576_890,
                'sha256' => 'f67890123456789abcdef0123456789abcdef0123456789abcdef01234567',
                'devices' => ['x64', 'arm64'],
                'notes' => "Windows installer for PyCentric CLI 3.1.0.\n- Signed with PyCentric code signing certificate\n- Includes Python 3.12 embedded runtime\n- Adds 'pycentric' to PATH on install\n- Supports Windows 10 1809+ and Windows 11",
                'downloads' => 4_321,
                'created_at' => $now - 86400 * 21,
                'updated_at' => $now - 86400 * 7,
            ],
            [
                'id' => 'pycentric-cli-macos-3.1.0',
                'app' => 'PyCentric CLI',
                'version' => '3.1.0',
                'channel' => 'stable',
                'platform' => 'macos',
                'format' => 'dmg',
                'filename' => 'pycentric-cli-3.1.0-macos-universal.dmg',
                'size' => 28_912_345,
                'sha256' => '7890123456789abcdef0123456789abcdef0123456789abcdef0123456789ab',
                'devices' => ['apple-silicon', 'intel-x64'],
                'notes' => "macOS Universal DMG for PyCentric CLI 3.1.0.\n- Notarized by Apple (Gatekeeper friendly)\n- Universal binary: runs natively on Apple Silicon and Intel\n- Includes Python 3.12 framework\n- Drag to Applications to install\n- Supports macOS 12 Monterey+",
                'downloads' => 2_876,
                'created_at' => $now - 86400 * 21,
                'updated_at' => $now - 86400 * 7,
            ],
        ];

        $this->catalog = $seed;
        $this->save();
    }

    /**
     * Generate unique artifact ID.
     */
    private function generateId(string $app, string $version, string $channel, string $format): string
    {
        $base = strtolower(preg_replace('/[^a-z0-9]+/', '-', $app)) . '-' . $version . '-' . $channel . '-' . $format;
        $base = trim($base, '-');
        $candidate = $base;
        $counter = 1;
        while (isset($this->catalog[$candidate])) {
            $candidate = $base . '-' . $counter++;
        }
        return $candidate;
    }

    /**
     * Create new artifact entry.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed> created artifact
     * @throws \InvalidArgumentException on validation failure
     * @throws \RuntimeException on storage failure
     */
    public function create(array $data): array
    {
        $this->load();

        $app = trim($data['app'] ?? '');
        $version = trim($data['version'] ?? '');
        $channel = trim($data['channel'] ?? '');
        $format = trim($data['format'] ?? '');
        $filename = trim($data['filename'] ?? '');
        $size = (int)($data['size'] ?? 0);
        $sha256 = trim($data['sha256'] ?? '');
        $devices = $data['devices'] ?? [];
        $notes = $data['notes'] ?? null;

        if ($app === '') {
            throw new \InvalidArgumentException("App name is required");
        }
        if (strlen($app) > 128) {
            throw new \InvalidArgumentException("App name too long (max 128 chars)");
        }

        ArtifactSpec::validateVersion($version);
        ArtifactSpec::validateChannel($channel);
        ArtifactSpec::validateFormat($format);
        ArtifactSpec::validateSha256($sha256);
        $devices = ArtifactSpec::validateDevices($devices);
        $notes = ArtifactSpec::validateNotes($notes);

        // Verify file exists in storage
        $filePath = $this->storagePath . '/' . $filename;
        if (!is_file($filePath)) {
            throw new \RuntimeException("Artifact file not found in storage: {$filename}");
        }
        if (filesize($filePath) !== $size) {
            throw new \RuntimeException("File size mismatch: expected {$size}, got " . filesize($filePath));
        }

        // Verify SHA-256
        $actualSha256 = hash_file('sha256', $filePath);
        if (!hash_equals($actualSha256, $sha256)) {
            throw new \RuntimeException("SHA-256 mismatch: expected {$sha256}, got {$actualSha256}");
        }

        $id = $this->generateId($app, $version, $channel, $format);
        $now = time();

        $artifact = [
            'id' => $id,
            'app' => $app,
            'version' => $version,
            'channel' => $channel,
            'platform' => ArtifactSpec::getPlatform($format),
            'format' => $format,
            'filename' => $filename,
            'size' => $size,
            'sha256' => $sha256,
            'devices' => $devices,
            'notes' => $notes,
            'downloads' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $this->catalog[$id] = $artifact;
        $this->save();

        return $artifact;
    }

    /**
     * Get artifact by ID.
     *
     * @return array<string, mixed>|null
     */
    public function get(string $id): ?array
    {
        $this->load();
        return $this->catalog[$id] ?? null;
    }

    /**
     * List artifacts with optional filters.
     *
     * @param array{app?: string, platform?: string, channel?: string, format?: string, q?: string} $filters
     * @return array<int, array<string, mixed>>
     */
    public function list(array $filters = []): array
    {
        $this->load();

        $results = array_values($this->catalog);

        if (!empty($filters['app'])) {
            $needle = strtolower($filters['app']);
            $results = array_filter($results, fn($a) => str_contains(strtolower($a['app']), $needle));
        }

        if (!empty($filters['platform'])) {
            $results = array_filter($results, fn($a) => $a['platform'] === $filters['platform']);
        }

        if (!empty($filters['channel'])) {
            $results = array_filter($results, fn($a) => $a['channel'] === $filters['channel']);
        }

        if (!empty($filters['format'])) {
            $results = array_filter($results, fn($a) => $a['format'] === $filters['format']);
        }

        if (!empty($filters['q'])) {
            $needle = strtolower($filters['q']);
            $results = array_filter($results, function($a) use ($needle) {
                return str_contains(strtolower($a['app']), $needle)
                    || str_contains(strtolower($a['version']), $needle)
                    || str_contains(strtolower($a['filename']), $needle);
            });
        }

        // Sort: newest first
        usort($results, fn($a, $b) => $b['created_at'] <=> $a['created_at']);

        return array_values($results);
    }

    /**
     * Increment download counter.
     *
     * @return bool true if artifact found and updated
     */
    public function incrementDownloads(string $id): bool
    {
        $this->load();

        if (!isset($this->catalog[$id])) {
            return false;
        }

        $this->catalog[$id]['downloads'] = ($this->catalog[$id]['downloads'] ?? 0) + 1;
        $this->catalog[$id]['updated_at'] = time();
        $this->save();

        return true;
    }

    /**
     * Delete artifact and its file.
     *
     * @return bool true if deleted
     */
    public function delete(string $id): bool
    {
        $this->load();

        if (!isset($this->catalog[$id])) {
            return false;
        }

        $filename = $this->catalog[$id]['filename'];
        $filePath = $this->storagePath . '/' . $filename;

        unset($this->catalog[$id]);
        $this->save();

        if (is_file($filePath)) {
            @unlink($filePath);
        }

        return true;
    }

    /**
     * Get storage usage statistics.
     *
     * @return array{total_files: int, total_bytes: int, by_platform: array<string, int>, by_channel: array<string, int>, by_format: array<string, int>}
     */
    public function getStats(): array
    {
        $this->load();

        $totalFiles = count($this->catalog);
        $totalBytes = 0;
        $byPlatform = [];
        $byChannel = [];
        $byFormat = [];

        foreach ($this->catalog as $artifact) {
            $totalBytes += (int)($artifact['size'] ?? 0);
            $platform = $artifact['platform'] ?? 'unknown';
            $channel = $artifact['channel'] ?? 'unknown';
            $format = $artifact['format'] ?? 'unknown';

            $byPlatform[$platform] = ($byPlatform[$platform] ?? 0) + 1;
            $byChannel[$channel] = ($byChannel[$channel] ?? 0) + 1;
            $byFormat[$format] = ($byFormat[$format] ?? 0) + 1;
        }

        return [
            'total_files' => $totalFiles,
            'total_bytes' => $totalBytes,
            'by_platform' => $byPlatform,
            'by_channel' => $byChannel,
            'by_format' => $byFormat,
        ];
    }

    /**
     * Get all unique apps.
     *
     * @return string[]
     */
    public function getApps(): array
    {
        $this->load();
        $apps = array_unique(array_column($this->catalog, 'app'));
        sort($apps);
        return array_values($apps);
    }
}