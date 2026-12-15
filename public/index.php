<?php
/**
 * pc_artifact_vault -- Single-entry API + Executive Zero-CDN HTML5 Release Portal
 * PHP 8.2+, zero extensions, flat-file JSON, zero CDNs, zero Google Fonts, zero telemetry.
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/ArtifactSpec.php';
require_once __DIR__ . '/../src/VaultCatalog.php';
require_once __DIR__ . '/../src/ChunkedUploader.php';
require_once __DIR__ . '/../src/AuthGuard.php';

use PcArtifactVault\ArtifactSpec;
use PcArtifactVault\VaultCatalog;
use PcArtifactVault\ChunkedUploader;
use PcArtifactVault\AuthGuard;

// ============================================================
// CONFIGURATION LOADING
// ============================================================
$configPath = __DIR__ . '/../config/vault_config.php';
$config = [
    'admin_token' => '',
    'storage_path' => __DIR__ . '/../storage',
    'catalog_path' => __DIR__ . '/../data/catalog.json',
    'upload_tmp_path' => __DIR__ . '/../uploads_tmp',
    'max_chunk_size' => 5 * 1024 * 1024,
];

if (is_file($configPath)) {
    $fileConfig = include $configPath;
    if (is_array($fileConfig)) {
        $config = array_merge($config, $fileConfig);
    }
}

// Env var overrides
if (($envToken = getenv('VAULT_ADMIN_TOKEN')) !== false) {
    $config['admin_token'] = $envToken;
}
if (($envStorage = getenv('VAULT_STORAGE_PATH')) !== false) {
    $config['storage_path'] = $envStorage;
}
if (($envCatalog = getenv('VAULT_CATALOG_PATH')) !== false) {
    $config['catalog_path'] = $envCatalog;
}
if (($envTmp = getenv('VAULT_UPLOAD_TMP_PATH')) !== false) {
    $config['upload_tmp_path'] = $envTmp;
}

// Ensure directories exist
foreach ([$config['storage_path'], $config['upload_tmp_path'], dirname($config['catalog_path'])] as $dir) {
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
}

// ============================================================
// SERVICE INSTANTIATION
// ============================================================
$catalog = new VaultCatalog($config['catalog_path'], $config['storage_path']);
$uploader = new ChunkedUploader($config['upload_tmp_path'], $config['max_chunk_size']);
$auth = new AuthGuard($config['admin_token']);

// ============================================================
// UTILITY FUNCTIONS
// ============================================================
function jsonResponse(int $status, mixed $data): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

function errorResponse(int $status, string $message, $details = null): never
{
    jsonResponse($status, [
        'error' => true,
        'message' => $message,
        'details' => $details,
    ]);
}

function getRequestBody(): array
{
    $input = file_get_contents('php://input');
    if ($input === '') {
        return [];
    }
    $data = json_decode($input, true);
    return is_array($data) ? $data : [];
}

function getPathParams(string $pattern, string $path): ?array
{
    $regex = '@^' . preg_replace('@\{([a-zA-Z_][a-zA-Z0-9_]*)\}@', '(?P<$1>[^/]+)', $pattern) . '$@';
    if (preg_match($regex, $path, $matches)) {
        return array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
    }
    return null;
}

// ============================================================
// REQUEST ROUTING
// ============================================================
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$requestUri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$requestUri = $requestUri !== false ? $requestUri : '/';

// Normalize: remove base path if any
$basePath = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/');
if ($basePath !== '' && $basePath !== '/') {
    $requestUri = substr($requestUri, strlen($basePath));
}
if ($requestUri === '') {
    $requestUri = '/';
}

// API ROUTES
if (str_starts_with($requestUri, '/api/')) {
    // ---- GET /api/health ----
    if ($method === 'GET' && $requestUri === '/api/health') {
        jsonResponse(200, [
            'status' => 'ok',
            'service' => 'pc_artifact_vault',
            'version' => '1.0.0',
            'php_version' => PHP_VERSION,
            'timestamp' => time(),
        ]);
    }

    // ---- POST /api/auth/verify ----
    if ($method === 'POST' && $requestUri === '/api/auth/verify') {
        $data = getRequestBody();
        $token = $data['token'] ?? null;
        if ($auth->verify($token)) {
            jsonResponse(200, ['authenticated' => true]);
        }
        jsonResponse(401, ['authenticated' => false]);
    }

    // ---- GET /api/artifacts ----
    if ($method === 'GET' && $requestUri === '/api/artifacts') {
        $filters = [
            'q' => $_GET['q'] ?? '',
            'platform' => $_GET['platform'] ?? '',
            'channel' => $_GET['channel'] ?? '',
            'format' => $_GET['format'] ?? '',
            'app' => $_GET['app'] ?? '',
        ];
        $filters = array_filter($filters, fn($v) => $v !== '');
        $artifacts = $catalog->list($filters);
        jsonResponse(200, ['artifacts' => $artifacts]);
    }

    // ---- GET /api/artifacts/{id} ----
    if ($method === 'GET' && ($params = getPathParams('/api/artifacts/{id}', $requestUri)) !== null) {
        $artifact = $catalog->get($params['id']);
        if ($artifact === null) {
            errorResponse(404, "Artifact not found: {$params['id']}");
        }
        jsonResponse(200, $artifact);
    }

    // ---- GET /api/download/{id} ----
    if ($method === 'GET' && ($params = getPathParams('/api/download/{id}', $requestUri)) !== null) {
        $artifact = $catalog->get($params['id']);
        if ($artifact === null) {
            errorResponse(404, "Artifact not found: {$params['id']}");
        }

        $filePath = $config['storage_path'] . '/' . $artifact['filename'];
        if (!is_file($filePath)) {
            errorResponse(404, "Artifact file missing on disk: {$artifact['filename']}");
        }

        $fileSize = (int)$artifact['size'];
        $sha256 = $artifact['sha256'];
        $filename = $artifact['filename'];
        $mimeType = ArtifactSpec::getMimeType($artifact['format']);

        // Increment download counter
        $catalog->incrementDownloads($params['id']);

        // Range header support for resumable downloads
        $start = 0;
        $end = $fileSize - 1;
        $statusCode = 200;

        if (isset($_SERVER['HTTP_RANGE'])) {
            $rangeHeader = $_SERVER['HTTP_RANGE'];
            if (preg_match('/bytes=(\d+)-(\d*)/', $rangeHeader, $matches)) {
                $start = (int)$matches[1];
                $end = $matches[2] !== '' ? (int)$matches[2] : $fileSize - 1;
                if ($start >= $fileSize || $end >= $fileSize || $start > $end) {
                    header('Content-Range: bytes */' . $fileSize);
                    errorResponse(416, 'Range not satisfiable');
                }
                $statusCode = 206;
            }
        }

        $contentLength = $end - $start + 1;

        header('Content-Type: ' . $mimeType);
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . $contentLength);
        header('Accept-Ranges: bytes');
        header('ETag: "' . $sha256 . '"');
        header('X-Checksum-SHA256: ' . $sha256);
        header('Cache-Control: public, max-age=31536000, immutable');
        if ($statusCode === 206) {
            header('Content-Range: bytes ' . $start . '-' . $end . '/' . $fileSize);
        }
        http_response_code($statusCode);

        // Stream file
        $fp = fopen($filePath, 'rb');
        if ($fp === false) {
            errorResponse(500, 'Failed to open file for reading');
        }

        if ($start > 0) {
            fseek($fp, $start);
        }

        $bufferSize = 8192;
        $remaining = $contentLength;

        while ($remaining > 0 && !feof($fp) && (connection_status() === CONNECTION_NORMAL)) {
            $readSize = min($bufferSize, $remaining);
            $data = fread($fp, $readSize);
            if ($data === false || $data === '') {
                break;
            }
            echo $data;
            $remaining -= strlen($data);
            @flush();
        }

        fclose($fp);
        exit;
    }

    // ---- POST /api/upload/init ----
    if ($method === 'POST' && $requestUri === '/api/upload/init') {
        if (!$auth->check()) exit;
        $data = getRequestBody();

        try {
            $result = $uploader->init($data);
            jsonResponse(200, $result);
        } catch (\InvalidArgumentException $e) {
            errorResponse(400, $e->getMessage());
        } catch (\RuntimeException $e) {
            errorResponse(500, $e->getMessage());
        }
    }

    // ---- POST /api/upload/chunk ----
    if ($method === 'POST' && $requestUri === '/api/upload/chunk') {
        if (!$auth->check()) exit;

        $uploadId = $_GET['upload_id'] ?? '';
        $chunkIndex = isset($_GET['chunk_index']) ? (int)$_GET['chunk_index'] : -1;

        if ($uploadId === '' || $chunkIndex < 0) {
            errorResponse(400, 'Missing upload_id or chunk_index');
        }

        $chunkData = file_get_contents('php://input');
        if ($chunkData === false) {
            errorResponse(400, 'No chunk data received');
        }

        try {
            $result = $uploader->receiveChunk($uploadId, $chunkIndex, $chunkData);
            jsonResponse(200, $result);
        } catch (\InvalidArgumentException $e) {
            errorResponse(400, $e->getMessage());
        } catch (\RuntimeException $e) {
            errorResponse(500, $e->getMessage());
        }
    }

    // ---- POST /api/upload/complete ----
    if ($method === 'POST' && $requestUri === '/api/upload/complete') {
        if (!$auth->check()) exit;
        $data = getRequestBody();

        $uploadId = $data['upload_id'] ?? '';
        if ($uploadId === '') {
            errorResponse(400, 'Missing upload_id');
        }

        try {
            $result = $uploader->complete($uploadId, $config['storage_path']);
            // Create catalog entry
            $artifact = $catalog->create($result['artifact']);
            jsonResponse(200, ['artifact' => $artifact]);
        } catch (\InvalidArgumentException $e) {
            errorResponse(400, $e->getMessage());
        } catch (\RuntimeException $e) {
            errorResponse(500, $e->getMessage());
        }
    }

    // ---- POST /api/artifacts/upload (single-shot multipart) ----
    if ($method === 'POST' && $requestUri === '/api/artifacts/upload') {
        if (!$auth->check()) exit;

        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            errorResponse(400, 'No file uploaded or upload error');
        }

        $file = $_FILES['file'];
        $app = trim($_POST['app'] ?? '');
        $version = trim($_POST['version'] ?? '');
        $channel = trim($_POST['channel'] ?? '');
        $format = trim($_POST['format'] ?? '');
        $devices = json_decode($_POST['devices'] ?? '[]', true);
        $notes = $_POST['notes'] ?? null;

        try {
            ArtifactSpec::validateVersion($version);
            ArtifactSpec::validateChannel($channel);
            ArtifactSpec::validateFormat($format);
            $devices = ArtifactSpec::validateDevices(is_array($devices) ? $devices : []);
            $notes = ArtifactSpec::validateNotes($notes);

            $filename = ArtifactSpec::sanitizeFilename($file['name']);
            $tmpPath = $file['tmp_name'];
            $size = $file['size'];

            // Compute SHA-256
            $sha256 = hash_file('sha256', $tmpPath);

            // Move to storage
            $destPath = $config['storage_path'] . '/' . $filename;
            if (!move_uploaded_file($tmpPath, $destPath)) {
                errorResponse(500, 'Failed to move uploaded file to storage');
            }

            // Verify size
            if (filesize($destPath) !== $size) {
                @unlink($destPath);
                errorResponse(500, 'File size mismatch after move');
            }

            // Create catalog entry
            $artifact = $catalog->create([
                'app' => $app,
                'version' => $version,
                'channel' => $channel,
                'format' => $format,
                'filename' => $filename,
                'size' => $size,
                'sha256' => $sha256,
                'devices' => $devices,
                'notes' => $notes,
            ]);

            jsonResponse(201, ['artifact' => $artifact]);
        } catch (\InvalidArgumentException $e) {
            errorResponse(400, $e->getMessage());
        } catch (\RuntimeException $e) {
            errorResponse(500, $e->getMessage());
        }
    }

    // ---- POST /api/artifacts/bulk-upload (multi-file) ----
    if ($method === 'POST' && $requestUri === '/api/artifacts/bulk-upload') {
        if (!$auth->check()) exit;

        $app = trim($_POST['app'] ?? '');
        $version = trim($_POST['version'] ?? '');
        $channel = trim($_POST['channel'] ?? '');
        $notes = $_POST['notes'] ?? null;
        $devicesRaw = $_POST['devices'] ?? '';
        $devices = is_array($devicesRaw) ? $devicesRaw : array_filter(array_map('trim', explode(',', (string)$devicesRaw)));

        try {
            ArtifactSpec::validateVersion($version);
            ArtifactSpec::validateChannel($channel);
            $devices = ArtifactSpec::validateDevices(is_array($devices) ? $devices : []);
            $notes = ArtifactSpec::validateNotes($notes);
        } catch (\InvalidArgumentException $e) {
            errorResponse(400, $e->getMessage());
        }

        if (!isset($_FILES['files']) || !is_array($_FILES['files']['name'])) {
            errorResponse(400, 'No files uploaded');
        }

        $created = [];
        $errors = [];

        $fileCount = count($_FILES['files']['name']);
        if ($fileCount === 0) {
            errorResponse(400, 'No files uploaded');
        }

        for ($i = 0; $i < $fileCount; $i++) {
            $file = [
                'name'     => $_FILES['files']['name'][$i] ?? '',
                'tmp_name' => $_FILES['files']['tmp_name'][$i] ?? '',
                'error'    => $_FILES['files']['error'][$i] ?? UPLOAD_ERR_NO_FILE,
                'size'     => $_FILES['files']['size'][$i] ?? 0,
            ];

            if ($file['error'] !== UPLOAD_ERR_OK || $file['tmp_name'] === '' || !is_uploaded_file($file['tmp_name'])) {
                $errors[] = ['file' => $file['name'], 'error' => 'Upload error or missing file'];
                continue;
            }

            $originalName = $file['name'];
            $format = ArtifactSpec::detectFormatFromFilename($originalName);
            if ($format === null) {
                $errors[] = ['file' => $originalName, 'error' => 'Unsupported file format'];
                continue;
            }

            try {
                ArtifactSpec::validateFormat($format);
                $filename = ArtifactSpec::sanitizeFilename($originalName);
                $size = $file['size'];
                $sha256 = hash_file('sha256', $file['tmp_name']);

                $destPath = $config['storage_path'] . '/' . $filename;
                if (!move_uploaded_file($file['tmp_name'], $destPath)) {
                    $errors[] = ['file' => $originalName, 'error' => 'Failed to move file to storage'];
                    continue;
                }

                if (filesize($destPath) !== $size) {
                    @unlink($config['storage_path'] . '/' . $file['name']);
                    $errors[] = ['file' => $originalName, 'error' => 'File size mismatch after move'];
                    continue;
                }

                $artifact = $catalog->create([
                    'app' => $app,
                    'version' => $version,
                    'channel' => $channel,
                    'format' => $format,
                    'filename' => $filename,
                    'size' => $size,
                    'sha256' => $sha256,
                    'devices' => $devices,
                    'notes' => $notes,
                ]);

                $created[] = $artifact;
            } catch (\InvalidArgumentException $e) {
                @unlink($config['storage_path'] . '/' . $file['name']);
                $errors[] = ['file' => $originalName, 'error' => $e->getMessage()];
            } catch (\RuntimeException $e) {
                @unlink($config['storage_path'] . '/' . $file['name']);
                $errors[] = ['file' => $originalName, 'error' => $e->getMessage()];
            }
        }

        jsonResponse(201, [
            'created' => $created,
            'created_count' => count($created),
            'errors' => $errors,
            'error_count' => count($errors),
        ]);
    }

    // ---- DELETE /api/artifacts/{id} ----
    if ($method === 'DELETE' && ($params = getPathParams('/api/artifacts/{id}', $requestUri)) !== null) {
        if (!$auth->check()) exit;

        $deleted = $catalog->delete($params['id']);
        if (!$deleted) {
            errorResponse(404, "Artifact not found: {$params['id']}");
        }
        jsonResponse(200, ['deleted' => true, 'id' => $params['id']]);
    }

    // ---- API not found ----
    errorResponse(404, 'API endpoint not found');
}

// ============================================================
// EXECUTIVE ZERO-CDN HTML5 UI
// ============================================================
// Serve the Executive Portal for all other routes
$stats = $catalog->getStats();
$apps = $catalog->getApps();
$allArtifacts = $catalog->list([]);

// Format bytes for display
function fmtBytes(int $bytes): string
{
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = 0;
    while ($bytes >= 1024 && $i < count($units) - 1) {
        $bytes /= 1024;
        $i++;
    }
    return round($bytes, 1) . ' ' . $units[$i];
}

// Format timestamp
function fmtDate(int $ts): string
{
    return date('Y-m-d H:i', $ts);
}

function platformIcon(string $platform, string $format): string
{
    return match (strtolower($platform)) {
        'android' => 'AND',
        'linux' => 'LNX',
        'windows' => 'WIN',
        'macos' => 'MAC',
        default => strtoupper(substr($format, 0, 4)),
    };
}

function channelBadge(string $channel): string
{
    $c = htmlspecialchars(strtolower($channel), ENT_QUOTES, 'UTF-8');
    return '<span class="channel-badge channel-' . $c . '">' . htmlspecialchars(strtoupper($channel), ENT_QUOTES, 'UTF-8') . '</span>';
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="dark" data-calm="false">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="dark light">
    <meta name="description" content="pc_artifact_vault | Executive Release & Installer Download Portal">
    <meta name="theme-color" content="#7C3AED">
    <title>pc_artifact_vault | Release Portal</title>
    <style>
/* ============================================================
   MATERIAL 3 EXPRESSIVE LIQUID GLASS THEME
   Royal Violet (#7C3AED) + Cobalt (#2563EB) + Cyan (#06B6D4)
   Dark / Light / High Contrast AAA + Calm Mode
   ============================================================ */

:root {
    /* Material 3 Expressive Palette -- Cordon/Royal Violet #7C3AED + Cobalt #2563EB + Cyan #06B6D4 */
    --violet-50:  #faf5ff;
    --violet-100: #f3e8ff;
    --violet-200: #e9d5ff;
    --violet-300: #d8b4fe;
    --violet-400: #c084fc;
    --violet-500: #a855f7;
    --violet-600: #7c3aed;  /* CORDON / ROYAL VIOLET (primary) */
    --violet-700: #6d28d9;
    --violet-800: #5b21b6;
    --violet-900: #4c1d95;
    --violet-950: #2e1065;

    --cobalt-50:  #eff6ff;
    --cobalt-100: #dbeafe;
    --cobalt-200: #bfdbfe;
    --cobalt-300: #93c5fd;
    --cobalt-400: #60a5fa;
    --cobalt-500: #3b82f6;
    --cobalt-600: #2563eb;  /* COBALT (secondary) */
    --cobalt-700: #1d4ed8;
    --cobalt-800: #1e40af;
    --cobalt-900: #1e3a8a;
    --cobalt-950: #172554;

    --cyan-50:  #f0fdfa;
    --cyan-100: #ccfbf1;
    --cyan-200: #99f6e4;
    --cyan-300: #5eead4;
    --cyan-400: #22d3ee;
    --cyan-500: #06b6d4;  /* CYAN (tertiary) */
    --cyan-600: #0891b2;
    --cyan-700: #0e7490;
    --cyan-800: #155e75;
    --cyan-900: #164e63;
    --cyan-950: #083344;

    /* Neutral */
    --neutral-0: #ffffff;
    --neutral-10: #fafafa;
    --neutral-50: #f5f5f5;
    --neutral-100: #ededed;
    --neutral-200: #e3e3e3;
    --neutral-300: #d4d4d8;
    --neutral-400: #a1a1aa;
    --neutral-500: #71717a;
    --neutral-600: #57575e;
    --neutral-700: #3f3f46;
    --neutral-800: #27272a;
    --neutral-900: #18181b;
    --neutral-950: #0a0a0f;

    /* Glass tokens (Liquid Glass) */
    --glass-bg:        color-mix(in srgb, var(--neutral-0) 12%, transparent);
    --glass-border:    color-mix(in srgb, var(--neutral-0) 28%, transparent);
    --glass-border-hov: color-mix(in srgb, var(--neutral-0) 40%, transparent);
    --glass-shadow:    0 8px 32px color-mix(in srgb, #000000 30%, transparent);
    --glass-shadow-inset: inset 0 0 0 1px color-mix(in srgb, var(--neutral-0) 20%, transparent);
    --glass-backdrop:  blur(20px) saturate(160%);

    /* ===== DARK THEME (DEFAULT) ===== */
    --bg-primary:   var(--neutral-950);
    --bg-secondary: var(--neutral-900);
    --bg-tertiary:  var(--neutral-800);
    --bg-card:      color-mix(in srgb, var(--neutral-900) 70%, transparent);
    --bg-hover:     var(--neutral-800);
    --bg-input:     color-mix(in srgb, var(--neutral-0) 6%, transparent);

    --fg-primary:   var(--neutral-0);
    --fg-secondary: var(--neutral-300);
    --fg-muted:     var(--neutral-500);
    --fg-subtle:    var(--neutral-600);

    --border-primary:   var(--glass-border);
    --border-secondary: var(--glass-border-hov);
    --border-focus:     var(--violet-600);

    --accent-primary:   var(--violet-600);
    --accent-primary-hover: var(--violet-700);
    --accent-secondary: var(--cobalt-600);
    --accent-secondary-hover: var(--cobalt-700);
    --accent-tertiary:  var(--cyan-600);
    --accent-tertiary-hover: var(--cyan-700);

    --badge-stable-bg:   color-mix(in srgb, var(--cyan-950) 15%, transparent);
    --badge-stable-fg:   var(--cyan-400);
    --badge-beta-bg:     color-mix(in srgb, var(--cobalt-950) 15%, transparent);
    --badge-beta-fg:     var(--cobalt-400);
    --badge-nightly-bg:  color-mix(in srgb, var(--violet-950) 15%, transparent);
    --badge-nightly-fg:  var(--violet-400);

    --shadow-sm:  0 1px 3px color-mix(in srgb, #000 40%, transparent);
    --shadow-md:  0 4px 16px color-mix(in srgb, #000 35%, transparent);
    --shadow-lg:  var(--glass-shadow);

    --radius-sm: 6px;
    --radius-md: 10px;
    --radius-lg: 16px;
    --radius-xl: 24px;  /* rounded 24px cards */
    --radius-pill: 9999px;

    --transition-fast: 120ms ease;
    --transition-normal: 200ms ease;
    --transition-slow: 300ms ease;

    --font-sans: system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
    --font-mono: ui-monospace, SFMono-Regular, 'SF Mono', Menlo, Consolas, monospace;
}

/* ===== LIGHT THEME ===== */
[data-theme="light"] {
    --bg-primary:   var(--neutral-10);
    --bg-secondary: var(--neutral-50);
    --bg-tertiary:  var(--neutral-100);
    --bg-card:      var(--neutral-0);
    --bg-hover:     var(--neutral-200);
    --bg-input:     var(--neutral-0);

    --fg-primary:   var(--neutral-900);
    --fg-secondary: var(--neutral-700);
    --fg-muted:     var(--neutral-500);
    --fg-subtle:    var(--neutral-600);

    --border-primary:   var(--glass-border);
    --border-secondary: var(--glass-border-hov);
    --border-focus:     var(--violet-600);

    --badge-stable-bg:   color-mix(in srgb, var(--cyan-950) 12%, transparent);
    --badge-stable-fg:   var(--cyan-800);
    --badge-beta-bg:     color-mix(in srgb, var(--cobalt-950) 12%, transparent);
    --badge-beta-fg:     var(--cobalt-800);
    --badge-nightly-bg:  color-mix(in srgb, var(--violet-950) 12%, transparent);
    --badge-nightly-fg:  var(--violet-800);

    --shadow-sm:  0 1px 3px color-mix(in srgb, #000 8%, transparent);
    --shadow-md:  0 4px 16px color-mix(in srgb, #000 6%, transparent);
    --shadow-lg:  var(--glass-shadow);
}

/* ===== HIGH CONTRAST AAA THEME ===== */
[data-theme="high-contrast"] {
    --bg-primary:   #000000;
    --bg-secondary: #0a0a0a;
    --bg-tertiary:  #1a1a1a;
    --bg-card:      #000000;
    --bg-hover:     #1a1a1a;
    --bg-input:     #0a0a0a;

    --fg-primary:   #ffffff;
    --fg-secondary: #e0e0e0;
    --fg-muted:     #b0b0b0;
    --fg-subtle:    #808080;

    --border-primary:   #404040;
    --border-secondary: #606060;
    --border-focus:     #00ffff;

    --accent-primary:   #aa00ff;
    --accent-primary-hover: #cc33ff;
    --accent-secondary: #00ffff;
    --accent-secondary-hover: #33ffff;

    --badge-stable-bg:   #004000;
    --badge-stable-fg:   #00ff00;
    --badge-beta-bg:     #402000;
    --badge-beta-fg:     #ffaa00;
    --badge-nightly-bg:  #400040;
    --badge-nightly-fg:  #ff00ff;

    --shadow-sm:  0 0 0 1px #404040;
    --shadow-md:  0 0 0 2px #404040;
    --shadow-lg:  0 0 0 3px #404040;
}

/* ===== CALM MODE (reduces motion, saturation, contrast) ===== */
html.calm-mode {
    --accent-primary:   #6b4db8;
    --accent-secondary: #0099aa;
    --shadow-sm:  none;
    --shadow-md:  none;
    --shadow-lg:  none;
    --transition-fast: 0ms;
    --transition-normal: 0ms;
    --transition-slow: 0ms;
}

html[data-calm="true"],
html[data-calm="true"] *,
html[data-calm="true"] *::before,
html[data-calm="true"] *::after,
html.calm-mode *,
html.calm-mode *::before,
html.calm-mode *::after {
    animation-duration: 0.01ms !important;
    animation-iteration-count: 1 !important;
    transition-duration: 0.01ms !important;
    scroll-behavior: auto !important;
}
html[data-calm="true"] { filter: saturate(0.72) contrast(0.95); }

/* ============================================================
   BASE RESET & TYPOGRAPHY
   ============================================================ */
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

html { font-size: 16px; -webkit-font-smoothing: antialiased; -moz-osx-font-smoothing: grayscale; }

body {
    font-family: var(--font-sans);
    font-size: 1rem;
    line-height: 1.6;
    color: var(--fg-primary);
    background: var(--bg-primary);
    min-height: 100vh;
    transition: background-color var(--transition-normal), color var(--transition-normal);
}

a { color: var(--accent-tertiary); text-decoration: none; transition: color var(--transition-fast); }
a:hover { color: var(--accent-tertiary-hover); text-decoration: underline; }

:focus-visible {
    outline: 2px solid var(--border-focus);
    outline-offset: 2px;
}

/* ============================================================
   LIQUID GLASS UTILITIES
   ============================================================ */
.glass-panel {
    background: var(--glass-bg);
    border: 1px solid var(--border-primary);
    border-radius: var(--radius-xl);
    backdrop-filter: var(--glass-backdrop);
    -webkit-backdrop-filter: var(--glass-backdrop);
    box-shadow: var(--shadow-lg);
}

.glass-card {
    background: var(--glass-bg);
    border: 1px solid var(--border-primary);
    border-radius: var(--radius-xl);
    backdrop-filter: var(--glass-backdrop);
    -webkit-backdrop-filter: var(--glass-backdrop);
    box-shadow: var(--shadow-lg);
    transition: border-color var(--transition-fast), box-shadow var(--transition-fast), transform var(--transition-fast);
}

.glass-card:hover {
    border-color: var(--border-secondary);
    box-shadow: var(--glass-shadow);
    transform: translateY(-2px);
}

/* ============================================================
   LAYOUT
   ============================================================ */
.app-shell { display: flex; flex-direction: column; width: 100%; }

/* ---- Top Executive KPI Strip ---- */
.kpi-strip {
    background: var(--glass-bg);
    border-bottom: 1px solid var(--border-primary);
    padding: 0.75rem 1.5rem;
    position: sticky;
    top: 0;
    z-index: 100;
    backdrop-filter: var(--glass-backdrop);
    -webkit-backdrop-filter: var(--glass-backdrop);
}

/* ---- Main Content ---- */
.main-content { flex: 1; padding: 1.5rem; max-width: 1400px; margin: 0 auto; width: 100%; }

/* ---- Header Bar ---- */
.header-bar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    margin-bottom: 1.5rem;
}

.brand { display: flex; align-items: center; gap: 0.75rem; }

.brand-logo {
    width: 40px; height: 40px;
    background: linear-gradient(135deg, var(--accent-primary) 0%, var(--accent-secondary) 100%);
    border-radius: var(--radius-lg);
    display: flex; align-items: center; justify-content: center;
    color: white; font-weight: 800; font-size: 1.125rem;
    box-shadow: var(--shadow-md);
}

.brand-text { display: flex; flex-direction: column; }
.brand-title { font-size: 1.25rem; font-weight: 800; color: var(--fg-primary); letter-spacing: -0.02em; }
.brand-subtitle { font-size: 0.75rem; color: var(--fg-muted); text-transform: uppercase; letter-spacing: 0.1em; }

.header-actions { display: flex; align-items: center; gap: 0.75rem; flex-wrap: wrap; }

/* ---- Theme Switcher ---- */
.theme-switcher { display: flex; gap: 0.5rem; }
.theme-btn {
    padding: 0.5rem 0.875rem;
    border: 1px solid var(--border-primary);
    background: var(--glass-bg);
    color: var(--fg-secondary);
    border-radius: var(--radius-pill);
    font-size: 0.8125rem;
    font-weight: 500;
    cursor: pointer;
    transition: all var(--transition-fast);
    backdrop-filter: blur(10px);
    -webkit-backdrop-filter: blur(10px);
}
.theme-btn:hover { border-color: var(--border-secondary); background: var(--bg-hover); color: var(--fg-primary); }
.theme-btn.active {
    background: var(--accent-primary);
    border-color: var(--accent-primary);
    color: white;
    box-shadow: var(--shadow-md);
}
.theme-btn.active[data-theme="light"] { background: var(--violet-600); border-color: var(--violet-600); }
.theme-btn.active[data-theme="high-contrast"] { background: var(--accent-secondary); border-color: var(--accent-secondary); color: #000; }

/* ---- Calm Toggle ---- */
.calm-toggle { display: flex; align-items: center; gap: 0.5rem; }
.calm-toggle label { display: flex; align-items: center; gap: 0.5rem; cursor: pointer; font-size: 0.8125rem; color: var(--fg-secondary); }
.calm-toggle input[type="checkbox"] { width: 1.25rem; height: 0.75rem; accent-color: var(--accent-primary); cursor: pointer; }

/* ---- Upload Button ---- */
.btn { display: inline-flex; align-items: center; justify-content: center; gap: 0.5rem; padding: 0.625rem 1.125rem; font-size: 0.875rem; font-weight: 600; border-radius: var(--radius-pill); border: 1px solid transparent; cursor: pointer; transition: all var(--transition-fast); text-decoration: none; white-space: nowrap; backdrop-filter: blur(10px); -webkit-backdrop-filter: blur(10px); }
.btn-primary { background: var(--accent-primary); color: white; border-color: var(--accent-primary); }
.btn-primary:hover { background: var(--accent-primary-hover); border-color: var(--accent-primary-hover); color: white; text-decoration: none; box-shadow: var(--shadow-md); }
.btn-secondary { background: var(--glass-bg); color: var(--fg-primary); border-color: var(--border-primary); }
.btn-secondary:hover { background: var(--bg-hover); border-color: var(--border-secondary); }
.btn-ghost { background: transparent; color: var(--fg-secondary); border-color: transparent; }
.btn-ghost:hover { background: var(--bg-hover); color: var(--fg-primary); }
.btn-sm { padding: 0.375rem 0.75rem; font-size: 0.8125rem; }
.btn-icon { padding: 0.5rem; }
.btn:disabled { opacity: 0.5; cursor: not-allowed; }

/* ============================================================
   FILTER BAR
   ============================================================ */
.filter-bar {
    background: var(--bg-card);
    border: 1px solid var(--border-primary);
    border-radius: var(--radius-lg);
    padding: 1rem 1.25rem;
    margin-bottom: 1.5rem;
    display: flex;
    flex-wrap: wrap;
    gap: 1rem;
    align-items: center;
}

.search-wrapper { flex: 1; min-width: 240px; position: relative; }
.search-input {
    width: 100%;
    padding: 0.625rem 1rem 0.625rem 2.75rem;
    background: var(--bg-input);
    border: 1px solid var(--border-primary);
    border-radius: var(--radius-md);
    color: var(--fg-primary);
    font-size: 0.9375rem;
    transition: border-color var(--transition-fast), box-shadow var(--transition-fast);
}
.search-input:focus { border-color: var(--border-focus); box-shadow: 0 0 0 3px color-mix(in srgb, var(--accent-primary) 25%, transparent); outline: none; }
.search-input::placeholder { color: var(--fg-subtle); }
.search-icon { position: absolute; left: 0.875rem; top: 50%; transform: translateY(-50%); color: var(--fg-subtle); pointer-events: none; }

.filter-pills { display: flex; flex-wrap: wrap; gap: 0.5rem; }
.filter-pill {
    padding: 0.4375rem 0.875rem;
    background: var(--bg-input);
    border: 1px solid var(--border-primary);
    border-radius: 9999px;
    font-size: 0.8125rem;
    font-weight: 500;
    color: var(--fg-secondary);
    cursor: pointer;
    transition: all var(--transition-fast);
}
.filter-pill:hover { border-color: var(--border-secondary); color: var(--fg-primary); background: var(--bg-hover); }
.filter-pill.active {
    background: var(--accent-primary);
    border-color: var(--accent-primary);
    color: white;
}
.filter-pill.active[data-type="platform"][data-value="android"] { background: #4f46e5; border-color: #4f46e5; }
.filter-pill.active[data-type="platform"][data-value="linux"] { background: #059669; border-color: #059669; }
.filter-pill.active[data-type="platform"][data-value="windows"] { background: #0067b8; border-color: #0067b8; }
.filter-pill.active[data-type="platform"][data-value="macos"] { background: #1d1d1f; border-color: #1d1d1f; }
.filter-pill.active[data-type="platform"][data-value="archive"] { background: #6b7280; border-color: #6b7280; }
.filter-pill.active[data-type="channel"][data-value="stable"] { background: var(--accent-secondary); border-color: var(--accent-secondary); color: #000; }
.filter-pill.active[data-type="channel"][data-value="beta"] { background: #f59e0b; border-color: #f59e0b; }
.filter-pill.active[data-type="channel"][data-value="nightly"] { background: #a855f7; border-color: #a855f7; }

/* ============================================================
   VIEW TOGGLE / ARTIFACT GRID / TABLE
   ============================================================ */
.view-toggle { display: flex; gap: 0.25rem; margin-bottom: 1rem; }
.view-btn { padding: 0.5rem; background: var(--bg-card); border: 1px solid var(--border-primary); border-radius: var(--radius-md); color: var(--fg-secondary); cursor: pointer; transition: all var(--transition-fast); }
.view-btn:hover { background: var(--bg-hover); color: var(--fg-primary); }
.view-btn.active { background: var(--accent-primary); border-color: var(--accent-primary); color: white; }

/* ---- Grid View ---- */
.artifact-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(340px, 1fr)); gap: 1rem; }

.artifact-card {
    background: var(--bg-card);
    border: 1px solid var(--border-primary);
    border-radius: var(--radius-lg);
    overflow: hidden;
    transition: border-color var(--transition-fast), box-shadow var(--transition-fast), transform var(--transition-fast);
    display: flex; flex-direction: column;
}
.artifact-card:hover { border-color: var(--border-secondary); box-shadow: var(--shadow-lg); transform: translateY(-2px); }

.card-header { display: flex; align-items: flex-start; justify-content: space-between; padding: 1rem 1.25rem 0; }
.card-app-info { display: flex; align-items: center; gap: 0.75rem; min-width: 0; flex: 1; }
.card-platform-icon { flex-shrink: 0; color: var(--accent-secondary); }
.card-app-name { font-weight: 700; font-size: 1rem; color: var(--fg-primary); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.card-version-channel { display: flex; flex-direction: column; align-items: flex-end; gap: 0.25rem; flex-shrink: 0; }
.card-version { font-family: var(--font-mono); font-size: 0.8125rem; font-weight: 600; color: var(--fg-primary); background: var(--bg-input); padding: 0.125rem 0.5rem; border-radius: var(--radius-sm); border: 1px solid var(--border-primary); }

.card-body { padding: 1rem 1.25rem; display: grid; grid-template-columns: repeat(2, 1fr); gap: 0.75rem; font-size: 0.8125rem; }
.card-field { display: flex; flex-direction: column; gap: 0.125rem; }
.card-field-label { font-size: 0.6875rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.08em; color: var(--fg-subtle); }
.card-field-value { color: var(--fg-primary); font-family: var(--font-mono); word-break: break-all; }
.card-field-value.copied { color: var(--accent-secondary); }

.card-devices { grid-column: 1 / -1; }
.device-tags { display: flex; flex-wrap: wrap; gap: 0.375rem; margin-top: 0.25rem; }
.device-tag { font-size: 0.6875rem; font-weight: 500; padding: 0.125rem 0.5rem; background: var(--bg-input); border: 1px solid var(--border-primary); border-radius: var(--radius-sm); color: var(--fg-secondary); }

.card-notes { grid-column: 1 / -1; max-height: 80px; overflow: hidden; }
.notes-text { font-size: 0.8125rem; color: var(--fg-muted); line-height: 1.5; display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; }

.card-footer { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.75rem; padding: 0.75rem 1.25rem 1rem; border-top: 1px solid var(--border-primary); background: var(--bg-tertiary); }

.download-btn { flex: 1; min-width: 140px; }
.sha256-btn { flex: 1; min-width: 140px; }
.expand-btn { flex: 0 0 auto; }

/* ---- Table View ---- */
.artifact-table-wrapper { overflow-x: auto; border: 1px solid var(--border-primary); border-radius: var(--radius-lg); background: var(--bg-card); }
.artifact-table { width: 100%; border-collapse: collapse; font-size: 0.875rem; }
.artifact-table th, .artifact-table td { padding: 0.875rem 1rem; text-align: left; border-bottom: 1px solid var(--border-primary); }
.artifact-table th { background: var(--bg-tertiary); font-weight: 600; font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.08em; color: var(--fg-subtle); }
.artifact-table tr:last-child td { border-bottom: none; }
.artifact-table tr:hover td { background: var(--bg-hover); }
.artifact-table .app-cell { display: flex; align-items: center; gap: 0.75rem; min-width: 200px; }
.artifact-table .app-name { font-weight: 600; color: var(--fg-primary); }
.artifact-table .version-cell { font-family: var(--font-mono); font-weight: 600; white-space: nowrap; }
.artifact-table .size-cell { font-family: var(--font-mono); white-space: nowrap; }
.artifact-table .sha256-cell { font-family: var(--font-mono); font-size: 0.75rem; max-width: 200px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.artifact-table .actions-cell { white-space: nowrap; }
.artifact-table .action-btn { margin-right: 0.5rem; }

/* ============================================================
   MODAL (Admin Sign-In)
   ============================================================ */
.modal-overlay {
    position: fixed; inset: 0; background: rgba(0,0,0,0.7); backdrop-filter: blur(4px);
    display: flex; align-items: center; justify-content: center; padding: 1.5rem;
    z-index: 1000; opacity: 0; visibility: hidden; transition: opacity var(--transition-normal), visibility var(--transition-normal);
}
.modal-overlay.open { opacity: 1; visibility: visible; }

.modal {
    background: var(--bg-card); border: 1px solid var(--border-primary); border-radius: var(--radius-xl);
    width: 100%; max-width: 640px; max-height: 90vh; overflow-y: auto;
    box-shadow: var(--shadow-lg); transform: translateY(20px); transition: transform var(--transition-normal);
}
.modal-overlay.open .modal { transform: translateY(0); }

.modal-header { display: flex; align-items: chamber; justify-content: space-between; padding: 1.25rem 1.5rem; border-bottom: 1px solid var(--border-primary); }
.modal-title { font-size: 1.125rem; font-weight: 700; color: var(--fg-primary); }
.modal-close { background: none; border: none; color: var(--fg-muted); font-size: 1.5rem; line-height: 1; cursor: pointer; padding: 0.25rem; transition: color var(--transition-fast); }
.modal-close:hover { color: var(--fg-primary); }

.modal-body { padding: 1.5rem; }

.form-group { margin-bottom: 1.25rem; }
.form-label { display: block; font-size: 0.8125rem; font-weight: 600; color: var(--fg-secondary); margin-bottom: 0.5rem; }
.form-input, .form-select, .form-textarea {
    width: 100%; padding: 0.625rem 0.875rem; background: var(--bg-input); border: 1px solid var(--border-primary);
    border-radius: var(--radius-md); color: var(--fg-primary); font-size: 0.9375rem; font-family: inherit;
    transition: border-color var(--transition-fast), box-shadow var(--transition-fast);
}
.form-input:focus, .form-select:focus, .form-textarea:focus { border-color: var(--border-focus); box-shadow: 0 0 0 3px color-mix(in srgb, var(--accent-primary) 25%, transparent); outline: none; }
.form-input::placeholder, .form-textarea::placeholder { color: var(--fg-subtle); }
.form-select { cursor: pointer; appearance: none; background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16' viewBox='0 0 24 24' fill='none' stroke='%2371717a' stroke-width='2'%3E%3Cpath d='M6 9l6 6 6-6'/%3E%3C/svg%3E"); background-repeat: no-repeat; background-position: right 0.75rem center; padding-right: 2.5rem; }
.form-textarea { min-height: 100px; resize: vertical; font-family: var(--font-sans); }
.form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; }
.form-row > .form-group { margin-bottom: 0; }

/* ---- Drag Drop Zone ---- */
.drop-zone {
    border: 2px dashed var(--border-secondary); border-radius: var(--radius-lg);
    padding: 2.5rem 1.5rem; text-align: center; cursor: pointer;
    transition: all var(--transition-fast); background: var(--bg-input);
}
.drop-zone:hover, .drop-zone.drag-active { border-color: var(--accent-primary); background: color-mix(in srgb, var(--accent-primary) 10%, var(--bg-input)); }
.drop-zone-icon { width: 48px; height: 48px; margin: 0 auto 1rem; color: var(--fg-subtle); transition: color var(--transition-fast); }
.drop-zone:hover .drop-zone-icon, .drop-zone.drag-active .drop-zone-icon { color: var(--accent-primary); }
.drop-zone-text { font-size: 0.9375rem; color: var(--fg-secondary); }
.drop-zone-hint { font-size: 0.75rem; color: var(--fg-subtle); margin-top: 0.5rem; }

/* ---- Upload Progress ---- */
.upload-progress { display: none; margin-top: 1.25rem; }
.upload-progress.visible { display: block; }
.progress-bar { height: 8px; background: var(--bg-input); border-radius: 9999px; overflow: hidden; margin-bottom: 0.5rem; }
.progress-fill { height: 100%; background: linear-gradient(90deg, var(--accent-primary), var(--accent-secondary)); border-radius: 9999px; width: 0%; transition: width 0.3s ease; }
.progress-info { display: flex; justify-content: space-between; font-size: 0.8125rem; color: var(--fg-secondary); }
.progress-status { font-weight: 600; color: var(--fg-primary); }

.modal-footer { display: flex; justify-content: flex-end; gap: 0.75rem; padding: 1rem 1.5rem; border-top: 1px solid var(--border-primary); background: var(--bg-tertiary); border-radius: 0 0 var(--radius-xl) var(--radius-xl); }

/* ============================================================
   TOAST NOTIFICATIONS
   ============================================================ */
.toast-container { position: fixed; bottom: 1.5rem; right: 1.5rem; z-index: 2000; display: flex; flex-direction: column; gap: 0.75rem; }
.toast { background: var(--bg-card); border: 1px solid var(--border-primary); border-radius: var(--radius-md); padding: 1rem 1.25rem; box-shadow: var(--shadow-lg); display: flex; align-items: center; gap: 0.75rem; min-width: 280px; max-width: 400px; animation: slideIn 0.3s ease; }
.toast.success { border-left: 4px solid var(--accent-secondary); }
.toast.error { border-left: 4px solid #ef4444; }
.toast.info { border-left: 4px solid var(--accent-primary); }
@keyframes slideIn { from { opacity: 0; transform: translateX(100%); } to { opacity: 1; transform: translateX(0); } }
.toast-icon { flex-shrink: 0; }
.toast-message { flex: 1; font-size: 0.875rem; color: var(--fg-primary); }
.toast-close { background: none; border: none; color: var(--fg-muted); cursor: pointer; padding: 0.25rem; line-height: 1; }

/* ============================================================
   EXPANDABLE INSTALL SNIPPET (in card)
   ============================================================ */
.install-snippet { display: none; margin-top: 1rem; padding-top: 1rem; border-top: 1px solid var(--border-primary); }
.install-snippet.open { display: block; animation: fadeIn 0.2s ease; }
@keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }
.snippet-header { display: flex; align-items: chamber; justify-content: space-between; margin-bottom: 0.75rem; font-size: 0.8125rem; font-weight: 600; color: var(--fg-secondary); }
.snippet-code { background: var(--bg-input); border: 1px solid var(--border-primary); border-radius: var(--radius-md); padding: 0.875rem; font-family: var(--font-mono); font-size: 0.8125rem; overflow-x: auto; color: var(--fg-primary); line-height: 1.5; }
.snippet-code .comment { color: var(--fg-subtle); }
.snippet-code .command { color: var(--accent-secondary); }
.snippet-code .arg { color: var(--fg-primary); }

/* ============================================================
   QR CODE TOOLTIP
   ============================================================ */
.qr-wrapper { position: relative; display: inline-flex; }
.qr-tooltip { position: absolute; bottom: 120%; left: 50%; transform: translateX(-50%); background: var(--bg-card); border: 1px solid var(--border-primary); border-radius: var(--radius-md); padding: 0.5rem; box-shadow: var(--shadow-lg); opacity: 0; visibility: hidden; pointer-events: none; transition: opacity var(--transition-fast), visibility var(--transition-fast); white-space: nowrap; z-index: 100; }
.qr-wrapper:hover .qr-tooltip { opacity: 1; visibility: visible; }
.qr-tooltip::after { content: ''; position: absolute; top: 100%; left: 50%; transform: translateX(-50%); border: 6px solid transparent; border-top-color: var(--border-primary); }

/* ============================================================
   EMPTY STATE
   ============================================================ */
.empty-state { text-align: center; padding: 4rem 2rem; color: var(--fg-muted); }
.empty-state-icon { width: 80px; height: 80px; margin: 0 auto 1.5rem; color: var(--fg-subtle); opacity: 0.5; }
.empty-state-title { font-size: 1.25rem; font-weight: 600; color: var(--fg-secondary); margin-bottom: 0.5rem; }
</style>
</head>
<body>

<!-- Calm Mode state from cookie -->
<script>
document.documentElement.dataset.calm = localStorage.getItem('pycentric_calm_mode') === 'true' ? 'true' : 'false';
</script>

<!-- ============================================================
   HEADER
   ============================================================ -->
<header class="app-shell">
    <div class="kpi-strip">
        <div class="kpi-grid">
            <div class="kpi-item">
                <div class="kpi-label">Files</div>
                <div class="kpi-value accent" id="kpi-files"><?php echo count($allArtifacts); ?></div>
            </div>
            <div class="kpi-item">
                <div class="kpi-label">Storage</div>
                <div class="kpi-value accent" id="kpi-bytes"><?php echo fmtBytes($stats['total_bytes']); ?></div>
            </div>
            <div class="kpi-item">
                <div class="kpi-label">Apps</div>
                <div class="kpi-value" id="kpi-apps"><?php echo count($apps); ?></div>
            </div>
        </div>
    </div>

    <div class="header-bar">
        <div class="brand">
            <div class="brand-logo">VA</div>
            <div class="brand-text">
                <div class="brand-title">pc_artifact_vault</div>
                <div class="brand-subtitle">Executive Release Portal</div>
            </div>
        </div>

        <div class="header-actions">
            <!-- Theme Switcher -->
            <div class="theme-switcher">
                <button class="theme-btn active" data-theme="dark" aria-label="Dark theme">Dark</button>
                <button class="theme-btn" data-theme="light" aria-label="Light theme">Light</button>
                <button class="theme-btn" data-theme="high-contrast" aria-label="High contrast">HC</button>
            </div>

            <!-- Calm Mode Toggle -->
            <div class="calm-toggle">
                <label>
                    <input type="checkbox" id="calmToggle" aria-label="Calm mode toggle">
                    Calm mode
                </label>
            </div>

            <!-- Admin Sign-In -->
            <div id="adminSignInTrigger" class="btn btn-ghost btn-sm" aria-label="Admin sign in">
                <svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor" style="margin-right: 0.5rem;">
                    <path d="M10 20v-6h4v6h5V7L12 3 2 12h3v8z"/>
                </svg>
                Sign in
            </div>
        </div>
    </div>
</header>

<!-- ============================================================
   MAIN CONTENT
   ============================================================ -->
<main class="main-content">

    <!-- Filter Bar -->
    <div class="filter-bar">
        <div class="search-wrapper">
            <svg class="search-icon" width="16" height="16" fill="currentColor" viewBox="0 0 24 24"><path d="M15.5 14h-.3a1 1 0 0 1-.9-.9L7 10.5 5.5 12l1.5 1.5a1 1 0 0 1-.7.7H15.5a1 1 0 0 1 1 1zM7 18L5.5 16.5 4 18l3 3 3-3z"/></svg>
            <input type="text" class="search-input" id="searchInput" placeholder="Search apps, versions, filenames...">
        </div>

        <div class="filter-pills" id="filterPills" role="group" aria-label="Filter by package format">
            <button type="button" class="filter-pill active" data-format-filter="all">All</button>
            <button type="button" class="filter-pill" data-format-filter="apk">APK</button>
            <button type="button" class="filter-pill" data-format-filter="appimage">AppImage</button>
            <button type="button" class="filter-pill" data-format-filter="flatpak">Flatpak</button>
            <button type="button" class="filter-pill" data-format-filter="deb">DEB</button>
            <button type="button" class="filter-pill" data-format-filter="exe">EXE</button>
        </div>

        <div class="view-toggle">
            <button type="button" class="view-btn active" data-view="grid" aria-label="Grid view" aria-pressed="true">Grid</button>
            <button type="button" class="view-btn" data-view="table" aria-label="Table view" aria-pressed="false">Table</button>
        </div>
    </div>

    <div id="artifactGrid" class="artifact-grid">
        <?php if (count($allArtifacts) === 0): ?>
        <div class="empty-state">
            <div class="empty-state-icon" aria-hidden="true">⟡</div>
            <div class="empty-state-title">No artifacts found</div>
            <p>Use the admin sign-in to upload artifacts, or browse the public portal.</p>
        </div>
        <?php else: ?>
        <?php foreach ($allArtifacts as $artifact): ?>
        <div class="artifact-card" data-id="<?php echo htmlspecialchars($artifact['id']); ?>" data-app="<?php echo htmlspecialchars($artifact['app']); ?>" data-version="<?php echo htmlspecialchars($artifact['version']); ?>" data-platform="<?php echo htmlspecialchars($artifact['platform']); ?>" data-format="<?php echo htmlspecialchars($artifact['format']); ?>" data-channel="<?php echo htmlspecialchars($artifact['channel']); ?>">
            <div class="card-header">
                <div class="card-app-info">
                    <span class="card-platform-icon"><?php echo platformIcon($artifact['platform'], $artifact['format']); ?></span>
                    <div>
                        <div class="card-app-name" title="<?php echo htmlspecialchars($artifact['app']); ?>"><?php echo htmlspecialchars(mb_substr($artifact['app'], 0, 30, 'UTF-8')); ?></div>
                        <div class="card-version-channel">
                            <span class="card-version"><?php echo htmlspecialchars($artifact['version']); ?></span>
                            <span><?php echo channelBadge($artifact['channel']); ?></span>
                        </div>
                    </div>
                </div>
                <button class="expand-btn" aria-label="Expand artifact details" title="Expand details" data-artifact-id="<?php echo $artifact['id']; ?>">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor"><path d="M7 10l5 5 5-5M7 14l5-5 5 5"/></svg>
                </button>
            </div>

            <div class="card-body">
                <div class="card-field">
                    <div class="card-field-label">Format</div>
                    <div class="card-field-value" title="Format"><?php echo htmlspecialchars(ucfirst($artifact['format'])); ?></div>
                </div>
                <div class="card-field">
                    <div class="card-field-label">Size</div>
                    <div class="card-field-value" title="Size"><?php echo fmtBytes($artifact['size']); ?></div>
                </div>
                <div class="card-field">
                    <div class="card-field-label">SHA-256</div>
                    <div class="card-field-value copylink" data-sha256="<?php echo $artifact['sha256']; ?>" title="Copy SHA-256">
                        <svg viewBox="0 0 24 24" width="14" height="14" fill="currentColor" style="margin-right: 0.25rem; opacity: 0.8;"><path d="M18 6L6 18M6 6l12 12"/></svg>
                        <?php echo substr($artifact['sha256'], 0, 16) . '...'; ?>
                    </div>
                </div>
                <div class="card-devices">
                    <?php foreach (($artifact['devices'] ?? []) as $dev): ?>
                    <span class="device-tag" title="<?php echo htmlspecialchars($dev); ?>"><?php echo htmlspecialchars($dev); ?></span>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="card-footer">
                <div class="download-btn">
                    <a class="btn btn-secondary btn-sm" href="/api/download/<?php echo $artifact['id']; ?>" title="Download artifact">
                        <svg viewBox="0 0 24 24" width="14" height="14" fill="currentColor"><path d="M7 16l4.29-1.42L7 18V5a2 2 0 0 1 2-2h3a2 2 0 0 1 2 2v9l4.29-1.42M1 3v2h2v2H1v2H1V3H1zm16 2v15c0 1.1-.9 2-2 2h-5l-5 5V7a2 2 0 0 0-2-2H3c-1.1 0-2 .9-2 2v1c0 .9.7 1.6 1.5 1.8l5.68 1.89c.38.12.52.41.39.78l-2.31 3.61a.5.5 0 0 0 .12.82l3.39-1.07c.47.15.66.3 .66.58v2c0 .55.45 1 1 1h2c.55 0 1-.45 1-1v-2c0-.28-.22-.5-.5-.5l-3.39 1.07a.5.5 0 0 0 .12.82l2.31 3.61c-.19.31-.34.59-.5.78l5.68 1.89c.39-.37.39-1.06.12-1.42H19a2 2 0 0 1-2 2z"/></svg>
                        Download
                    </a>
                </div>
                <div class="sha256-btn">
                    <button class="btn btn-ghost btn-sm" onclick="copySha256('<?php echo $artifact['sha256']; ?>')" title="Copy SHA-256 checksum">
                        <svg viewBox="0 0 24 24" width="14" height="14" fill="currentColor"><path d="M18 6L6 18M6 6l12 12"/></svg>
                        Copy
                    </button>
                    <button class="btn btn-ghost btn-sm admin-only-delete" style="display:none;color:#f87171;" data-delete-id="<?php echo htmlspecialchars($artifact['id']); ?>" title="Delete artifact (admin only)">Delete</button>
                </div>
                <div class="expand-btn">
                    <button class="btn btn-ghost btn-sm" onclick="showInstallSnippet('<?php echo $artifact['id']; ?>')" title="Show install snippet">
                        <svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor"><path d="M7 10l5 5 5-5M7 14l5-5 5 5"/></svg>
                    </button>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <div id="artifactTableWrap" class="glass-card" style="display: none; overflow-x: auto; padding: 0;">
        <table style="width: 100%; border-collapse: collapse; text-align: left; font-size: 0.875rem;">
            <thead>
                <tr style="border-bottom: 1px solid var(--border-primary); color: var(--fg-muted); font-size: 0.75rem; text-transform: uppercase;">
                    <th style="padding: 0.85rem 1rem;">Application</th>
                    <th style="padding: 0.85rem 1rem;">Version</th>
                    <th style="padding: 0.85rem 1rem;">Format</th>
                    <th style="padding: 0.85rem 1rem;">Platform</th>
                    <th style="padding: 0.85rem 1rem;">Size</th>
                    <th style="padding: 0.85rem 1rem;">Actions</th>
                </tr>
            </thead>
            <tbody id="artifactTableBody">
                <?php foreach ($allArtifacts as $artifact): ?>
                <tr class="artifact-table-row" data-id="<?php echo htmlspecialchars($artifact['id']); ?>" data-app="<?php echo htmlspecialchars($artifact['app']); ?>" data-version="<?php echo htmlspecialchars($artifact['version']); ?>" data-platform="<?php echo htmlspecialchars($artifact['platform']); ?>" data-format="<?php echo htmlspecialchars($artifact['format']); ?>" data-channel="<?php echo htmlspecialchars($artifact['channel']); ?>" style="border-bottom: 1px solid var(--border-primary);">
                    <td style="padding: 0.85rem 1rem; font-weight: 600; color: var(--fg-primary);"><?php echo htmlspecialchars($artifact['app']); ?></td>
                    <td style="padding: 0.85rem 1rem; font-family: var(--font-mono);"><?php echo htmlspecialchars($artifact['version']); ?></td>
                    <td style="padding: 0.85rem 1rem; text-transform: uppercase;"><?php echo htmlspecialchars($artifact['format']); ?></td>
                    <td style="padding: 0.85rem 1rem;"><?php echo htmlspecialchars($artifact['platform']); ?></td>
                    <td style="padding: 0.85rem 1rem; font-family: var(--font-mono);"><?php echo fmtBytes($artifact['size']); ?></td>
                    <td style="padding: 0.85rem 1rem; white-space: nowrap; display: flex; gap: 0.5rem;">
                        <a class="btn btn-secondary btn-sm" href="/api/download/<?php echo $artifact['id']; ?>">Download</a>
                        <button type="button" class="btn btn-ghost btn-sm" onclick="showInstallSnippet('<?php echo $artifact['id']; ?>')">Install</button>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div class="modal-overlay" id="installSnippetModal" style="display:none;align-items:center;justify-content:center;padding:1rem;z-index:1500;">
        <div class="modal" style="max-width:560px;width:100%;background:var(--bg-card);border:1px solid var(--border-primary);border-radius:var(--radius-xl);padding:1.25rem;">
            <div class="modal-header" style="display:flex;align-items:center;justify-content:space-between;margin-bottom:0.75rem;">
                <span class="modal-title" id="snippetModalTitle" style="font-weight:700;">Install Snippet</span>
                <button type="button" class="modal-close" onclick="closeInstallSnippet()" aria-label="Close install snippet" style="background:none;border:none;color:var(--fg-primary);font-size:1.25rem;cursor:pointer;">&times;</button>
            </div>
            <pre class="snippet-code" id="snippetModalCode" style="margin:0;white-space:pre-wrap;"></pre>
            <div style="display:flex;justify-content:flex-end;gap:0.5rem;margin-top:1rem;">
                <button type="button" class="btn btn-primary btn-sm" onclick="copyInstallSnippet()">Copy Command</button>
                <button type="button" class="btn btn-secondary btn-sm" onclick="closeInstallSnippet()">Close</button>
            </div>
        </div>
    </div>

    <!-- Multi-file Upload Dropzone (Admin Only) -->
    <div id="bulkUploadPanel" class="glass-card" style="margin-top: 1.5rem; padding: 1.5rem; display: none;">
        <h3 style="font-size: 1rem; font-weight: 700; color: var(--fg-primary); margin-bottom: 0.75rem;">Bulk Multi-Artifact Upload (Admin Only)</h3>
        <p style="font-size: 0.875rem; color: var(--fg-secondary); margin-bottom: 1rem;">Accepted formats: apk, aab, appimage, flatpak, deb, rpm, exe, msi, dmg, pkg, zip, tar.gz</p>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:0.75rem;margin-bottom:1rem;">
            <input type="text" id="bulkApp" class="form-input" placeholder="App slug (e.g. cordon)" value="pycentric-app" />
            <input type="text" id="bulkVersion" class="form-input" placeholder="Version (e.g. 0.1.0)" value="0.1.0" />
            <select id="bulkChannel" class="form-input">
                <option value="stable">stable</option>
                <option value="beta">beta</option>
                <option value="nightly">nightly</option>
            </select>
            <input type="text" id="bulkNotes" class="form-input" placeholder="Release notes (optional)" />
        </div>
        <div class="drop-zone" id="dropZone" role="button" tabindex="0">
            <div class="drop-zone-icon" style="color: var(--fg-subtle);">
                <svg viewBox="0 0 64 64" width="32" height="32" fill="currentColor" aria-label="Upload file"><path d="M32 2C14.23 2 2 14.23 2 32s11.23 30 30 30 30-11.23 30-30S49.73 2 32 2zm0 8c6.63 0 12 5.37 12 12s-5.37 12-12 12S2 38.63 2 32s5.37-12 12-12zm0 44c-3.31 0-6-2.69-6-6s2.69-6 6-6s6 2.69 6 6s-2.69 6-6 6zm6-48V12c0-3.31-2.69-6-6-6h-8v6h8c3.31 0 6 2.69 6 6zM20 30H14v-6h6v6zM12 50c-1.1 0-2-.9-2-2h-4c0 1.1-.9 2-2 2s-2-.9-2-2v-6h20v6c0 1.1.9 2-2 2s2-.9 2-2v-8H12v8z"/></svg>
            </div>
            <div class="drop-zone-text">Drag &amp; drop multiple release files or click to select</div>
            <div class="drop-zone-hint">Auto-detects apk, appimage, flatpak, deb, rpm, exe, msi, dmg, pkg, zip, tar.gz</div>
            <input type="file" multiple="multiple" id="bulkFileDropzone" accept=".apk,.aab,.appimage,.flatpak,.deb,.rpm,.exe,.msi,.dmg,.pkg,.zip,.tar.gz" style="position: absolute; width: 1px; height: 1px; padding: 0; overflow: hidden; clip: rect(0, 0, 0, 0);">
        </div>
        <div class="upload-progress" id="uploadProgress">
            <div class="progress-bar"><div class="progress-fill" id="progressFill" style="width: 0%"></div></div>
            <div class="progress-info"><span class="progress-status" id="progressStatus">Ready</span><span id="progressPct">0%</span></div>
        </div>
    </div>

</main>

<!-- ============================================================
   ADMIN SIGN-IN MODAL
   ============================================================ -->
<div class="modal-overlay" id="adminSignInModal">
    <div class="modal">
        <div class="modal-header">
            <span class="modal-title">Admin Sign-In</span>
            <button class="modal-close" aria-label="Close modal">&times;</button>
        </div>
        <div class="modal-body">
            <form id="adminSignInForm">
                <div class="form-group">
                    <label class="form-label" for="adminToken">Admin Token</label>
                    <input type="password" class="form-input" id="adminToken" name="adminToken" placeholder="Enter admin token" required>
                </div>
                <p style="font-size: 0.8125rem; color: var(--fg-muted); margin-top: 1rem;">
                    Contact your administrator for the admin token. <a href="/api/auth/verify" target="_blank">Verify token format</a>
                </p>
            </form>
        </div>
        <div class="modal-footer">
            <button type="submit" form="adminSignInForm" class="btn btn-primary">Sign In</button>
            <button type="button" class="btn btn-secondary" onclick="closeAdminSignIn()">Cancel</button>
        </div>
    </div>
</div>

<!-- ============================================================
   TOAST CONTAINER
   ============================================================ -->
<div class="toast-container" id="toastContainer"></div>

<!-- ============================================================
   JAVASCRIPT
   ============================================================ -->
<script>
function showInstallSnippet(artifactId) {
    const card = document.querySelector(`.artifact-card[data-id="${CSS.escape(artifactId)}"], .artifact-table-row[data-id="${CSS.escape(artifactId)}"]`);
    if (!card) return;
    const app = card.dataset.app || 'app';
    const ver = card.dataset.version || '0.1.0';
    const fmt = (card.dataset.format || 'zip').toLowerCase();
    const url = `${window.location.origin}/api/download/${encodeURIComponent(artifactId)}`;
    const commands = {
        apk: `# Android APK install\ncurl -fLO "${url}"\nadb install -r ${app}-${ver}.apk`,
        appimage: `# Linux AppImage install\ncurl -fLo ${app}.AppImage "${url}"\nchmod +x ${app}.AppImage && ./${app}.AppImage`,
        flatpak: `# Linux Flatpak install\ncurl -fLo ${app}.flatpak "${url}"\nflatpak install --user ${app}.flatpak`,
        deb: `# Debian/Ubuntu package install\ncurl -fLo ${app}.deb "${url}"\nsudo dpkg -i ${app}.deb`,
        exe: `# Windows installer download\npowershell -Command "Invoke-WebRequest -Uri '${url}' -OutFile '${app}-${ver}.exe'"`,
    };
    const snippet = commands[fmt] || `# Download and verify artifact\ncurl -fLo ${app}-${ver}.${fmt} "${url}"\nsha256sum ${app}-${ver}.${fmt}`;
    const modal = document.getElementById('installSnippetModal');
    const title = document.getElementById('snippetModalTitle');
    const code = document.getElementById('snippetModalCode');
    if (title) title.textContent = `Install Snippet: ${app} v${ver} (${fmt.toUpperCase()})`;
    if (code) code.textContent = snippet;
    if (modal) {
        modal.style.display = 'flex';
        modal.classList.add('open');
    }
}
window.showInstallSnippet = showInstallSnippet;

function closeInstallSnippet() {
    const modal = document.getElementById('installSnippetModal');
    if (modal) {
        modal.classList.remove('open');
        modal.style.display = 'none';
    }
}
window.closeInstallSnippet = closeInstallSnippet;

function copyInstallSnippet() {
    const code = document.getElementById('snippetModalCode')?.textContent || '';
    if (!code) return;
    navigator.clipboard?.writeText(code).then(() => showToast('Install snippet copied', 'success')).catch(() => showToast('Copy failed', 'error'));
}
window.copyInstallSnippet = copyInstallSnippet;

/* ============================================================
   UTILITY: Copy SHA-256 to clipboard
   ============================================================ */
function copySha256(checksum) {
    navigator.clipboard.writeText(checksum).then(() => {
        showToast('SHA-256 copied to clipboard', 'success');
    }).catch(() => {
        // Fallback for older browsers
        const textarea = document.createElement('textarea');
        textarea.value = checksum;
        textarea.style.position = 'fixed';
        textarea.style.opacity = '0';
        document.body.appendChild(textarea);
        textarea.select();
        try {
            document.execCommand('copy');
            showToast('SHA-256 copied to clipboard', 'success');
        } catch (e) {
            showToast('Failed to copy SHA-256', 'error');
        }
        document.body.removeChild(textarea);
    });
}

/* ============================================================
   UTILITY: Show toast notification
   ============================================================ */
function showToast(message, type = 'info') {
    const container = document.getElementById('toastContainer');
    const toast = document.createElement('div');
    toast.className = `toast ${type}`;
    toast.innerHTML = `
        <svg class="toast-icon" width="20" height="20" fill="currentColor" viewBox="0 0 64 64"><path d="M32 2C14.23 2 2 14.23 2 32s11.23 30 30 30 30-11.23 30-30S49.73 2 32 2zm0 8c6.63 0 12 5.37 12 12s-5.37 12-12 12S2 38.63 2 32s5.37-12 12-12zm0 44c-3.31 0-6-2.69-6-6s2.69-6 6-6s-6 2.69 6 6zm6-48V12c0-3.31-2.69-6-6-6h-8v6h8c3.31 0 6 2.69 6 6zM20 30H14v-6h6v6zM12 50c-1.1 0-2-.9-2-2h-4c0 1.1-.9 2-2 2s-2-.9-2-2v-6h20v6c0 1.1.9 2-2 2s2-.9 2-2v-8H12v8z"/></svg>
        <span class="toast-message">${message}</span>
        <button class="toast-close" aria-label="Close toast">&times;</button>
    `;
    container.appendChild(toast);

    // Auto-remove after 5 seconds
    setTimeout(() => {
        toast.style.opacity = '0';
        toast.style.transition = 'opacity 0.3s ease';
        setTimeout(() => toast.remove(), 300);
    }, 5000);
}

/* ============================================================
   CALM MODE TOGGLE
   ============================================================ */
const calmToggle = document.getElementById('calmToggle');
if (calmToggle) {
    // Check saved preference from localStorage
    const savedCalm = localStorage.getItem('pycentric_calm_mode');
    if (savedCalm === 'true' || savedCalm === '1') {
        document.documentElement.dataset.calm = 'true';
        calmToggle.checked = true;
    } else {
        document.documentElement.dataset.calm = 'false';
    }

    calmToggle.addEventListener('change', function() {
        const next = this.checked ? 'true' : 'false';
        document.documentElement.dataset.calm = next;
        localStorage.setItem('pycentric_calm_mode', next);
    });
}

/* ============================================================
   THEME SWITCHER
   ============================================================ */
document.querySelectorAll('.theme-btn').forEach(btn => {
    btn.addEventListener('click', () => {
        // Remove active from all
        document.querySelectorAll('.theme-btn').forEach(b => b.classList.remove('active'));
        // Add active to clicked
        btn.classList.add('active');

        const theme = btn.dataset.theme;
        document.documentElement.setAttribute('data-theme', theme);
        document.body.setAttribute('data-theme', theme);
        document.querySelector('meta[name="color-scheme"]')?.setAttribute('content', theme === 'light' ? 'light' : 'dark');
        localStorage.setItem('data-theme', theme);
    });
});

/* Restore saved theme + wire search, format pills & grid/table toggle on load */
document.addEventListener('DOMContentLoaded', () => {
    const savedTheme = localStorage.getItem('data-theme');
    if (savedTheme) {
        document.documentElement.setAttribute('data-theme', savedTheme);
        document.body.setAttribute('data-theme', savedTheme);
        document.querySelector('meta[name="color-scheme"]')?.setAttribute('content', savedTheme === 'light' ? 'light' : 'dark');
        document.querySelectorAll('.theme-btn').forEach(btn => {
            btn.classList.toggle('active', btn.dataset.theme === savedTheme);
        });
    }

    let activeFormat = 'all';
    const searchEl = document.getElementById('searchInput');
    const applyArtifactFilters = () => {
        const q = (searchEl?.value || '').trim().toLowerCase();
        const matches = (el) => {
            const app = (el.dataset.app || '').toLowerCase();
            const ver = (el.dataset.version || '').toLowerCase();
            const fmt = (el.dataset.format || '').toLowerCase();
            const plat = (el.dataset.platform || '').toLowerCase();
            const qOk = !q || app.includes(q) || ver.includes(q) || fmt.includes(q) || plat.includes(q);
            const fOk = activeFormat === 'all' || fmt === activeFormat;
            return qOk && fOk;
        };
        document.querySelectorAll('.artifact-card').forEach(el => {
            el.style.display = matches(el) ? '' : 'none';
        });
        document.querySelectorAll('.artifact-table-row').forEach(el => {
            el.style.display = matches(el) ? '' : 'none';
        });
    };

    searchEl?.addEventListener('input', applyArtifactFilters);
    document.querySelectorAll('[data-format-filter]').forEach(pill => {
        pill.addEventListener('click', () => {
            activeFormat = pill.dataset.formatFilter || 'all';
            document.querySelectorAll('[data-format-filter]').forEach(p => p.classList.toggle('active', p === pill));
            applyArtifactFilters();
        });
    });
    document.querySelectorAll('.view-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            const mode = btn.dataset.view || 'grid';
            document.querySelectorAll('.view-btn').forEach(b => {
                const isOn = b.dataset.view === mode;
                b.classList.toggle('active', isOn);
                b.setAttribute('aria-pressed', String(isOn));
            });
            const grid = document.getElementById('artifactGrid');
            const tableWrap = document.getElementById('artifactTableWrap');
            if (grid) grid.style.display = mode === 'grid' ? '' : 'none';
            if (tableWrap) tableWrap.style.display = mode === 'table' ? 'block' : 'none';
        });
    });
});

/* ============================================================
   ADMIN SIGN-IN MODAL
   ============================================================ */
const adminSignInModal = document.getElementById('adminSignInModal');
const adminSignInTrigger = document.getElementById('adminSignInTrigger');
const adminSignInForm = document.getElementById('adminSignInForm');

function openAdminSignIn() {
    if (adminSignInModal) {
        adminSignInModal.classList.add('open');
        document.body.style.overflow = 'hidden';
        if (adminSignInForm && adminSignInForm.querySelector('#adminToken')) {
            adminSignInForm.querySelector('#adminToken').focus();
        }
    }
}

function closeAdminSignIn() {
    if (adminSignInModal) {
        adminSignInModal.classList.remove('open');
        document.body.style.overflow = '';
    }
}

if (adminSignInTrigger) {
    adminSignInTrigger.addEventListener('click', openAdminSignIn);
}

if (adminSignInModal) {
    adminSignInModal.addEventListener('click', (e) => {
        if (e.target === adminSignInModal || e.target.className === 'modal-close') {
            closeAdminSignIn();
        }
    });
}

if (adminSignInForm) {
    adminSignInForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        const tokenInput = adminSignInForm.querySelector('#adminToken');
        const token = tokenInput ? tokenInput.value.trim() : '';

        if (!token) {
            showToast('Please enter an admin token', 'error');
            return;
        }

        // Verify token via API
        try {
            const response = await fetch('/api/auth/verify', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({ token })
            });

            const data = await response.json();

            if (response.status === 200 && data.authenticated) {
                // Store token in sessionStorage
                sessionStorage.setItem('vault_auth_token', token);
                closeAdminSignIn();
                showToast('Admin sign-in successful', 'success');

                // Refresh the page to update UI
                setTimeout(() => location.reload(), 500);
            } else {
                showToast('Invalid admin token: ' + (data.message || ''), 'error');
            }
        } catch (err) {
            showToast('Authentication request failed', 'error');
        }
    });
}

/* ============================================================
   ADMIN-ONLY CONTROLS VISIBILITY
   ============================================================ */
function updateAdminControlsVisibility() {
    const token = sessionStorage.getItem('vault_auth_token');
    const isAuthenticated = !!token;

    const bulkPanel = document.getElementById('bulkUploadPanel');
    if (bulkPanel) {
        bulkPanel.style.display = isAuthenticated ? 'block' : 'none';
    }
    document.querySelectorAll('.admin-only-delete').forEach((el) => {
        el.style.display = isAuthenticated ? 'inline-flex' : 'none';
    });

    const signInTrigger = document.getElementById('adminSignInTrigger');
    if (signInTrigger) {
        if (isAuthenticated) {
            signInTrigger.textContent = 'Admin Signed In';
        } else {
            signInTrigger.textContent = 'Admin Sign In';
        }
    }
}

document.addEventListener('click', async (e) => {
    const delBtn = e.target.closest('.admin-only-delete');
    if (!delBtn) return;
    const token = sessionStorage.getItem('vault_auth_token');
    if (!token) {
        openAdminSignIn();
        return;
    }
    const id = delBtn.dataset.deleteId;
    const res = await fetch('/api/artifacts/' + encodeURIComponent(id), {
        method: 'DELETE',
        headers: { 'X-Vault-Token': token }
    });
    if (res.ok) {
        showToast('Artifact deleted.', 'success');
        setTimeout(() => location.reload(), 300);
    } else {
        showToast('Delete rejected (check admin token).', 'error');
    }
});

/* ============================================================
   BULK UPLOAD HANDLING
   ============================================================ */
document.addEventListener('DOMContentLoaded', () => {
    updateAdminControlsVisibility();

    const dropZone = document.getElementById('dropZone');
    const bulkFileDropzone = document.getElementById('bulkFileDropzone');

    if (dropZone && bulkFileDropzone) {
        dropZone.addEventListener('click', (e) => {
            if (e.target.closest('input[type="file"]')) return;
            bulkFileDropzone.click();
        });
        dropZone.addEventListener('dragover', (e) => {
            e.preventDefault();
            dropZone.classList.add('drag-active');
        });
        dropZone.addEventListener('dragleave', () => {
            dropZone.classList.remove('drag-active');
        });
        dropZone.addEventListener('drop', (e) => {
            e.preventDefault();
            dropZone.classList.remove('drag-active');
            const files = e.dataTransfer.files;
            if (files.length > 0) {
                void uploadBulkFiles(files);
            }
        });
        bulkFileDropzone.addEventListener('change', (e) => {
            if (e.target.files && e.target.files.length > 0) {
                void uploadBulkFiles(e.target.files);
            }
        });
    }

    async function uploadBulkFiles(files) {
        const token = sessionStorage.getItem('vault_auth_token');
        if (!token) {
            openAdminSignIn();
            return;
        }
        const fd = new FormData();
        fd.append('app', (document.getElementById('bulkApp')?.value || 'pycentric-app').trim());
        fd.append('version', (document.getElementById('bulkVersion')?.value || '0.1.0').trim());
        fd.append('channel', (document.getElementById('bulkChannel')?.value || 'stable').trim());
        const notes = (document.getElementById('bulkNotes')?.value || '').trim();
        if (notes) fd.append('notes', notes);
        Array.from(files).forEach((f) => fd.append('files[]', f, f.name));

        const statusEl = document.getElementById('progressStatus');
        const pctEl = document.getElementById('progressPct');
        const fillEl = document.getElementById('progressFill');
        if (statusEl) statusEl.textContent = `Uploading ${files.length} file(s)...`;
        if (fillEl) fillEl.style.width = '50%';
        if (pctEl) pctEl.textContent = '50%';

        try {
            const res = await fetch('/api/artifacts/bulk-upload', {
                method: 'POST',
                headers: { 'X-Vault-Token': token },
                body: fd,
            });
            const data = await res.json();
            if (res.status === 201) {
                if (fillEl) fillEl.style.width = '100%';
                if (pctEl) pctEl.textContent = '100%';
                if (statusEl) statusEl.textContent = `Uploaded ${data.created_count} artifact(s)`;
                showToast(`Bulk upload complete: ${data.created_count} created`, 'success');
                setTimeout(() => location.reload(), 600);
            } else {
                showToast(data.message || 'Bulk upload failed', 'error');
            }
        } catch (err) {
            showToast('Bulk upload request failed', 'error');
        }
    }
});
</script>

</body>
</html>