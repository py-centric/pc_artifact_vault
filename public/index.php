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

function errorResponse(int $status, string $message, mixed $details = null): never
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

// Platform icon SVG
function platformIcon(string $platform, string $format): string
{
    $icons = [
        'android' => '<svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor"><path d="M6 18c0 .55.45 1 1 1h1v3.5c0 .83.67 1.5 1.5 1.5.6 0 1.11-.31 1.38-.77.07-.12.07-.26 0-.38C9.26 21.83 8 20.2 8 18V9c0-.55-.45-1-1-1H7c-.55 0-1 .45-1 1v9zm12 0c0 .55.45 1 1 1h1v3.5c0 .83.67 1.5 1.5 1.5.6 0 1.11-.31 1.38-.77.07-.12.07-.26 0-.38C19.74 21.83 18.5 20.2 18.5 18V9c0-.55-.45-1-1-1h-1c-.55 0-1 .45-1 1v9zm-8-5h8v1h-8v-1zm4-4h4v1h-4v-1zm-6 0h12v1H6v-1zm-2 4h16v1H2v-1z"/></svg>',
        'linux' => '<svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor"><path d="M3.27 15.59L5 18.04V20h14v-1.96l1.73-2.45c.22-.3.12-.7-.22-.89l-5.36-2.95c-.3-.16-.68-.08-.89.22l-2.36 3.3c-.12.16-.12.4 0 .56zM5 5.96L3.27 8.41c-.34.3-.44.7-.22.89l5.36 2.95c.3.16.68.08.89-.22l2.36-3.3c.12-.16.12-.4 0-.56l-2.36-3.3c-.2-.28-.58-.36-.89-.22L19 5.96V4H5v1.96zM12 3c-1.1 0-2 .9-2 2s.9 2 2 2 2-.9 2-2-.9-2-2-2zm0 12c-1.1 0-2 .9-2 2s.9 2 2 2 2-.9 2-2-.9-2-2-2z"/></svg>',
        'windows' => '<svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor"><path d="M19.5 3.57V19a1 1 0 0 1-.37.86l-6.5 3.53a1 1 0 0 1-.89 0l-6.5-3.53A1 1 0 0 1 4 19V5a1 1 0 0 1 .37-.86l7.14-3.88a1 1 0 0 1 1.06 0l6.93 3.87A1 1 0 0 1 20 5v14a1 1 0 0 1-.5.86zM12 18.5a2.5 2.5 0 1 1 0-5 2.5 2.5 0 0 1 0 5zm0-7a4.5 4.5 0 1 0 0 9 4.5 4.5 0 0 0 0-9z"/></svg>',
        'macos' => '<svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor"><path d="M18.71 3.91a1.5 1.5 0 0 0-2.07-.33l-6.25 3.37a1.5 1.5 0 0 1-1.8 0L7.36 3.58a1.5 1.5 0 0 0-2.07.33C4.75 4.38 4 5.24 4 6.22V19c0 .97.75 1.83 1.64 2.14l6.25 3.37a1.5 1.5 0 0 0 1.8 0l6.25-3.37A1.5 1.5 0 0 0 20 19V6.22c0-.98-.75-1.84-1.29-2.31zM12 5.28l4.2 2.27-4.2 2.27-4.2-2.27 4.2-2.27zm0 13.44l-4.2 2.27 4.2 2.27 4.2-2.27-4.2-2.27z"/></svg>',
        'archive' => '<svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6zm-1 1.5L18.5 9H13V3.5zM6 20V4h7v5h5v11H6z"/></svg>',
    ];
    return $icons[$platform] ?? $icons['archive'];
}

// Channel badge class
function channelBadge(string $channel): string
{
    $classes = [
        'stable' => 'badge-stable',
        'beta' => 'badge-beta',
        'nightly' => 'badge-nightly',
    ];
    $class = $classes[$channel] ?? 'badge-unknown';
    return '<span class="badge ' . $class . '">' . htmlspecialchars(ucfirst($channel)) . '</span>';
}

// QR code placeholder (inline SVG)
function qrPlaceholder(string $url): string
{
    return '<svg viewBox="0 0 64 64" width="64" height="64" class="qr-code" aria-label="QR code for download"><rect width="64" height="64" fill="currentColor" opacity="0.1"/><rect x="8" y="8" width="8" height="8" fill="currentColor"/><rect x="24" y="8" width="8" height="8" fill="currentColor"/><rect x="40" y="8" width="8" height="8" fill="currentColor"/><rect x="8" y="24" width="8" height="8" fill="currentColor"/><rect x="40" y="24" width="8" height="8" fill="currentColor"/><rect x="8" y="40" width="8" height="8" fill="currentColor"/><rect x="24" y="40" width="8" height="8" fill="currentColor"/><rect x="40" y="40" width="8" height="8" fill="currentColor"/></svg>';
}

// Escape for HTML attribute
function e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="pc_artifact_vault -- Executive Release & Installer Download Portal">
    <meta name="theme-color" content="#7C3AED">
    <title>pc_artifact_vault -- Release Portal</title>
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <style>
/* ============================================================
   EXECUTIVE ZERO-CDN THEME SYSTEM
   Royal Violet (#7C3AED) & Sovereign Cyan (#06B6D4) Tri-Theme
   Dark (default) / Light / High Contrast AAA + Calm Mode
   ============================================================ */

:root {
    /* Royal Violet & Sovereign Cyan Palette */
    --violet-50:  #f5f3ff;
    --violet-100: #ede9fe;
    --violet-200: #ddd6fe;
    --violet-300: #c4b5fd;
    --violet-400: #a78bfa;
    --violet-500: #8b5cf6;
    --violet-600: #7c3aed;  /* PRIMARY ROYAL VIOLET */
    --violet-700: #6d28d9;
    --violet-800: #5b21b6;
    --violet-900: #4c1d95;
    --violet-950: #2e1065;

    --cyan-50:  #f0fdfa;
    --cyan-100: #ccfbf1;
    --cyan-200: #99f6e4;
    --cyan-300: #5eead4;
    --cyan-400: #22d3ee;
    --cyan-500: #06b6d4;  /* PRIMARY SOVEREIGN CYAN */
    --cyan-600: #0891b2;
    --cyan-700: #0e7490;
    --cyan-800: #155e75;
    --cyan-900: #164e63;
    --cyan-950: #083344;

    /* ===== DARK THEME (DEFAULT) ===== */
    --bg-primary:   #0a0a0f;
    --bg-secondary: #111118;
    --bg-tertiary:  #181820;
    --bg-card:      #14141c;
    --bg-hover:     #1c1c26;
    --bg-input:     #1a1a24;

    --fg-primary:   #fafafa;
    --fg-secondary: #d4d4d8;
    --fg-muted:     #a1a1aa;
    --fg-subtle:    #71717a;

    --border-primary:   #27272a;
    --border-secondary: #3f3f46;
    --border-focus:     #7c3aed;

    --accent-primary:   #7c3aed;
    --accent-primary-hover: #6d28d9;
    --accent-secondary: #06b6d4;
    --accent-secondary-hover: #0891b2;

    --badge-stable-bg:   #064e3b;
    --badge-stable-fg:   #6ee7b7;
    --badge-beta-bg:     #7c2d12;
    --badge-beta-fg:     #fdba74;
    --badge-nightly-bg:  #581c87;
    --badge-nightly-fg:  #d8b4fe;

    --shadow-sm:  0 1px 2px rgba(0,0,0,0.3);
    --shadow-md:  0 4px 12px rgba(0,0,0,0.4);
    --shadow-lg:  0 8px 24px rgba(0,0,0,0.5);

    --radius-sm: 4px;
    --radius-md: 8px;
    --radius-lg: 12px;
    --radius-xl: 16px;

    --transition-fast: 120ms ease;
    --transition-normal: 200ms ease;
    --transition-slow: 300ms ease;

    --font-sans: system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
    --font-mono: ui-monospace, SFMono-Regular, 'SF Mono', Menlo, Consolas, monospace;
}

/* ===== LIGHT THEME ===== */
[data-theme="light"] {
    --bg-primary:   #fafafa;
    --bg-secondary: #f4f4f5;
    --bg-tertiary:  #e4e4e7;
    --bg-card:      #ffffff;
    --bg-hover:     #eaeaea;
    --bg-input:     #ffffff;

    --fg-primary:   #18181b;
    --fg-secondary: #3f3f46;
    --fg-muted:     #71717a;
    --fg-subtle:    #a1a1aa;

    --border-primary:   #e4e4e7;
    --border-secondary: #d4d4d8;
    --border-focus:     #7c3aed;

    --badge-stable-bg:   #dcfce7;
    --badge-stable-fg:   #166534;
    --badge-beta-bg:     #ffedd5;
    --badge-beta-fg:     #9a3412;
    --badge-nightly-bg:  #f5e6ff;
    --badge-nightly-fg:  #7e22ce;

    --shadow-sm:  0 1px 2px rgba(0,0,0,0.05);
    --shadow-md:  0 4px 12px rgba(0,0,0,0.08);
    --shadow-lg:  0 8px 24px rgba(0,0,0,0.12);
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

html.calm-mode *,
html.calm-mode *::before,
html.calm-mode *::after {
    animation-duration: 0.01ms !important;
    animation-iteration-count: 1 !important;
    transition-duration: 0.01ms !important;
    scroll-behavior: auto !important;
}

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

a { color: var(--accent-secondary); text-decoration: none; transition: color var(--transition-fast); }
a:hover { color: var(--accent-secondary-hover); text-decoration: underline; }

:focus-visible {
    outline: 2px solid var(--border-focus);
    outline-offset: 2px;
}

/* ============================================================
   LAYOUT
   ============================================================ */
.app-shell { display: flex; flex-direction: column; min-height: 100vh; }

/* ---- Top Executive KPI Strip ---- */
.kpi-strip {
    background: linear-gradient(135deg, var(--bg-tertiary) 0%, var(--bg-secondary) 100%);
    border-bottom: 1px solid var(--border-primary);
    padding: 0.75rem 1.5rem;
    position: sticky;
    top: 0;
    z-index: 100;
    backdrop-filter: blur(8px);
    background-color: color-mix(in srgb, var(--bg-tertiary) 85%, transparent);
}

.kpi-grid {
    max-width: 1400px;
    margin: 0 auto;
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
    gap: 1rem;
    align-items: center;
}

.kpi-item {
    display: flex;
    flex-direction: column;
    gap: 0.25rem;
    padding: 0.5rem 0.75rem;
    background: var(--bg-card);
    border: 1px solid var(--border-primary);
    border-radius: var(--radius-md);
    transition: border-color var(--transition-fast), box-shadow var(--transition-fast);
}

.kpi-item:hover { border-color: var(--border-secondary); box-shadow: var(--shadow-md); }

.kpi-label { font-size: 0.7rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.08em; color: var(--fg-subtle); }
.kpi-value { font-size: 1.125rem; font-weight: 700; color: var(--fg-primary); font-family: var(--font-mono); }
.kpi-value.accent { color: var(--accent-primary); }
.kpi-value.accent-cyan { color: var(--accent-secondary); }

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
    border-radius: var(--radius-md);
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
    background: var(--bg-card);
    color: var(--fg-secondary);
    border-radius: var(--radius-md);
    font-size: 0.8125rem;
    font-weight: 500;
    cursor: pointer;
    transition: all var(--transition-fast);
}
.theme-btn:hover { border-color: var(--border-secondary); background: var(--bg-hover); color: var(--fg-primary); }
.theme-btn.active {
    background: var(--accent-primary);
    border-color: var(--accent-primary);
    color: white;
}
.theme-btn.active[data-theme="light"] { background: var(--violet-600); border-color: var(--violet-600); }
.theme-btn.active[data-theme="high-contrast"] { background: var(--accent-secondary); border-color: var(--accent-secondary); color: #000; }

/* ---- Calm Toggle ---- */
.calm-toggle { display: flex; align-items: center; gap: 0.5rem; }
.calm-toggle label { display: flex; align-items: center; gap: 0.5rem; cursor: pointer; font-size: 0.8125rem; color: var(--fg-secondary); }
.calm-toggle input[type="checkbox"] { width: 1.25rem; height: 0.75rem; accent-color: var(--accent-primary); cursor: pointer; }

/* ---- Upload Button ---- */
.btn { display: inline-flex; align-items: center; justify-content: center; gap: 0.5rem; padding: 0.625rem 1.125rem; font-size: 0.875rem; font-weight: 600; border-radius: var(--radius-md); border: 1px solid transparent; cursor: pointer; transition: all var(--transition-fast); text-decoration: none; white-space: nowrap; }
.btn-primary { background: var(--accent-primary); color: white; border-color: var(--accent-primary); }
.btn-primary:hover { background: var(--accent-primary-hover); border-color: var(--accent-primary-hover); color: white; text-decoration: none; }
.btn-secondary { background: var(--bg-card); color: var(--fg-primary); border-color: var(--border-primary); }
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
   ARTIFACT GRID / TABLE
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

.card-header { display: flex; align-items: flex-start; justify-content: space-between; gap: 1rem; padding: 1rem 1.25rem 0; }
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
   MODAL (Admin Upload)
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

.modal-header { display: flex; align-items: center; justify-content: space-between; padding: 1.25rem 1.5rem; border-bottom: 1px solid var(--border-primary); }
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
.snippet-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 0.75rem; font-size: 0.8125rem; font-weight: 600; color: var(--fg-secondary); }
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
.empty-state-text { font-size: 0.9375rem; max-width: 400px; margin: 0 auto 1.5rem; line-height: 1.6; }

/* ============================================================
   FOOTER
   ============================================================ */
.footer { margin-top: 3rem; padding: 2rem 1.5rem; text-align: center; color: var(--fg-subtle); font-size: 0.8125rem; border-top: 1px solid var(--border-primary); background: var(--bg-secondary); }

/* ============================================================
   RESPONSIVE
   ============================================================ */
@media (max-width: 768px) {
    .kpi-grid { grid-template-columns: repeat(2, 1fr); }
    .header-bar { flex-direction: column; align-items: flex-start; }
    .filter-bar { flex-direction: column; align-items: stretch; }
    .search-wrapper { min-width: 0; }
    .artifact-grid { grid-template-columns: 1fr; }
    .form-row { grid-template-columns: 1fr; }
    .modal { margin: 1rem; max-height: calc(100vh - 2rem); }
    .toast-container { left: 1rem; right: 1rem; bottom: 1rem; }
    .toast { min-width: 0; max-width: none; }
}
</style>
</head>
<body>
<div class="app-shell">
    <!-- KPI STRIP -->
    <header class="kpi-strip" role="region" aria-label="Key Performance Indicators">
        <div class="kpi-grid">
            <div class="kpi-item">
                <span class="kpi-label">Total Releases</span>
                <span class="kpi-value accent" id="kpi-releases"><?= count($allArtifacts) ?></span>
            </div>
            <div class="kpi-item">
                <span class="kpi-label">Apps Published</span>
                <span class="kpi-value accent" id="kpi-apps"><?= count($apps) ?></span>
            </div>
            <div class="kpi-item">
                <span class="kpi-label">Total Downloads</span>
                <span class="kpi-value accent-cyan" id="kpi-downloads"><?= array_sum(array_column($allArtifacts, 'downloads')) ?></span>
            </div>
            <div class="kpi-item">
                <span class="kpi-label">Storage Used</span>
                <span class="kpi-value" id="kpi-storage"><?= fmtBytes($stats['total_bytes']) ?></span>
            </div>
            <div class="kpi-item">
                <span class="kpi-label">Hosting Tier</span>
                <span class="kpi-value" id="kpi-tier">Afrihost R49/mo Zero-CDN</span>
            </div>
        </div>
    </header>

    <!-- MAIN CONTENT -->
    <main class="main-content" role="main">
        <div class="header-bar">
            <div class="brand">
                <div class="brand-logo" aria-hidden="true">
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/></svg>
                </div>
                <div class="brand-text">
                    <span class="brand-title">pc_artifact_vault</span>
                    <span class="brand-subtitle">Executive Release Portal</span>
                </div>
            </div>
            <div class="header-actions">
                <div class="theme-switcher" role="group" aria-label="Theme selection">
                    <button class="theme-btn" data-theme="dark" aria-pressed="true" title="Dark (Default)">Dark</button>
                    <button class="theme-btn" data-theme="light" aria-pressed="false" title="Light">Light</button>
                    <button class="theme-btn" data-theme="high-contrast" aria-pressed="false" title="High Contrast AAA">High Contrast</button>
                </div>
                <div class="calm-toggle">
                    <label><input type="checkbox" id="calmToggle" aria-label="Calm Mode (reduce motion)">Calm Mode</label>
                </div>
                <button class="btn btn-primary" id="openUploadModal" aria-haspopup="dialog">Upload Release</button>
            </div>
        </div>

        <!-- FILTER BAR -->
        <div class="filter-bar" role="search" aria-label="Filter releases">
            <div class="search-wrapper">
                <svg class="search-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.35-4.35"/></svg>
                <input type="search" class="search-input" id="searchInput" placeholder="Search apps, versions, filenames..." aria-label="Search releases" autocomplete="off">
            </div>
            <div class="filter-pills" role="group" aria-label="Platform filters">
                <button class="filter-pill active" data-type="platform" data-value="all" aria-pressed="true">All Platforms</button>
                <button class="filter-pill" data-type="platform" data-value="android" aria-pressed="false"><?= platformIcon('android', 'apk') ?><span class="sr-only">Android</span></button>
                <button class="filter-pill" data-type="platform" data-value="linux" aria-pressed="false"><?= platformIcon('linux', 'appimage') ?><span class="sr-only">Linux</span></button>
                <button class="filter-pill" data-type="platform" data-value="windows" aria-pressed="false"><?= platformIcon('windows', 'exe') ?><span class="sr-only">Windows</span></button>
                <button class="filter-pill" data-type="platform" data-value="macos" aria-pressed="false"><?= platformIcon('macos', 'dmg') ?><span class="sr-only">macOS</span></button>
                <button class="filter-pill" data-type="platform" data-value="archive" aria-pressed="false"><?= platformIcon('archive', 'zip') ?><span class="sr-only">Archive</span></button>
            </div>
            <div class="filter-pills" role="group" aria-label="Channel filters">
                <button class="filter-pill active" data-type="channel" data-value="all" aria-pressed="true">All Channels</button>
                <button class="filter-pill" data-type="channel" data-value="stable" aria-pressed="false">Stable</button>
                <button class="filter-pill" data-type="channel" data-value="beta" aria-pressed="false">Beta</button>
                <button class="filter-pill" data-type="channel" data-value="nightly" aria-pressed="false">Nightly</button>
            </div>
        </div>

        <!-- VIEW TOGGLE -->
        <div class="view-toggle" role="group" aria-label="View mode">
            <button class="view-btn active" data-view="grid" aria-pressed="true" title="Grid View"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg></button>
            <button class="view-btn" data-view="table" aria-pressed="false" title="Table View"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="3" x2="21" y2="3"/><line x1="3" y1="9" x2="21" y2="9"/><line x1="3" y1="15" x2="21" y2="15"/><line x1="3" y1="21" x2="21" y2="21"/><line x1="3" y1="3" x2="3" y2="21"/><line x1="9" y1="3" x2="9" y2="21"/><line x1="15" y1="3" x2="15" y2="21"/><line x1="21" y1="3" x2="21" y2="21"/></svg></button>
        </div>

        <!-- ARTIFACT GRID -->
        <div class="artifact-grid" id="artifactGrid" role="list" aria-label="Releases">
            <!-- Populated by JS -->
        </div>

        <!-- ARTIFACT TABLE -->
        <div class="artifact-table-wrapper" id="artifactTableWrapper" style="display: none;" role="region" aria-label="Releases table">
            <table class="artifact-table" id="artifactTable">
                <thead>
                    <tr>
                        <th>App</th>
                        <th>Version</th>
                        <th>Channel</th>
                        <th>Platform</th>
                        <th>Format</th>
                        <th>Devices</th>
                        <th>Size</th>
                        <th>SHA-256</th>
                        <th>Downloads</th>
                        <th>Released</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody id="artifactTableBody">
                    <!-- Populated by JS -->
                </tbody>
            </table>
        </div>

        <!-- EMPTY STATE -->
        <div class="empty-state" id="emptyState" style="display: none;">
            <svg class="empty-state-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M9 9h6v6H9z"/><path d="M12 15v3"/></svg>
            <p class="empty-state-title">No releases found</p>
            <p class="empty-state-text">Adjust your filters or search term, or upload a new release to get started.</p>
            <button class="btn btn-primary" id="emptyUploadBtn">Upload First Release</button>
        </div>
    </main>

    <!-- FOOTER -->
    <footer class="footer">
        <p>pc_artifact_vault v1.0.0 -- Zero-CDN Executive Release Portal for Afrihost cPanel</p>
        <p>MIT License · No Telemetry · No Google Fonts · No CDNs · PHP 8.2+ Flat-File JSON</p>
    </footer>

    <!-- UPLOAD MODAL -->
    <div class="modal-overlay" id="uploadModal" role="dialog" aria-modal="true" aria-labelledby="modalTitle">
        <div class="modal">
            <div class="modal-header">
                <h2 class="modal-title" id="modalTitle">Upload New Release</h2>
                <button class="modal-close" id="modalClose" aria-label="Close modal">&times;</button>
            </div>
            <div class="modal-body">
                <form id="uploadForm" enctype="multipart/form-data">
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label" for="adminToken">Admin Token</label>
                            <input type="password" class="form-input" id="adminToken" name="admin_token" placeholder="Bearer token or X-Vault-Token" required autocomplete="off">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="appName">App Name</label>
                            <input type="text" class="form-input" id="appName" name="app" placeholder="e.g. The Mesh Pit" required maxlength="128">
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label" for="version">Version (SemVer)</label>
                            <input type="text" class="form-input" id="version" name="version" placeholder="e.g. 1.2.3 or 2.0.0-beta.1" required pattern="^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?(?:\+([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?$" title="Semantic version: MAJOR.MINOR.PATCH[-PRERELEASE][+BUILD]">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="channel">Channel</label>
                            <select class="form-select" id="channel" name="channel" required>
                                <option value="stable">Stable</option>
                                <option value="beta">Beta</option>
                                <option value="nightly">Nightly</option>
                            </select>
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label" for="format">Format</label>
                            <select class="form-select" id="format" name="format" required>
                                <option value="apk">APK (Android)</option>
                                <option value="aab">AAB (Android Bundle)</option>
                                <option value="appimage">AppImage (Linux)</option>
                                <option value="flatpak">Flatpak (Linux)</option>
                                <option value="deb">DEB (Debian/Ubuntu)</option>
                                <option value="rpm">RPM (Fedora/RHEL)</option>
                                <option value="exe">EXE (Windows)</option>
                                <option value="msi">MSI (Windows Installer)</option>
                                <option value="dmg">DMG (macOS)</option>
                                <option value="pkg">PKG (macOS Installer)</option>
                                <option value="zip">ZIP (Archive)</option>
                                <option value="tar.gz">Tar.gz (Archive)</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="devices">Device Tags (comma-separated)</label>
                            <input type="text" class="form-input" id="devices" name="devices" placeholder="SM-S918, SM-S938, x86_64, arm64-v8a" maxlength="640">
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="notes">Release Notes</label>
                        <textarea class="form-textarea" id="notes" name="notes" placeholder="Markdown supported. Max 5000 characters."></textarea>
                    </div>

                    <!-- Drag Drop Zone -->
                    <div class="form-group">
                        <label class="form-label">Installer File</label>
                        <div class="drop-zone" id="dropZone" tabindex="0" role="button" aria-label="Drop installer file here or click to select">
                            <svg class="drop-zone-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                            <p class="drop-zone-text">Drag &amp; drop installer file here, or click to browse</p>
                            <p class="drop-zone-hint">Max 500 MB · APK, AAB, AppImage, Flatpak, DEB, RPM, EXE, MSI, DMG, PKG, ZIP, Tar.gz</p>
                            <input type="file" id="fileInput" name="file" accept=".apk,.aab,.appimage,.AppImage,.flatpak,.deb,.rpm,.exe,.msi,.dmg,.pkg,.zip,.tar.gz" style="display: none;" required>
                        </div>
                    </div>

                    <!-- Upload Progress -->
                    <div class="upload-progress" id="uploadProgress">
                        <div class="progress-bar"><div class="progress-fill" id="progressFill"></div></div>
                        <div class="progress-info">
                            <span class="progress-status" id="progressStatus">Preparing upload...</span>
                            <span id="progressPercent">0%</span>
                        </div>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="modalCancel">Cancel</button>
                <button type="button" class="btn btn-primary" id="modalSubmit" disabled>Upload Release</button>
            </div>
        </div>
    </div>

    <!-- TOAST CONTAINER -->
    <div class="toast-container" id="toastContainer" aria-live="polite" aria-atomic="true"></div>

    <script>
/* ============================================================
   EXECUTIVE PORTAL JAVASCRIPT
   Zero dependencies, vanilla ES2020+
   ============================================================ */

(() => {
    'use strict';

    // ============================================================
    // STATE
    // ============================================================
    const state = {
        artifacts: <?= json_encode($allArtifacts, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
        filteredArtifacts: [],
        filters: {
            q: '',
            platform: 'all',
            channel: 'all',
        },
        viewMode: 'grid',
        theme: 'dark',
        calmMode: false,
        uploadInProgress: false,
    };

    // ============================================================
    // DOM ELEMENTS
    // ============================================================
    const els = {
        // Theme
        themeBtns: document.querySelectorAll('.theme-btn'),
        calmToggle: document.getElementById('calmToggle'),
        html: document.documentElement,

        // Search & Filter
        searchInput: document.getElementById('searchInput'),
        platformPills: document.querySelectorAll('.filter-pill[data-type="platform"]'),
        channelPills: document.querySelectorAll('.filter-pill[data-type="channel"]'),

        // View
        viewBtns: document.querySelectorAll('.view-btn'),
        artifactGrid: document.getElementById('artifactGrid'),
        artifactTableWrapper: document.getElementById('artifactTableWrapper'),
        artifactTableBody: document.getElementById('artifactTableBody'),
        emptyState: document.getElementById('emptyState'),
        emptyUploadBtn: document.getElementById('emptyUploadBtn'),

        // Modal
        uploadModal: document.getElementById('uploadModal'),
        openUploadModal: document.getElementById('openUploadModal'),
        modalClose: document.getElementById('modalClose'),
        modalCancel: document.getElementById('modalCancel'),
        modalSubmit: document.getElementById('modalSubmit'),
        uploadForm: document.getElementById('uploadForm'),
        dropZone: document.getElementById('dropZone'),
        fileInput: document.getElementById('fileInput'),
        uploadProgress: document.getElementById('uploadProgress'),
        progressFill: document.getElementById('progressFill'),
        progressStatus: document.getElementById('progressStatus'),
        progressPercent: document.getElementById('progressPercent'),
        adminToken: document.getElementById('adminToken'),

        // Toast
        toastContainer: document.getElementById('toastContainer'),
    };

    // ============================================================
    // UTILITIES
    // ============================================================
    const fmtBytes = (bytes) => {
        const units = ['B', 'KB', 'MB', 'GB', 'TB'];
        let i = 0;
        while (bytes >= 1024 && i < units.length - 1) { bytes /= 1024; i++; }
        return bytes.toFixed(1) + ' ' + units[i];
    };

    const fmtDate = (ts) => {
        const d = new Date(ts * 1000);
        return d.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
    };

    const escapeHtml = (s) => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    const copyToClipboard = async (text, btn) => {
        try {
            await navigator.clipboard.writeText(text);
            showToast('Copied to clipboard', 'success');
            if (btn) {
                const original = btn.textContent;
                btn.textContent = 'Copied!';
                btn.classList.add('copied');
                setTimeout(() => { btn.textContent = original; btn.classList.remove('copied'); }, 2000);
            }
        } catch { showToast('Copy failed', 'error'); }
    };

    const showToast = (message, type = 'info') => {
        const toast = document.createElement('div');
        toast.className = `toast ${type}`;
        toast.innerHTML = `
            <svg class="toast-icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                ${type === 'success' ? '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/>' : ''}
                ${type === 'error' ? '<circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/>' : ''}
                ${type === 'info' ? '<circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/>' : ''}
            </svg>
            <span class="toast-message">${escapeHtml(message)}</span>
            <button class="toast-close" aria-label="Dismiss">&times;</button>
        `;
        els.toastContainer.appendChild(toast);
        toast.querySelector('.toast-close').addEventListener('click', () => toast.remove());
        setTimeout(() => toast.remove(), 5000);
    };

    // ============================================================
    // THEME SYSTEM
    // ============================================================
    const applyTheme = (theme) => {
        state.theme = theme;
        els.html.dataset.theme = theme;
        els.themeBtns.forEach(btn => {
            const active = btn.dataset.theme === theme;
            btn.classList.toggle('active', active);
            btn.setAttribute('aria-pressed', active);
        });
        localStorage.setItem('pav_theme', theme);
    };

    const applyCalmMode = (enabled) => {
        state.calmMode = enabled;
        els.html.classList.toggle('calm-mode', enabled);
        els.calmToggle.checked = enabled;
        localStorage.setItem('pav_calm', enabled ? '1' : '0');
    };

    // Load persisted preferences
    const savedTheme = localStorage.getItem('pav_theme') || 'dark';
    const savedCalm = localStorage.getItem('pav_calm') === '1';
    applyTheme(savedTheme);
    applyCalmMode(savedCalm);

    els.themeBtns.forEach(btn => {
        btn.addEventListener('click', () => applyTheme(btn.dataset.theme));
    });
    els.calmToggle.addEventListener('change', () => applyCalmMode(els.calmToggle.checked));

    // ============================================================
    // FILTERING & SEARCH
    // ============================================================
    const applyFilters = () => {
        let result = state.artifacts;

        if (state.filters.q) {
            const q = state.filters.q.toLowerCase();
            result = result.filter(a =>
                a.app.toLowerCase().includes(q) ||
                a.version.toLowerCase().includes(q) ||
                a.filename.toLowerCase().includes(q)
            );
        }

        if (state.filters.platform !== 'all') {
            result = result.filter(a => a.platform === state.filters.platform);
        }

        if (state.filters.channel !== 'all') {
            result = result.filter(a => a.channel === state.filters.channel);
        }

        state.filteredArtifacts = result;
        renderArtifacts();
        updateEmptyState();
    };

    const setFilter = (type, value) => {
        state.filters[type] = value;
        // Update pill UI
        document.querySelectorAll(`.filter-pill[data-type="${type}"]`).forEach(pill => {
            const active = pill.dataset.value === value;
            pill.classList.toggle('active', active);
            pill.setAttribute('aria-pressed', active);
        });
        applyFilters();
    };

    // Debounced search
    let searchTimeout = null;
    els.searchInput.addEventListener('input', () => {
        clearTimeout(searchTimeout);
        searchTimeout = setTimeout(() => {
            state.filters.q = els.searchInput.value.trim();
            applyFilters();
        }, 150);
    });

    els.platformPills.forEach(pill => {
        pill.addEventListener('click', () => setFilter('platform', pill.dataset.value));
    });
    els.channelPills.forEach(pill => {
        pill.addEventListener('click', () => setFilter('channel', pill.dataset.value));
    });

    // ============================================================
    // VIEW MODE
    // ============================================================
    const setViewMode = (mode) => {
        state.viewMode = mode;
        els.viewBtns.forEach(btn => {
            const active = btn.dataset.view === mode;
            btn.classList.toggle('active', active);
            btn.setAttribute('aria-pressed', active);
        });
        els.artifactGrid.style.display = mode === 'grid' ? 'grid' : 'none';
        els.artifactTableWrapper.style.display = mode === 'table' ? 'block' : 'none';
        localStorage.setItem('pav_view', mode);
    };

    const savedView = localStorage.getItem('pav_view') || 'grid';
    setViewMode(savedView);

    els.viewBtns.forEach(btn => {
        btn.addEventListener('click', () => setViewMode(btn.dataset.view));
    });

    // ============================================================
    // RENDERING
    // ============================================================
    const platformIcon = (platform) => {
        const icons = {
            android: '<svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor"><path d="M6 18c0 .55.45 1 1 1h1v3.5c0 .83.67 1.5 1.5 1.5.6 0 1.11-.31 1.38-.77.07-.12.07-.26 0-.38C9.26 21.83 8 20.2 8 18V9c0-.55-.45-1-1-1H7c-.55 0-1 .45-1 1v9zm12 0c0 .55.45 1 1 1h1v3.5c0 .83.67 1.5 1.5 1.5.6 0 1.11-.31 1.38-.77.07-.12.07-.26 0-.38C19.74 21.83 18.5 20.2 18.5 18V9c0-.55-.45-1-1-1h-1c-.55 0-1 .45-1 1v9zm-8-5h8v1h-8v-1zm4-4h4v1h-4v-1zm-6 0h12v1H6v-1zm-2 4h16v1H2v-1z"/></svg>',
            linux: '<svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor"><path d="M3.27 15.59L5 18.04V20h14v-1.96l1.73-2.45c.22-.3.12-.7-.22-.89l-5.36-2.95c-.3-.16-.68-.08-.89.22l-2.36 3.3c-.12.16-.12.4 0 .56zM5 5.96L3.27 8.41c-.34.3-.44.7-.22.89l5.36 2.95c.3.16.68.08.89-.22l2.36-3.3c.12-.16.12-.4 0-.56l-2.36-3.3c-.2-.28-.58-.36-.89-.22L19 5.96V4H5v1.96zM12 3c-1.1 0-2 .9-2 2s.9 2 2 2 2-.9 2-2-.9-2-2-2zm0 12c-1.1 0-2 .9-2 2s.9 2 2 2 2-.9 2-2-.9-2-2-2z"/></svg>',
            windows: '<svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor"><path d="M19.5 3.57V19a1 1 0 0 1-.37.86l-6.5 3.53a1 1 0 0 1-.89 0l-6.5-3.53A1 1 0 0 1 4 19V5a1 1 0 0 1 .37-.86l7.14-3.88a1 1 0 0 1 1.06 0l6.93 3.87A1 1 0 0 1 20 5v14a1 1 0 0 1-.5.86zM12 18.5a2.5 2.5 0 1 1 0-5 2.5 2.5 0 0 1 0 5zm0-7a4.5 4.5 0 1 0 0 9 4.5 4.5 0 0 0 0-9z"/></svg>',
            macos: '<svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor"><path d="M18.71 3.91a1.5 1.5 0 0 0-2.07-.33l-6.25 3.37a1.5 1.5 0 0 1-1.8 0L7.36 3.58a1.5 1.5 0 0 0-2.07.33C4.75 4.38 4 5.24 4 6.22V19c0 .97.75 1.83 1.64 2.14l6.25 3.37a1.5 1.5 0 0 0 1.8 0l6.25-3.37A1.5 1.5 0 0 0 20 19V6.22c0-.98-.75-1.84-1.29-2.31zM12 5.28l4.2 2.27-4.2 2.27-4.2-2.27 4.2-2.27zm0 13.44l-4.2 2.27 4.2 2.27 4.2-2.27-4.2-2.27z"/></svg>',
            archive: '<svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6zm-1 1.5L18.5 9H13V3.5zM6 20V4h7v5h5v11H6z"/></svg>',
        };
        return icons[platform] || icons.archive;
    };

    const formatIcon = (format) => {
        const icons = {
            apk: '<svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor"><path d="M6 18c0 .55.45 1 1 1h1v3.5c0 .83.67 1.5 1.5 1.5.6 0 1.11-.31 1.38-.77.07-.12.07-.26 0-.38C9.26 21.83 8 20.2 8 18V9c0-.55-.45-1-1-1H7c-.55 0-1 .45-1 1v9zm12 0c0 .55.45 1 1 1h1v3.5c0 .83.67 1.5 1.5 1.5.6 0 1.11-.31 1.38-.77.07-.12.07-.26 0-.38C19.74 21.83 18.5 20.2 18.5 18V9c0-.55-.45-1-1-1h-1c-.55 0-1 .45-1 1v9z"/></svg>',
            aab: '<svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="M16 8V4"/></svg>',
            appimage: '<svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor"><rect x="2" y="3" width="20" height="14" rx="2"/><path d="M8 17h8"/><path d="M12 14v7"/></svg>',
            flatpak: '<svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/></svg>',
            deb: '<svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor"><circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/></svg>',
            rpm: '<svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M9 12h6"/><path d="M12 9v6"/></svg>',
            exe: '<svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor"><rect x="2" y="3" width="20" height="14" rx="2"/><path d="M8 17h8"/><path d="M12 14v7"/></svg>',
            msi: '<svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="M16 8V4"/></svg>',
            dmg: '<svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/></svg>',
            pkg: '<svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M9 12h6"/><path d="M12 9v6"/></svg>',
            zip: '<svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6zm-1 1.5L18.5 9H13V3.5zM6 20V4h7v5h5v11H6z"/></svg>',
            'tar.gz': '<svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6zm-1 1.5L18.5 9H13V3.5zM6 20V4h7v5h5v11H6z"/></svg>',
        };
        return icons[format] || icons.zip;
    };

    const channelBadge = (channel) => {
        const cls = { stable: 'badge-stable', beta: 'badge-beta', nightly: 'badge-nightly' }[channel] || 'badge-unknown';
        return `<span class="badge ${cls}">${escapeHtml(channel.charAt(0).toUpperCase() + channel.slice(1))}</span>`;
    };

    const installSnippet = (artifact) => {
        const snippets = {
            apk: `adb install ${escapeHtml(artifact.filename)}`,
            aab: `# Requires bundletool or Play Console\n# bundletool install-bundles --bundle=${escapeHtml(artifact.filename)}`,
            appimage: `chmod +x ${escapeHtml(artifact.filename)}\n./${escapeHtml(artifact.filename)}`,
            flatpak: `flatpak install ${escapeHtml(artifact.filename)}`,
            deb: `sudo apt install ./${escapeHtml(artifact.filename)}`,
            rpm: `sudo dnf install ./${escapeHtml(artifact.filename)}`,
            exe: `Start-Process .\\${escapeHtml(artifact.filename)} -Wait`,
            msi: `msiexec /i ${escapeHtml(artifact.filename)} /qn`,
            dmg: `hdiutil attach ${escapeHtml(artifact.filename)}\n# Then drag .app to /Applications`,
            pkg: `sudo installer -pkg ${escapeHtml(artifact.filename)} -target /`,
            zip: `unzip ${escapeHtml(artifact.filename)}`,
            'tar.gz': `tar -xzf ${escapeHtml(artifact.filename)}`,
        };
        return snippets[artifact.format] || `# No install snippet for ${artifact.format}`;
    };

    const qrPlaceholder = (url) => `<svg viewBox="0 0 64 64" width="64" height="64" class="qr-code" aria-label="QR code for ${escapeHtml(url)}"><rect width="64" height="64" fill="currentColor" opacity="0.12"/><rect x="8" y="8" width="12" height="12" fill="currentColor"/><rect x="44" y="8" width="12" height="12" fill="currentColor"/><rect x="8" y="44" width="12" height="12" fill="currentColor"/><rect x="28" y="24" width="8" height="8" fill="currentColor"/><rect x="44" y="32" width="8" height="8" fill="currentColor"/><rect x="32" y="44" width="12" height="8" fill="currentColor"/></svg>`;

    const renderArtifactCard = (artifact) => {
        const downloadUrl = `/api/download/${escapeHtml(artifact.id)}`;
        const qrUrl = `${window.location.origin}${downloadUrl}`;

        return `
            <article class="artifact-card" data-id="${escapeHtml(artifact.id)}" role="listitem">
                <header class="card-header">
                    <div class="card-app-info">
                        <span class="card-platform-icon">${platformIcon(artifact.platform)}</span>
                        <span class="card-app-name" title="${escapeHtml(artifact.app)}">${escapeHtml(artifact.app)}</span>
                    </div>
                    <div class="card-version-channel">
                        <span class="card-version">${escapeHtml(artifact.version)}</span>
                        ${channelBadge(artifact.channel)}
                    </div>
                </header>
                <div class="card-body">
                    <div class="card-field">
                        <span class="card-field-label">Format</span>
                        <span class="card-field-value">${formatIcon(artifact.format)} ${escapeHtml(artifact.format.toUpperCase())}</span>
                    </div>
                    <div class="card-field">
                        <span class="card-field-label">Platform</span>
                        <span class="card-field-value">${escapeHtml(artifact.platform.charAt(0).toUpperCase() + artifact.platform.slice(1))}</span>
                    </div>
                    <div class="card-field">
                        <span class="card-field-label">Size</span>
                        <span class="card-field-value">${fmtBytes(artifact.size)}</span>
                    </div>
                    <div class="card-field">
                        <span class="card-field-label">Downloads</span>
                        <span class="card-field-value">${artifact.downloads.toLocaleString()}</span>
                    </div>
                    <div class="card-field card-devices">
                        <span class="card-field-label">Target Devices</span>
                        <div class="device-tags">
                            ${artifact.devices.map(d => `<span class="device-tag">${escapeHtml(d)}</span>`).join('') || '<span class="device-tag" style="opacity:0.5">--</span>'}
                        </div>
                    </div>
                    ${artifact.notes ? `
                    <div class="card-field card-notes">
                        <span class="card-field-label">Release Notes</span>
                        <p class="notes-text">${escapeHtml(artifact.notes)}</p>
                    </div>
                    ` : ''}
                </div>
                <footer class="card-footer">
                    <div class="qr-wrapper">
                        <a href="${downloadUrl}" class="btn btn-primary download-btn" download>Download</a>
                        <div class="qr-tooltip" aria-hidden="true">${qrPlaceholder(qrUrl)}</div>
                    </div>
                    <button type="button" class="btn btn-secondary sha256-btn" data-sha256="${escapeHtml(artifact.sha256)}" title="Copy SHA-256">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                        SHA-256
                    </button>
                    <button type="button" class="btn btn-ghost expand-btn" aria-expanded="false" aria-controls="snippet-${escapeHtml(artifact.id)}" title="Show install snippet">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
                    </button>
                </footer>
                <div class="install-snippet" id="snippet-${escapeHtml(artifact.id)}" role="region" aria-label="Install commands for ${escapeHtml(artifact.app)} ${escapeHtml(artifact.version)}">
                    <div class="snippet-header">
                        <span>Install Commands</span>
                        <button type="button" class="btn btn-ghost btn-sm" onclick="copyToClipboard(\`${escapeHtml(installSnippet(artifact))}\`, this)" title="Copy all">Copy All</button>
                    </div>
                    <pre class="snippet-code"><code>${escapeHtml(installSnippet(artifact))}</code></pre>
                </div>
            </article>
        `;
    };

    const renderArtifactTableRow = (artifact) => {
        const downloadUrl = `/api/download/${escapeHtml(artifact.id)}`;
        return `
            <tr data-id="${escapeHtml(artifact.id)}">
                <td class="app-cell">
                    ${platformIcon(artifact.platform)}
                    <span class="app-name" title="${escapeHtml(artifact.app)}">${escapeHtml(artifact.app)}</span>
                </td>
                <td class="version-cell">${escapeHtml(artifact.version)}</td>
                <td>${channelBadge(artifact.channel)}</td>
                <td>${escapeHtml(artifact.platform.charAt(0).toUpperCase() + artifact.platform.slice(1))}</td>
                <td>${formatIcon(artifact.format)} ${escapeHtml(artifact.format.toUpperCase())}</td>
                <td>${artifact.devices.map(d => `<span class="device-tag">${escapeHtml(d)}</span>`).join(' ') || '<span style="color:var(--fg-subtle)">--</span>'}</td>
                <td class="size-cell">${fmtBytes(artifact.size)}</td>
                <td class="sha256-cell" title="${escapeHtml(artifact.sha256)}">${escapeHtml(artifact.sha256.substring(0, 16))}…</td>
                <td>${artifact.downloads.toLocaleString()}</td>
                <td>${fmtDate(artifact.created_at)}</td>
                <td class="actions-cell">
                    <a href="${downloadUrl}" class="btn btn-primary btn-sm action-btn" download>Download</a>
                    <button type="button" class="btn btn-secondary btn-sm action-btn sha256-btn" data-sha256="${escapeHtml(artifact.sha256)}" title="Copy SHA-256">SHA-256</button>
                </td>
            </tr>
        `;
    };

    const renderArtifacts = () => {
        if (state.filteredArtifacts.length === 0) {
            els.artifactGrid.innerHTML = '';
            els.artifactTableBody.innerHTML = '';
            return;
        }

        els.artifactGrid.innerHTML = state.filteredArtifacts.map(renderArtifactCard).join('');
        els.artifactTableBody.innerHTML = state.filteredArtifacts.map(renderArtifactTableRow).join('');

        // Attach event listeners for dynamic elements
        attachCardListeners();
    };

    const attachCardListeners = () => {
        // SHA-256 copy buttons
        document.querySelectorAll('.sha256-btn').forEach(btn => {
            btn.addEventListener('click', () => copyToClipboard(btn.dataset.sha256, btn));
        });

        // Expand install snippet
        document.querySelectorAll('.expand-btn').forEach(btn => {
            btn.addEventListener('click', () => {
                const card = btn.closest('.artifact-card');
                const snippet = card.querySelector('.install-snippet');
                const expanded = btn.getAttribute('aria-expanded') === 'true';
                btn.setAttribute('aria-expanded', !expanded);
                snippet.classList.toggle('open', !expanded);
                btn.innerHTML = expanded
                    ? '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"/></svg>'
                    : '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="18 15 12 9 6 15"/></svg>';
            });
        });
    };

    const updateEmptyState = () => {
        const show = state.filteredArtifacts.length === 0;
        els.emptyState.style.display = show ? 'block' : 'none';
        els.artifactGrid.style.display = show ? 'none' : (state.viewMode === 'grid' ? 'grid' : 'none');
        els.artifactTableWrapper.style.display = show ? 'none' : (state.viewMode === 'table' ? 'block' : 'none');
    };

    // Initial render
    applyFilters();

    // ============================================================
    // MODAL HANDLING
    // ============================================================
    const openModal = () => {
        els.uploadModal.classList.add('open');
        els.adminToken.focus();
        document.body.style.overflow = 'hidden';
    };

    const closeModal = () => {
        els.uploadModal.classList.remove('open');
        document.body.style.overflow = '';
        resetUploadForm();
    };

    const resetUploadForm = () => {
        els.uploadForm.reset();
        els.uploadProgress.classList.remove('visible');
        els.progressFill.style.width = '0%';
        els.progressPercent.textContent = '0%';
        els.progressStatus.textContent = 'Preparing upload...';
        els.modalSubmit.disabled = true;
        els.dropZone.classList.remove('drag-active');
    };

    els.openUploadModal.addEventListener('click', openModal);
    els.emptyUploadBtn.addEventListener('click', openModal);
    els.modalClose.addEventListener('click', closeModal);
    els.modalCancel.addEventListener('click', closeModal);
    els.uploadModal.addEventListener('click', (e) => { if (e.target === els.uploadModal) closeModal(); });

    // Escape key to close
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && els.uploadModal.classList.contains('open')) closeModal(); });

    // ============================================================
    // DRAG & DROP
    // ============================================================
    ['dragenter', 'dragover'].forEach(evt => {
        els.dropZone.addEventListener(evt, (e) => {
            e.preventDefault();
            e.stopPropagation();
            els.dropZone.classList.add('drag-active');
        });
    });

    ['dragleave', 'drop'].forEach(evt => {
        els.dropZone.addEventListener(evt, (e) => {
            e.preventDefault();
            e.stopPropagation();
            els.dropZone.classList.remove('drag-active');
        });
    });

    els.dropZone.addEventListener('drop', (e) => {
        const files = e.dataTransfer.files;
        if (files.length) { els.fileInput.files = files; validateFile(); }
    });

    els.dropZone.addEventListener('click', () => els.fileInput.click());
    els.dropZone.addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); els.fileInput.click(); } });

    els.fileInput.addEventListener('change', validateFile);

    function validateFile() {
        const file = els.fileInput.files[0];
        const submitBtn = els.modalSubmit;

        if (!file) {
            submitBtn.disabled = true;
            return;
        }

        const allowedExt = ['.apk', '.aab', '.appimage', '.AppImage', '.flatpak', '.deb', '.rpm', '.exe', '.msi', '.dmg', '.pkg', '.zip', '.tar.gz'];
        const hasValidExt = allowedExt.some(ext => file.name.toLowerCase().endsWith(ext));
        const maxSize = 500 * 1024 * 1024; // 500 MB

        if (!hasValidExt) {
            showToast('Invalid file type. Allowed: APK, AAB, AppImage, Flatpak, DEB, RPM, EXE, MSI, DMG, PKG, ZIP, Tar.gz', 'error');
            els.fileInput.value = '';
            submitBtn.disabled = true;
            return;
        }

        if (file.size > maxSize) {
            showToast('File too large (max 500 MB)', 'error');
            els.fileInput.value = '';
            submitBtn.disabled = true;
            return;
        }

        submitBtn.disabled = false;
    }

    // ============================================================
    // UPLOAD HANDLING (Chunked)
    // ============================================================
    els.uploadForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        if (state.uploadInProgress) return;

        const file = els.fileInput.files[0];
        if (!file) { showToast('Please select a file', 'error'); return; }

        const token = els.adminToken.value.trim();
        if (!token) { showToast('Admin token required', 'error'); return; }

        const formData = new FormData(els.uploadForm);
        formData.delete('file'); // We'll handle file separately

        const meta = {
            filename: file.name,
            totalSize: file.size,
            totalChunks: Math.ceil(file.size / (5 * 1024 * 1024)), // 5 MB chunks
            sha256: await computeSha256(file),
            app: formData.get('app'),
            version: formData.get('version'),
            channel: formData.get('channel'),
            format: formData.get('format'),
            devices: formData.get('devices').split(',').map(s => s.trim()).filter(Boolean),
            notes: formData.get('notes') || null,
        };

        state.uploadInProgress = true;
        els.modalSubmit.disabled = true;
        els.uploadProgress.classList.add('visible');
        els.progressStatus.textContent = 'Initializing upload...';

        try {
            // 1. Init upload
            const initRes = await fetch('/api/upload/init', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Authorization': `Bearer ${token}` },
                body: JSON.stringify(meta),
            });
            const initData = await initRes.json();
            if (!initRes.ok) throw new Error(initData.message || 'Init failed');

            const uploadId = initData.uploadId;
            const chunkSize = initData.chunkSize;

            // 2. Upload chunks
            const totalChunks = meta.totalChunks;
            for (let i = 0; i < totalChunks; i++) {
                const start = i * chunkSize;
                const end = Math.min(start + chunkSize, file.size);
                const chunk = file.slice(start, end);
                const chunkData = await readBlobAsArrayBuffer(chunk);

                const chunkRes = await fetch(`/api/upload/chunk?upload_id=${encodeURIComponent(uploadId)}&chunk_index=${i}`, {
                    method: 'POST',
                    headers: { 'Authorization': `Bearer ${token}` },
                    body: chunkData,
                });
                const chunkDataRes = await chunkRes.json();
                if (!chunkRes.ok) throw new Error(chunkDataRes.message || `Chunk ${i} failed`);

                const progress = Math.round(((i + 1) / totalChunks) * 100);
                els.progressFill.style.width = `${progress}%`;
                els.progressPercent.textContent = `${progress}%`;
                els.progressStatus.textContent = `Uploading chunk ${i + 1} of ${totalChunks}...`;
            }

            // 3. Complete
            els.progressStatus.textContent = 'Finalizing and verifying...';
            const completeRes = await fetch('/api/upload/complete', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Authorization': `Bearer ${token}` },
                body: JSON.stringify({ upload_id: uploadId }),
            });
            const completeData = await completeRes.json();
            if (!completeRes.ok) throw new Error(completeData.message || 'Completion failed');

            showToast(`Release uploaded: ${completeData.artifact.app} ${completeData.artifact.version}`, 'success');
            closeModal();

            // Refresh artifacts list
            await refreshArtifacts();

        } catch (err) {
            showToast(err.message, 'error');
            els.progressStatus.textContent = `Error: ${err.message}`;
        } finally {
            state.uploadInProgress = false;
            els.modalSubmit.disabled = false;
        }
    });

    // Helpers
    const computeSha256 = (file) => {
        return new Promise((resolve, reject) => {
            const reader = new FileReader();
            reader.onload = async (e) => {
                const hashBuffer = await crypto.subtle.digest('SHA-256', e.target.result);
                const hashArray = Array.from(new Uint8Array(hashBuffer));
                resolve(hashArray.map(b => b.toString(16).padStart(2, '0')).join(''));
            };
            reader.onerror = reject;
            reader.readAsArrayBuffer(file);
        });
    };

    const readBlobAsArrayBuffer = (blob) => {
        return new Promise((resolve, reject) => {
            const reader = new FileReader();
            reader.onload = () => resolve(reader.result);
            reader.onerror = reject;
            reader.readAsArrayBuffer(blob);
        });
    };

    const refreshArtifacts = async () => {
        try {
            const res = await fetch('/api/artifacts');
            const data = await res.json();
            if (res.ok) {
                state.artifacts = data.artifacts;
                applyFilters();
            }
        } catch { /* ignore */ }
    };

    // ============================================================
    // GLOBAL COPY FUNCTION (for inline snippet buttons)
    // ============================================================
    window.copyToClipboard = copyToClipboard;

})();
</script>
</body>
</html>