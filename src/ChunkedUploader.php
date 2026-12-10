<?php
/**
 * pc_artifact_vault -- ChunkedUploader
 * Resumable chunked upload assembly with SHA-256 verification on finalization.
 */

declare(strict_types=1);

namespace PcArtifactVault;

class ChunkedUploader
{
    private string $tmpDir;
    private int $maxChunkSize;

    /**
     * @param string $tmpDir Absolute path to temporary upload directory
     * @param int $maxChunkSize Maximum chunk size in bytes
     */
    public function __construct(string $tmpDir, int $maxChunkSize = 5 * 1024 * 1024)
    {
        $this->tmpDir = rtrim($tmpDir, '/');
        $this->maxChunkSize = $maxChunkSize;

        if (!is_dir($this->tmpDir)) {
            mkdir($this->tmpDir, 0755, true);
        }
    }

    /**
     * Initialize a new chunked upload session.
     *
     * @param array{filename: string, totalSize: int, totalChunks: int, sha256: string, app: string, version: string, channel: string, format: string, devices: string[], notes?: string} $meta
     * @return array{uploadId: string, chunkSize: int, maxChunkSize: int}
     * @throws \InvalidArgumentException on validation failure
     * @throws \RuntimeException on storage failure
     */
    public function init(array $meta): array
    {
        $filename = ArtifactSpec::sanitizeFilename($meta['filename'] ?? '');
        $totalSize = (int)($meta['totalSize'] ?? 0);
        $totalChunks = (int)($meta['totalChunks'] ?? 0);
        $sha256 = ArtifactSpec::validateSha256($meta['sha256'] ?? '');
        ArtifactSpec::validateFormat($meta['format'] ?? '');
        ArtifactSpec::validateVersion($meta['version'] ?? '');
        ArtifactSpec::validateChannel($meta['channel'] ?? '');
        $devices = ArtifactSpec::validateDevices($meta['devices'] ?? []);
        $notes = ArtifactSpec::validateNotes($meta['notes'] ?? null);

        if ($filename === '') {
            throw new \InvalidArgumentException("Filename is required");
        }
        if ($totalSize <= 0) {
            throw new \InvalidArgumentException("Total size must be positive");
        }
        if ($totalChunks <= 0) {
            throw new \InvalidArgumentException("Total chunks must be positive");
        }
        if ($totalSize > 500 * 1024 * 1024) { // 500 MB max
            throw new \InvalidArgumentException("File too large (max 500 MB)");
        }

        $uploadId = bin2hex(random_bytes(16));
        $sessionDir = $this->tmpDir . '/' . $uploadId;

        if (!mkdir($sessionDir, 0755, true)) {
            throw new \RuntimeException("Failed to create upload session directory");
        }

        $sessionMeta = [
            'upload_id' => $uploadId,
            'filename' => $filename,
            'total_size' => $totalSize,
            'total_chunks' => $totalChunks,
            'sha256' => $sha256,
            'app' => trim($meta['app'] ?? ''),
            'version' => $meta['version'],
            'channel' => $meta['channel'],
            'format' => $meta['format'],
            'devices' => $devices,
            'notes' => $notes,
            'chunks_received' => [],
            'created_at' => time(),
            'updated_at' => time(),
        ];

        $this->writeSessionMeta($sessionDir, $sessionMeta);

        return [
            'uploadId' => $uploadId,
            'chunkSize' => $this->maxChunkSize,
            'maxChunkSize' => $this->maxChunkSize,
        ];
    }

    /**
     * Receive and store a chunk.
     *
     * @return array{received: int, totalChunks: int, complete: bool}
     * @throws \InvalidArgumentException on validation failure
     * @throws \RuntimeException on storage failure
     */
    public function receiveChunk(string $uploadId, int $chunkIndex, string $chunkData): array
    {
        $sessionDir = $this->tmpDir . '/' . $uploadId;
        $metaPath = $sessionDir . '/meta.json';

        if (!is_file($metaPath)) {
            throw new \InvalidArgumentException("Upload session not found: {$uploadId}");
        }

        $meta = $this->readSessionMeta($sessionDir);

        if ($chunkIndex < 0 || $chunkIndex >= $meta['total_chunks']) {
            throw new \InvalidArgumentException("Invalid chunk index: {$chunkIndex} (total: {$meta['total_chunks']})");
        }

        if (isset($meta['chunks_received'][$chunkIndex])) {
            // Idempotent: already received
            return [
                'received' => count($meta['chunks_received']),
                'totalChunks' => $meta['total_chunks'],
                'complete' => count($meta['chunks_received']) >= $meta['total_chunks'],
            ];
        }

        if (strlen($chunkData) > $this->maxChunkSize) {
            throw new \InvalidArgumentException("Chunk exceeds max size: " . strlen($chunkData) . " > {$this->maxChunkSize}");
        }

        $chunkPath = $sessionDir . "/chunk_{$chunkIndex}";
        $written = file_put_contents($chunkPath, $chunkData, LOCK_EX);
        if ($written === false) {
            throw new \RuntimeException("Failed to write chunk {$chunkIndex}");
        }

        $meta['chunks_received'][$chunkIndex] = true;
        $meta['updated_at'] = time();
        $this->writeSessionMeta($sessionDir, $meta);

        $complete = count($meta['chunks_received']) >= $meta['total_chunks'];

        return [
            'received' => count($meta['chunks_received']),
            'totalChunks' => $meta['total_chunks'],
            'complete' => $complete,
        ];
    }

    /**
     * Finalize upload: assemble chunks, verify SHA-256, move to storage.
     *
     * @return array{filename: string, size: int, sha256: string, artifact: array<string, mixed>}
     * @throws \InvalidArgumentException on validation failure
     * @throws \RuntimeException on assembly or verification failure
     */
    public function complete(string $uploadId, string $storagePath): array
    {
        $sessionDir = $this->tmpDir . '/' . $uploadId;
        $metaPath = $sessionDir . '/meta.json';

        if (!is_file($metaPath)) {
            throw new \InvalidArgumentException("Upload session not found: {$uploadId}");
        }

        $meta = $this->readSessionMeta($sessionDir);

        if (count($meta['chunks_received']) < $meta['total_chunks']) {
            $missing = [];
            for ($i = 0; $i < $meta['total_chunks']; $i++) {
                if (!isset($meta['chunks_received'][$i])) {
                    $missing[] = $i;
                }
            }
            throw new \InvalidArgumentException("Missing chunks: " . implode(', ', $missing));
        }

        // Assemble final file
        $finalPath = $storagePath . '/' . $meta['filename'];
        $finalDir = dirname($finalPath);
        if (!is_dir($finalDir)) {
            mkdir($finalDir, 0755, true);
        }

        $finalFp = fopen($finalPath, 'wb');
        if ($finalFp === false) {
            throw new \RuntimeException("Cannot create final file: {$finalPath}");
        }

        if (!flock($finalFp, LOCK_EX)) {
            fclose($finalFp);
            throw new \RuntimeException("Cannot lock final file for writing");
        }

        $hasher = hash_init('sha256');

        for ($i = 0; $i < $meta['total_chunks']; $i++) {
            $chunkPath = $sessionDir . "/chunk_{$i}";
            if (!is_file($chunkPath)) {
                flock($finalFp, LOCK_UN);
                fclose($finalFp);
                @unlink($finalPath);
                throw new \RuntimeException("Chunk file missing during assembly: {$i}");
            }

            $chunkData = file_get_contents($chunkPath);
            if ($chunkData === false) {
                flock($finalFp, LOCK_UN);
                fclose($finalFp);
                @unlink($finalPath);
                throw new \RuntimeException("Failed to read chunk: {$i}");
            }

            fwrite($finalFp, $chunkData);
            hash_update($hasher, $chunkData);
        }

        $actualSha256 = hash_final($hasher);
        flock($finalFp, LOCK_UN);
        fclose($finalFp);

        // Verify SHA-256
        if (!hash_equals($actualSha256, $meta['sha256'])) {
            @unlink($finalPath);
            throw new \RuntimeException("SHA-256 mismatch on finalization: expected {$meta['sha256']}, got {$actualSha256}");
        }

        // Verify size
        $actualSize = filesize($finalPath);
        if ($actualSize !== $meta['total_size']) {
            @unlink($finalPath);
            throw new \RuntimeException("Size mismatch on finalization: expected {$meta['total_size']}, got {$actualSize}");
        }

        // Cleanup session
        $this->cleanupSession($sessionDir);

        return [
            'filename' => $meta['filename'],
            'size' => $actualSize,
            'sha256' => $actualSha256,
            'artifact' => [
                'app' => $meta['app'],
                'version' => $meta['version'],
                'channel' => $meta['channel'],
                'format' => $meta['format'],
                'filename' => $meta['filename'],
                'size' => $actualSize,
                'sha256' => $actualSha256,
                'devices' => $meta['devices'],
                'notes' => $meta['notes'],
            ],
        ];
    }

    /**
     * Abort and cleanup upload session.
     */
    public function abort(string $uploadId): bool
    {
        $sessionDir = $this->tmpDir . '/' . $uploadId;
        if (!is_dir($sessionDir)) {
            return false;
        }
        $this->cleanupSession($sessionDir);
        return true;
    }

    /**
     * Get upload session status.
     *
     * @return array{uploadId: string, filename: string, totalSize: int, totalChunks: int, receivedChunks: int, complete: bool, createdAt: int, updatedAt: int}|null
     */
    public function getStatus(string $uploadId): ?array
    {
        $sessionDir = $this->tmpDir . '/' . $uploadId;
        $metaPath = $sessionDir . '/meta.json';

        if (!is_file($metaPath)) {
            return null;
        }

        $meta = $this->readSessionMeta($sessionDir);

        return [
            'uploadId' => $meta['upload_id'],
            'filename' => $meta['filename'],
            'totalSize' => $meta['total_size'],
            'totalChunks' => $meta['total_chunks'],
            'receivedChunks' => count($meta['chunks_received']),
            'complete' => count($meta['chunks_received']) >= $meta['total_chunks'],
            'createdAt' => $meta['created_at'],
            'updatedAt' => $meta['updated_at'],
        ];
    }

    /**
     * Clean up stale upload sessions (older than $maxAge seconds).
     *
     * @return int number of sessions cleaned up
     */
    public function cleanupStale(int $maxAge = 3600): int
    {
        $count = 0;
        $now = time();
        $entries = scandir($this->tmpDir) ?: [];

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $sessionDir = $this->tmpDir . '/' . $entry;
            if (!is_dir($sessionDir)) {
                continue;
            }
            $metaPath = $sessionDir . '/meta.json';
            if (!is_file($metaPath)) {
                continue;
            }
            $meta = json_decode(file_get_contents($metaPath), true);
            if (!is_array($meta)) {
                continue;
            }
            $updatedAt = (int)($meta['updated_at'] ?? 0);
            if ($now - $updatedAt > $maxAge) {
                $this->cleanupSession($sessionDir);
                $count++;
            }
        }

        return $count;
    }

    /**
     * Read session metadata with file locking.
     */
    private function readSessionMeta(string $sessionDir): array
    {
        $metaPath = $sessionDir . '/meta.json';
        $fp = fopen($metaPath, 'r');
        if ($fp === false) {
            throw new \RuntimeException("Cannot read session meta");
        }
        if (!flock($fp, LOCK_SH)) {
            fclose($fp);
            throw new \RuntimeException("Cannot lock session meta for reading");
        }
        $content = stream_get_contents($fp);
        flock($fp, LOCK_UN);
        fclose($fp);

        $meta = json_decode($content, true);
        if (!is_array($meta)) {
            throw new \RuntimeException("Invalid session meta format");
        }
        return $meta;
    }

    /**
     * Write session metadata atomically.
     */
    private function writeSessionMeta(string $sessionDir, array $meta): void
    {
        $metaPath = $sessionDir . '/meta.json';
        $tmpPath = $metaPath . '.tmp';
        $json = json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $written = file_put_contents($tmpPath, $json, LOCK_EX);
        if ($written === false) {
            throw new \RuntimeException("Failed to write session meta");
        }
        if (!rename($tmpPath, $metaPath)) {
            @unlink($tmpPath);
            throw new \RuntimeException("Failed to atomic rename session meta");
        }
    }

    /**
     * Remove session directory and all contents.
     */
    private function cleanupSession(string $sessionDir): void
    {
        $files = glob($sessionDir . '/*');
        if ($files !== false) {
            foreach ($files as $file) {
                @unlink($file);
            }
        }
        @rmdir($sessionDir);
    }
}