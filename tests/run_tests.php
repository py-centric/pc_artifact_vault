<?php
/**
 * pc_artifact_vault -- Comprehensive Unit Test Suite
 * Tests every class and edge case.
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
// TEST FRAMEWORK
// ============================================================
$passed = 0;
$failed = 0;
$skipped = 0;

function assertTrue(bool $condition, string $message): void
{
    global $passed, $failed;
    if ($condition) {
        echo "  ✅ $message\n";
        $passed++;
    } else {
        echo "  ❌ $message\n";
        $failed++;
    }
}

function assertFalse(bool $condition, string $message): void
{
    assertTrue(!$condition, $message);
}

function assertEquals(mixed $expected, mixed $actual, string $message = ''): void
{
    global $passed, $failed;
    if ($expected === $actual) {
        echo "  ✅ $message\n";
        $passed++;
    } else {
        echo "  ❌ $message\n";
        echo "     Expected: " . var_export($expected, true) . "\n";
        echo "     Actual:   " . var_export($actual, true) . "\n";
        $failed++;
    }
}

function assertThrows(callable $fn, string $expectedException, string $message): void
{
    global $passed, $failed;
    try {
        $fn();
        echo "  ❌ $message (expected $expectedException)\n";
        $failed++;
    } catch (Throwable $e) {
        if ($e instanceof $expectedException) {
            echo "  ✅ $message\n";
            $passed++;
        } else {
            echo "  ❌ $message (wrong exception: " . get_class($e) . ")\n";
            $failed++;
        }
    }
}

function assertNotNull(mixed $value, string $message): void
{
    assertTrue($value !== null, $message);
}

function assertNull(mixed $value, string $message): void
{
    assertTrue($value === null, $message);
}

function assertContains(array $haystack, mixed $needle, string $message = ''): void
{
    assertTrue(in_array($needle, $haystack, true), $message);
}

function runTest(string $name, callable $fn): void
{
    echo "\n=== $name ===\n";
    try {
        $fn();
    } catch (Throwable $e) {
        global $failed;
        echo "  ❌ Test suite crashed: " . $e->getMessage() . "\n";
        $failed++;
    }
}

// ============================================================
// ARTIFACT SPEC TESTS
// ============================================================

runTest('ArtifactSpec::validateFormat', function () {
    // Valid formats
    assertEquals('apk', ArtifactSpec::validateFormat('apk'), 'apk lowercase');
    assertEquals('apk', ArtifactSpec::validateFormat('APK'), 'APK uppercase');
    assertEquals('appimage', ArtifactSpec::validateFormat('AppImage'), 'AppImage mixed case');
    assertEquals('tar.gz', ArtifactSpec::validateFormat('tar.gz'), 'tar.gz');

    // Invalid formats
    assertThrows(fn() => ArtifactSpec::validateFormat('ipa'), \InvalidArgumentException::class, 'Rejects ipa');
    assertThrows(fn() => ArtifactSpec::validateFormat(''), \InvalidArgumentException::class, 'Rejects empty');
    assertEquals('exe', ArtifactSpec::validateFormat('exe '), 'Trailing space trimmed');
});

runTest('ArtifactSpec::getPlatform', function () {
    assertEquals('android', ArtifactSpec::getPlatform('apk'), 'apk -> android');
    assertEquals('android', ArtifactSpec::getPlatform('aab'), 'aab -> android');
    assertEquals('linux', ArtifactSpec::getPlatform('appimage'), 'appimage -> linux');
    assertEquals('linux', ArtifactSpec::getPlatform('flatpak'), 'flatpak -> linux');
    assertEquals('linux', ArtifactSpec::getPlatform('deb'), 'deb -> linux');
    assertEquals('linux', ArtifactSpec::getPlatform('rpm'), 'rpm -> linux');
    assertEquals('windows', ArtifactSpec::getPlatform('exe'), 'exe -> windows');
    assertEquals('windows', ArtifactSpec::getPlatform('msi'), 'msi -> windows');
    assertEquals('macos', ArtifactSpec::getPlatform('dmg'), 'dmg -> macos');
    assertEquals('macos', ArtifactSpec::getPlatform('pkg'), 'pkg -> macos');
    assertEquals('archive', ArtifactSpec::getPlatform('zip'), 'zip -> archive');
    assertEquals('archive', ArtifactSpec::getPlatform('tar.gz'), 'tar.gz -> archive');
});

runTest('ArtifactSpec::validateVersion', function () {
    // Valid semver
    assertEquals('1.0.0', ArtifactSpec::validateVersion('1.0.0'), 'Basic semver');
    assertEquals('10.20.30', ArtifactSpec::validateVersion('10.20.30'), 'Multi-digit');
    assertEquals('1.2.3-beta.1', ArtifactSpec::validateVersion('1.2.3-beta.1'), 'Prerelease');
    assertEquals('2.0.0-rc.1+build.123', ArtifactSpec::validateVersion('2.0.0-rc.1+build.123'), 'Prerelease + build');
    assertEquals('0.0.1', ArtifactSpec::validateVersion('0.0.1'), 'Zero version');

    // Invalid semver
    assertThrows(fn() => ArtifactSpec::validateVersion('1.0'), \InvalidArgumentException::class, 'Rejects major.minor');
    assertThrows(fn() => ArtifactSpec::validateVersion('v1.0.0'), \InvalidArgumentException::class, 'Rejects v prefix');
    assertThrows(fn() => ArtifactSpec::validateVersion('1.0.0-'), \InvalidArgumentException::class, 'Rejects trailing dash');
    assertThrows(fn() => ArtifactSpec::validateVersion(''), \InvalidArgumentException::class, 'Rejects empty');
    assertThrows(fn() => ArtifactSpec::validateVersion('1.0.0-alpha@beta'), \InvalidArgumentException::class, 'Rejects invalid char');
});

runTest('ArtifactSpec::validateChannel', function () {
    assertEquals('stable', ArtifactSpec::validateChannel('stable'), 'stable');
    assertEquals('stable', ArtifactSpec::validateChannel('STABLE'), 'STABLE uppercase');
    assertEquals('beta', ArtifactSpec::validateChannel('beta'), 'beta');
    assertEquals('nightly', ArtifactSpec::validateChannel('nightly'), 'nightly');

    assertThrows(fn() => ArtifactSpec::validateChannel('alpha'), \InvalidArgumentException::class, 'Rejects alpha');
    assertThrows(fn() => ArtifactSpec::validateChannel(''), \InvalidArgumentException::class, 'Rejects empty');
});

runTest('ArtifactSpec::validatePlatform', function () {
    foreach (['android', 'linux', 'windows', 'macos', 'archive'] as $p) {
        assertEquals($p, ArtifactSpec::validatePlatform($p), "Accepts $p");
    }
    assertThrows(fn() => ArtifactSpec::validatePlatform('ios'), \InvalidArgumentException::class, 'Rejects ios');
});

runTest('ArtifactSpec::validateSha256', function () {
    $valid = 'a1b2c3d4e5f67890123456789abcdef0123456789abcdef0123456789abcdef0';
    assertEquals($valid, ArtifactSpec::validateSha256($valid), 'Valid 64-char hex');
    assertEquals($valid, ArtifactSpec::validateSha256(strtoupper($valid)), 'Uppercase normalized');

    assertThrows(fn() => ArtifactSpec::validateSha256('abc'), \InvalidArgumentException::class, 'Rejects short');
    assertThrows(fn() => ArtifactSpec::validateSha256($valid . '0'), \InvalidArgumentException::class, 'Rejects 65 chars');
    assertThrows(fn() => ArtifactSpec::validateSha256('g' . substr($valid, 1)), \InvalidArgumentException::class, 'Rejects non-hex');
});

runTest('ArtifactSpec::sanitizeFilename', function () {
    // Basic sanitization
    assertEquals('app-release.apk', ArtifactSpec::sanitizeFilename('app-release.apk'), 'Normal filename');
    assertEquals('passwd', ArtifactSpec::sanitizeFilename('../../../etc/passwd'), 'Path traversal stripped');
    assertEquals('release.apk', ArtifactSpec::sanitizeFilename('app/release.apk'), 'Slashes stripped');
    assertEquals('app0release.apk', ArtifactSpec::sanitizeFilename('app\0release.apk'), 'Null byte removed');
    assertEquals('apprelease.apk', ArtifactSpec::sanitizeFilename('app@release!.apk'), 'Special chars removed');
    assertEquals('file.hidden.apk', ArtifactSpec::sanitizeFilename('.hidden.apk'), 'Hidden file prefixed');
    assertEquals('file', ArtifactSpec::sanitizeFilename('.'), 'Single dot becomes file');
    assertEquals('file', ArtifactSpec::sanitizeFilename('..'), 'Double dot becomes file');

    // Unicode handling (no em/en dashes)
    assertEquals('app-release.apk', ArtifactSpec::sanitizeFilename("app\xe2\x80\x94release.apk"), 'Em dash removed');
    assertEquals('app-release.apk', ArtifactSpec::sanitizeFilename("app\xe2\x80\x93release.apk"), 'En dash removed');

    // Length limit
    $long = 'a' . str_repeat('b', 300) . '.apk';
    $result = ArtifactSpec::sanitizeFilename($long);
    assertTrue(strlen($result) <= 255, 'Length limited to 255');
    assertTrue(str_ends_with($result, '.apk'), 'Extension preserved on truncation');
});

runTest('ArtifactSpec::validateDevices', function () {
    assertEquals(['SM-S918', 'SM-S938'], ArtifactSpec::validateDevices(['SM-S918', 'SM-S938']), 'Valid devices');
    assertEquals([], ArtifactSpec::validateDevices([]), 'Empty array');
    assertEquals(['device1'], ArtifactSpec::validateDevices(['device1', '', '  ']), 'Empty strings filtered');

    assertThrows(fn() => ArtifactSpec::validateDevices(['device@invalid']), \InvalidArgumentException::class, 'Rejects invalid char');
    assertThrows(fn() => ArtifactSpec::validateDevices(array_fill(0, 11, 'dev')), \InvalidArgumentException::class, 'Rejects >10 devices');
    assertThrows(fn() => ArtifactSpec::validateDevices([str_repeat('a', 65)]), \InvalidArgumentException::class, 'Rejects >64 chars');
});

runTest('ArtifactSpec::validateNotes', function () {
    assertNull(ArtifactSpec::validateNotes(null), 'Null returns null');
    assertNull(ArtifactSpec::validateNotes(''), 'Empty string returns null');
    assertEquals('Valid notes', ArtifactSpec::validateNotes('Valid notes'), 'Valid notes');
    assertEquals("Line 1\nLine 2\tTab", ArtifactSpec::validateNotes("Line 1\nLine 2\tTab"), 'Newlines and tabs preserved');
    assertEquals('Clean', ArtifactSpec::validateNotes("Clean\x00\x01\x02"), 'Control chars removed');

    assertThrows(fn() => ArtifactSpec::validateNotes(str_repeat('a', 5001)), \InvalidArgumentException::class, 'Rejects >5000 chars');
});

runTest('ArtifactSpec::detectFormatFromFilename', function () {
    assertEquals('apk', ArtifactSpec::detectFormatFromFilename('app-release.apk'), 'Detects apk');
    assertEquals('appimage', ArtifactSpec::detectFormatFromFilename('app.AppImage'), 'Detects AppImage');
    assertEquals('appimage', ArtifactSpec::detectFormatFromFilename('app.appimage'), 'Detects appimage');
    assertEquals('tar.gz', ArtifactSpec::detectFormatFromFilename('archive.tar.gz'), 'Detects tar.gz');
    assertNull(ArtifactSpec::detectFormatFromFilename('unknown.xyz'), 'Returns null for unknown');
});

// ============================================================
// VAULT CATALOG TESTS
// ============================================================

runTest('VaultCatalog CRUD', function () {
    $tmpDir = sys_get_temp_dir() . '/pav_test_' . bin2hex(random_bytes(8));
    @mkdir($tmpDir, 0755, true);
    $catalogPath = $tmpDir . '/catalog.json';
    $storagePath = $tmpDir . '/storage';
    @mkdir($storagePath, 0755, true);

    $catalog = new VaultCatalog($catalogPath, $storagePath, false);

    // Create test file
    $testFile = $storagePath . '/test.apk';
    file_put_contents($testFile, 'fake apk content');
    $sha256 = hash_file('sha256', $testFile);

    // Create artifact
    $artifact = $catalog->create([
        'app' => 'Test App',
        'version' => '1.0.0',
        'channel' => 'stable',
        'format' => 'apk',
        'filename' => 'test.apk',
        'size' => filesize($testFile),
        'sha256' => $sha256,
        'devices' => ['device1'],
        'notes' => 'Test notes',
    ]);

    assertEquals('Test App', $artifact['app'], 'App name stored');
    assertEquals('1.0.0', $artifact['version'], 'Version stored');
    assertEquals('stable', $artifact['channel'], 'Channel stored');
    assertEquals('apk', $artifact['format'], 'Format stored');
    assertEquals('android', $artifact['platform'], 'Platform derived');
    assertEquals(0, $artifact['downloads'], 'Downloads initialized to 0');
    assertNotNull($artifact['id'], 'ID generated');
    assertNotNull($artifact['created_at'], 'Created timestamp set');

    // Get artifact
    $fetched = $catalog->get($artifact['id']);
    assertNotNull($fetched, 'Artifact retrieved');
    assertEquals($artifact['id'], $fetched['id'], 'ID matches');

    // List artifacts
    $list = $catalog->list([]);
    assertEquals(1, count($list), 'List returns 1 artifact');

    // Filter by app
    $filtered = $catalog->list(['app' => 'Test']);
    assertEquals(1, count($filtered), 'Filter by app works');

    $filtered = $catalog->list(['app' => 'NonExistent']);
    assertEquals(0, count($filtered), 'Filter by non-existent app returns empty');

    // Filter by platform
    $filtered = $catalog->list(['platform' => 'android']);
    assertEquals(1, count($filtered), 'Filter by platform works');

    $filtered = $catalog->list(['platform' => 'linux']);
    assertEquals(0, count($filtered), 'Filter by wrong platform returns empty');

    // Filter by channel
    $filtered = $catalog->list(['channel' => 'stable']);
    assertEquals(1, count($filtered), 'Filter by channel works');

    // Filter by format
    $filtered = $catalog->list(['format' => 'apk']);
    assertEquals(1, count($filtered), 'Filter by format works');

    // Search query
    $filtered = $catalog->list(['q' => 'Test']);
    assertEquals(1, count($filtered), 'Search query works');

    // Increment downloads
    $result = $catalog->incrementDownloads($artifact['id']);
    assertTrue($result, 'Increment returns true');
    $fetched = $catalog->get($artifact['id']);
    assertEquals(1, $fetched['downloads'], 'Downloads incremented');

    // Delete artifact
    $deleted = $catalog->delete($artifact['id']);
    assertTrue($deleted, 'Delete returns true');
    assertNull($catalog->get($artifact['id']), 'Artifact removed from catalog');
    assertFalse(is_file($testFile), 'File removed from storage');

    // Cleanup
    @unlink($catalogPath);
    @rmdir($storagePath);
    @rmdir($tmpDir);
});

runTest('VaultCatalog seed data', function () {
    $tmpDir = sys_get_temp_dir() . '/pav_seed_' . bin2hex(random_bytes(8));
    @mkdir($tmpDir, 0755, true);
    $catalogPath = $tmpDir . '/catalog.json';
    $storagePath = $tmpDir . '/storage';
    @mkdir($storagePath, 0755, true);

    // Create seed files
    $seedFiles = [
        'meshpit-1.2.3.apk',
        'meshpit-1.2.3-x86_64.AppImage',
        'apexview-2.0.0-beta.2.apk',
        'budgetapp-1.5.1.apk',
        'cordon-0.9.4-nightly.flatpak',
        'pycentric-cli-3.1.0-windows-x64.exe',
        'pycentric-cli-3.1.0-macos-universal.dmg',
    ];

    foreach ($seedFiles as $f) {
        file_put_contents($storagePath . '/' . $f, str_repeat('x', 1000));
    }

    $catalog = new VaultCatalog($catalogPath, $storagePath);
    $artifacts = $catalog->list([]);

    assertEquals(7, count($artifacts), 'Seed creates 7 artifacts');

    $apps = $catalog->getApps();
    assertEquals(5, count($apps), '5 unique apps');
    assertContains($apps, 'The Mesh Pit');
    assertContains($apps, 'Apex View');
    assertContains($apps, 'Budget App');
    assertContains($apps, 'Cordon');
    assertContains($apps, 'PyCentric CLI');

    $stats = $catalog->getStats();
    assertEquals(7, $stats['total_files'], 'Stats total files');
    assertTrue($stats['total_bytes'] > 0, 'Stats total bytes > 0');
    assertTrue(isset($stats['by_platform']['android']), 'Stats by platform');
    assertTrue(isset($stats['by_channel']['stable']), 'Stats by channel');
    assertTrue(isset($stats['by_format']['apk']), 'Stats by format');

    // Cleanup
    foreach ($seedFiles as $f) { @unlink($storagePath . '/' . $f); }
    @unlink($catalogPath);
    @rmdir($storagePath);
    @rmdir($tmpDir);
});

runTest('VaultCatalog validation', function () {
    $tmpDir = sys_get_temp_dir() . '/pav_val_' . bin2hex(random_bytes(8));
    @mkdir($tmpDir, 0755, true);
    $catalogPath = $tmpDir . '/catalog.json';
    $storagePath = $tmpDir . '/storage';
    @mkdir($storagePath, 0755, true);

    $catalog = new VaultCatalog($catalogPath, $storagePath, false);

    // Missing app
    assertThrows(
        fn() => $catalog->create(['version' => '1.0.0', 'channel' => 'stable', 'format' => 'apk', 'filename' => 'x.apk', 'size' => 10, 'sha256' => 'a'.str_repeat('0',63)]),
        \InvalidArgumentException::class,
        'Rejects missing app'
    );

    // Invalid version
    assertThrows(
        fn() => $catalog->create(['app' => 'Test', 'version' => '1.0', 'channel' => 'stable', 'format' => 'apk', 'filename' => 'x.apk', 'size' => 10, 'sha256' => 'a'.str_repeat('0',63)]),
        \InvalidArgumentException::class,
        'Rejects invalid version'
    );

    // Invalid channel
    assertThrows(
        fn() => $catalog->create(['app' => 'Test', 'version' => '1.0.0', 'channel' => 'alpha', 'format' => 'apk', 'filename' => 'x.apk', 'size' => 10, 'sha256' => 'a'.str_repeat('0',63)]),
        \InvalidArgumentException::class,
        'Rejects invalid channel'
    );

    // Invalid format
    assertThrows(
        fn() => $catalog->create(['app' => 'Test', 'version' => '1.0.0', 'channel' => 'stable', 'format' => 'ipa', 'filename' => 'x.ipa', 'size' => 10, 'sha256' => 'a'.str_repeat('0',63)]),
        \InvalidArgumentException::class,
        'Rejects invalid format'
    );

    // Invalid SHA-256
    assertThrows(
        fn() => $catalog->create(['app' => 'Test', 'version' => '1.0.0', 'channel' => 'stable', 'format' => 'apk', 'filename' => 'x.apk', 'size' => 10, 'sha256' => 'invalid']),
        \InvalidArgumentException::class,
        'Rejects invalid SHA-256'
    );

    // File not in storage
    assertThrows(
        fn() => $catalog->create(['app' => 'Test', 'version' => '1.0.0', 'channel' => 'stable', 'format' => 'apk', 'filename' => 'missing.apk', 'size' => 10, 'sha256' => 'a'.str_repeat('0',63)]),
        \RuntimeException::class,
        'Rejects missing file'
    );

    // Size mismatch
    $testFile = $storagePath . '/size.apk';
    file_put_contents($testFile, 'content');
    assertThrows(
        fn() => $catalog->create(['app' => 'Test', 'version' => '1.0.0', 'channel' => 'stable', 'format' => 'apk', 'filename' => 'size.apk', 'size' => 999, 'sha256' => hash_file('sha256', $testFile)]),
        \RuntimeException::class,
        'Rejects size mismatch'
    );

    // SHA-256 mismatch
    assertThrows(
        fn() => $catalog->create(['app' => 'Test', 'version' => '1.0.0', 'channel' => 'stable', 'format' => 'apk', 'filename' => 'size.apk', 'size' => 7, 'sha256' => 'b'.str_repeat('0',63)]),
        \RuntimeException::class,
        'Rejects SHA-256 mismatch'
    );

    // Cleanup
    @unlink($testFile);
    @unlink($catalogPath);
    @rmdir($storagePath);
    @rmdir($tmpDir);
});

// ============================================================
// CHUNKED UPLOADER TESTS
// ============================================================

runTest('ChunkedUploader init/receive/complete', function () {
    $tmpDir = sys_get_temp_dir() . '/pav_chunk_' . bin2hex(random_bytes(8));
    @mkdir($tmpDir, 0755, true);
    $uploadTmp = $tmpDir . '/uploads_tmp';
    $storagePath = $tmpDir . '/storage';
    @mkdir($uploadTmp, 0755, true);
    @mkdir($storagePath, 0755, true);

    $uploader = new ChunkedUploader($uploadTmp, 1024); // 1KB chunks for testing

    // Create test file content
    $content = 'This is test content for chunked upload. '.str_repeat('x', 500);
    $sha256 = hash('sha256', $content);

    // Init
    $init = $uploader->init([
        'filename' => 'test.apk',
        'totalSize' => strlen($content),
        'totalChunks' => 3,
        'sha256' => $sha256,
        'app' => 'Test App',
        'version' => '1.0.0',
        'channel' => 'stable',
        'format' => 'apk',
        'devices' => ['dev1'],
        'notes' => 'Test',
    ]);

    assertNotNull($init['uploadId'], 'Upload ID generated');
    assertEquals(1024, $init['chunkSize'], 'Chunk size returned');

    $uploadId = $init['uploadId'];

    // Receive chunks
    $chunks = [
        substr($content, 0, 300),
        substr($content, 300, 300),
        substr($content, 600),
    ];

    foreach ($chunks as $i => $chunk) {
        $result = $uploader->receiveChunk($uploadId, $i, $chunk);
        assertEquals($i + 1, $result['received'], "Chunk $i received count");
        assertEquals(3, $result['totalChunks'], "Total chunks");
        assertEquals($i === 2, $result['complete'], "Complete flag on last chunk");
    }

    // Duplicate chunk (idempotent)
    $result = $uploader->receiveChunk($uploadId, 1, $chunks[1]);
    assertEquals(3, $result['received'], 'Duplicate chunk idempotent');

    // Complete
    $complete = $uploader->complete($uploadId, $storagePath);
    assertEquals('test.apk', $complete['filename'], 'Filename returned');
    assertEquals(strlen($content), $complete['size'], 'Size matches');
    assertEquals($sha256, $complete['sha256'], 'SHA-256 matches');
    assertNotNull($complete['artifact'], 'Artifact meta returned');

    // Verify file exists
    $finalPath = $storagePath . '/test.apk';
    assertTrue(is_file($finalPath), 'Final file created');
    assertEquals($content, file_get_contents($finalPath), 'Content matches');

    // Status check after complete
    assertNull($uploader->getStatus($uploadId), 'Session cleaned up');

    // Cleanup
    @unlink($finalPath);
    @rmdir($storagePath);
    @rmdir($uploadTmp);
    @rmdir($tmpDir);
});

runTest('ChunkedUploader validation errors', function () {
    $tmpDir = sys_get_temp_dir() . '/pav_chunk_err_' . bin2hex(random_bytes(8));
    @mkdir($tmpDir, 0755, true);
    $uploadTmp = $tmpDir . '/uploads_tmp';
    @mkdir($uploadTmp, 0755, true);

    $uploader = new ChunkedUploader($uploadTmp, 1024);

    // Path traversal in filename - should be sanitized, not rejected
    $init = $uploader->init(['filename' => '../../../etc/passwd', 'totalSize' => 100, 'totalChunks' => 1, 'sha256' => 'a'.str_repeat('0',63), 'app' => 'A', 'version' => '1.0.0', 'channel' => 'stable', 'format' => 'apk']);
    $sessionDir = $uploadTmp . '/' . $init['uploadId'];
    $meta = json_decode(file_get_contents($sessionDir . '/meta.json'), true);
    assertEquals('passwd', $meta['filename'], 'Filename sanitized to basename');

    // Invalid totalSize
    assertThrows(
        fn() => $uploader->init(['filename' => 'test.apk', 'totalSize' => 0, 'totalChunks' => 1, 'sha256' => 'a'.str_repeat('0',63), 'app' => 'A', 'version' => '1.0.0', 'channel' => 'stable', 'format' => 'apk']),
        \InvalidArgumentException::class,
        'Rejects zero totalSize'
    );

    // Invalid totalChunks
    assertThrows(
        fn() => $uploader->init(['filename' => 'test.apk', 'totalSize' => 100, 'totalChunks' => 0, 'sha256' => 'a'.str_repeat('0',63), 'app' => 'A', 'version' => '1.0.0', 'channel' => 'stable', 'format' => 'apk']),
        \InvalidArgumentException::class,
        'Rejects zero totalChunks'
    );

    // File too large
    assertThrows(
        fn() => $uploader->init(['filename' => 'test.apk', 'totalSize' => 600 * 1024 * 1024, 'totalChunks' => 10, 'sha256' => 'a'.str_repeat('0',63), 'app' => 'A', 'version' => '1.0.0', 'channel' => 'stable', 'format' => 'apk']),
        \InvalidArgumentException::class,
        'Rejects >500MB'
    );

    // Invalid SHA-256
    assertThrows(
        fn() => $uploader->init(['filename' => 'test.apk', 'totalSize' => 100, 'totalChunks' => 1, 'sha256' => 'invalid', 'app' => 'A', 'version' => '1.0.0', 'channel' => 'stable', 'format' => 'apk']),
        \InvalidArgumentException::class,
        'Rejects invalid SHA-256'
    );

    // Init valid session for further tests
    $init = $uploader->init(['filename' => 'test.apk', 'totalSize' => 300, 'totalChunks' => 3, 'sha256' => 'a'.str_repeat('0',63), 'app' => 'A', 'version' => '1.0.0', 'channel' => 'stable', 'format' => 'apk']);
    $uploadId = $init['uploadId'];

    // Invalid chunk index
    assertThrows(
        fn() => $uploader->receiveChunk($uploadId, -1, 'data'),
        \InvalidArgumentException::class,
        'Rejects negative chunk index'
    );
    assertThrows(
        fn() => $uploader->receiveChunk($uploadId, 3, 'data'),
        \InvalidArgumentException::class,
        'Rejects chunk index >= totalChunks'
    );

    // Chunk too large
    assertThrows(
        fn() => $uploader->receiveChunk($uploadId, 0, str_repeat('x', 2048)),
        \InvalidArgumentException::class,
        'Rejects chunk > maxChunkSize'
    );

    // Complete with missing chunks
    assertThrows(
        fn() => $uploader->complete($uploadId, $tmpDir . '/storage'),
        \InvalidArgumentException::class,
        'Rejects incomplete chunks'
    );

    // Complete with wrong SHA-256 (will fail at verification)
    $uploader->receiveChunk($uploadId, 0, 'chunk0');
    $uploader->receiveChunk($uploadId, 1, 'chunk1');
    $uploader->receiveChunk($uploadId, 2, 'chunk2');
    assertThrows(
        fn() => $uploader->complete($uploadId, $tmpDir . '/storage'),
        \RuntimeException::class,
        'Rejects SHA-256 mismatch on complete'
    );

    // Cleanup
    @rmdir($uploadTmp);
    @rmdir($tmpDir);
});

runTest('ChunkedUploader abort and cleanup', function () {
    $tmpDir = sys_get_temp_dir() . '/pav_chunk_abort_' . bin2hex(random_bytes(8));
    @mkdir($tmpDir, 0755, true);
    $uploadTmp = $tmpDir . '/uploads_tmp';
    @mkdir($uploadTmp, 0755, true);

    $uploader = new ChunkedUploader($uploadTmp, 1024);

    $init = $uploader->init(['filename' => 'test.apk', 'totalSize' => 100, 'totalChunks' => 2, 'sha256' => 'a'.str_repeat('0',63), 'app' => 'A', 'version' => '1.0.0', 'channel' => 'stable', 'format' => 'apk']);
    $uploadId = $init['uploadId'];

    $uploader->receiveChunk($uploadId, 0, 'chunk0');

    $aborted = $uploader->abort($uploadId);
    assertTrue($aborted, 'Abort returns true');
    assertNull($uploader->getStatus($uploadId), 'Session removed after abort');

    // Abort non-existent
    $aborted = $uploader->abort('non-existent');
    assertFalse($aborted, 'Abort non-existent returns false');

    // Cleanup stale
    $init2 = $uploader->init(['filename' => 'test2.apk', 'totalSize' => 100, 'totalChunks' => 1, 'sha256' => 'b'.str_repeat('0',63), 'app' => 'A', 'version' => '1.0.0', 'channel' => 'stable', 'format' => 'apk']);
    // Manually update timestamp to old
    $sessionDir = $uploadTmp . '/' . $init2['uploadId'];
    $metaPath = $sessionDir . '/meta.json';
    $meta = json_decode(file_get_contents($metaPath), true);
    $meta['updated_at'] = time() - 7200;
    file_put_contents($metaPath, json_encode($meta));

    $cleaned = $uploader->cleanupStale(3600);
    assertEquals(1, $cleaned, 'Cleanup removed 1 stale session');

    @rmdir($uploadTmp);
    @rmdir($tmpDir);
});

// ============================================================
// AUTH GUARD TESTS
// ============================================================

runTest('AuthGuard constant-time verification', function () {
    $token = 'secret-admin-token-12345';
    $guard = new AuthGuard($token);

    // Valid token
    assertTrue($guard->verify($token), 'Valid token passes');
    assertTrue($guard->verify('secret-admin-token-12345'), 'Same token passes');

    // Invalid tokens
    assertFalse($guard->verify('wrong-token'), 'Wrong token fails');
    assertFalse($guard->verify(''), 'Empty token fails');
    assertFalse($guard->verify(null), 'Null token fails');
    assertFalse($guard->verify($token . 'x'), 'Token with extra char fails');
    assertFalse($guard->verify(substr($token, 1)), 'Token missing first char fails');

    // Constant-time: different lengths should not leak timing
    // We can't easily test timing in PHP, but hash_equals is used
    $guard2 = new AuthGuard('short');
    assertFalse($guard2->verify('verylongtokenindeed'), 'Different length fails');
});

runTest('AuthGuard extractToken', function () {
    // Simulate $_SERVER
    $originalServer = $_SERVER;

    // Bearer token
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer abc123';
    $_SERVER['HTTP_X_VAULT_TOKEN'] = '';
    assertEquals('abc123', AuthGuard::extractToken(), 'Extracts Bearer token');

    // X-Vault-Token header
    $_SERVER['HTTP_AUTHORIZATION'] = '';
    $_SERVER['HTTP_X_VAULT_TOKEN'] = 'vault-token-456';
    assertEquals('vault-token-456', AuthGuard::extractToken(), 'Extracts X-Vault-Token');

    // Bearer takes precedence
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer bearer-token';
    $_SERVER['HTTP_X_VAULT_TOKEN'] = 'vault-token';
    assertEquals('bearer-token', AuthGuard::extractToken(), 'Bearer takes precedence');

    // None
    $_SERVER['HTTP_AUTHORIZATION'] = '';
    $_SERVER['HTTP_X_VAULT_TOKEN'] = '';
    assertNull(AuthGuard::extractToken(), 'Returns null when none');

    // Malformed auth header
    $_SERVER['HTTP_AUTHORIZATION'] = 'Basic dXNlcjpwYXNz';
    assertNull(AuthGuard::extractToken(), 'Ignores non-Bearer auth');

    $_SERVER = $originalServer;
});

runTest('AuthGuard fromEnv', function () {
    $originalEnv = $_ENV;
    $originalGetenv = getenv('VAULT_ADMIN_TOKEN');

    // From config array
    $guard = AuthGuard::fromEnv(['admin_token' => 'config-token']);
    assertTrue($guard->verify('config-token'), 'From config array');

    // From $_ENV
    $_ENV['VAULT_ADMIN_TOKEN'] = 'env-token';
    $guard = AuthGuard::fromEnv();
    assertTrue($guard->verify('env-token'), 'From $_ENV');

    // From getenv
    $_ENV = [];
    putenv('VAULT_ADMIN_TOKEN=getenv-token');
    $guard = AuthGuard::fromEnv();
    assertTrue($guard->verify('getenv-token'), 'From getenv');

    // Missing token throws
    $_ENV = [];
    putenv('VAULT_ADMIN_TOKEN=');
    assertThrows(
        fn() => AuthGuard::fromEnv(),
        \RuntimeException::class,
        'Throws when no token configured'
    );

    $_ENV = $originalEnv;
    putenv('VAULT_ADMIN_TOKEN=' . ($originalGetenv ?: ''));
});

// ============================================================
// INTEGRATION TEST: Full upload flow
// ============================================================

runTest('Integration: Full upload via VaultCatalog + ChunkedUploader', function () {
    $tmpDir = sys_get_temp_dir() . '/pav_integration_' . bin2hex(random_bytes(8));
    @mkdir($tmpDir, 0755, true);
    $catalogPath = $tmpDir . '/catalog.json';
    $storagePath = $tmpDir . '/storage';
    $uploadTmp = $tmpDir . '/uploads_tmp';
    @mkdir($storagePath, 0755, true);
    @mkdir($uploadTmp, 0755, true);

    $catalog = new VaultCatalog($catalogPath, $storagePath, false);
    $uploader = new ChunkedUploader($uploadTmp, 2048);

    // Create test file
    $content = 'Integration test file content. '.str_repeat('data', 200);
    $sha256 = hash('sha256', $content);
    $fileName = 'integration-test.apk';

    // Chunked upload
    $init = $uploader->init([
        'filename' => $fileName,
        'totalSize' => strlen($content),
        'totalChunks' => 3,
        'sha256' => $sha256,
        'app' => 'Integration App',
        'version' => '1.0.0',
        'channel' => 'beta',
        'format' => 'apk',
        'devices' => ['test-device'],
        'notes' => 'Integration test',
    ]);

    $chunks = [
        substr($content, 0, 300),
        substr($content, 300, 300),
        substr($content, 600),
    ];

    foreach ($chunks as $i => $chunk) {
        $uploader->receiveChunk($init['uploadId'], $i, $chunk);
    }

    $complete = $uploader->complete($init['uploadId'], $storagePath);

    // Create catalog entry
    $artifact = $catalog->create($complete['artifact']);

    // Verify
    assertEquals('Integration App', $artifact['app']);
    assertEquals('1.0.0', $artifact['version']);
    assertEquals('beta', $artifact['channel']);
    assertEquals('apk', $artifact['format']);
    assertEquals('android', $artifact['platform']);
    assertEquals($sha256, $artifact['sha256']);

    // Download counter
    $catalog->incrementDownloads($artifact['id']);
    $fetched = $catalog->get($artifact['id']);
    assertEquals(1, $fetched['downloads']);

    // Stats
    $stats = $catalog->getStats();
    assertEquals(1, $stats['total_files']);
    assertEquals(strlen($content), $stats['total_bytes']);

    // Delete
    $catalog->delete($artifact['id']);
    assertNull($catalog->get($artifact['id']), 'Artifact removed after delete');

    // Cleanup
    @unlink($catalogPath);
    @rmdir($storagePath);
    @rmdir($uploadTmp);
    @rmdir($tmpDir);
});

// ============================================================
// SUMMARY
// ============================================================
echo "\n";
echo str_repeat('=', 60) . "\n";
echo "TEST SUMMARY\n";
echo str_repeat('=', 60) . "\n";
echo "Passed:  $passed\n";
echo "Failed:  $failed\n";
echo "Total:   " . ($passed + $failed) . "\n";

if ($failed > 0) {
    echo "\n❌ SOME TESTS FAILED\n";
    exit(1);
} else {
    echo "\n✅ ALL TESTS PASSED\n";
    exit(0);
}