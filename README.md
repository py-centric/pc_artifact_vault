# pc_artifact_vault

Artifactory-style Release & Installer Download Portal engineered for **Afrihost cPanel shared hosting** (PHP 8.2+, zero extensions, flat-file JSON catalog, zero CDNs, zero Google Fonts, zero telemetry, zero Unicode em/en dashes).

## Features

- **Zero-dependency PHP 8.2+** -- no Composer, no extensions beyond core
- **Flat-file JSON catalog** -- atomic writes with file locking, no database needed
- **Resumable chunked uploads** -- bypasses 8-32 MB `upload_max_filesize` limits
- **SHA-256 verification** -- on upload finalize and download (ETag, X-Checksum-SHA256)
- **Range header support** -- resumable downloads for large installers
- **Executive Zero-CDN UI** -- Tri-theme (Dark/Light/High-Contrast AAA), Calm Mode, KPI strip
- **Admin token auth** -- constant-time Bearer/X-Vault-Token verification
- **Auto-seed catalog** -- realistic PyCentric sample releases on first boot

## Quick Start (Afrihost cPanel)

### 1. Upload Files
Upload the entire `pc_artifact_vault` folder to your home directory (above `public_html`):
```
/home/yourusername/pc_artifact_vault/
```

### 2. Create Subdomain or Addon Domain
In cPanel → **Subdomains** or **Addon Domains**, point the document root to:
```
/home/yourusername/pc_artifact_vault/public
```

### 3. Set PHP Version
In cPanel → **MultiPHP Manager**, set the domain to **PHP 8.2** or higher.

### 4. Configure Environment
Copy `config/vault_config.php.example` to `config/vault_config.php` and set your admin token:
```php
<?php
return [
    'admin_token' => 'your-secure-random-token-here',
    'storage_path' => __DIR__ . '/../storage',
    'catalog_path' => __DIR__ . '/../data/catalog.json',
    'upload_tmp_path' => __DIR__ . '/../uploads_tmp',
    'max_chunk_size' => 5 * 1024 * 1024, // 5 MB
];
```

### 5. Set Permissions
```bash
chmod 755 /home/yourusername/pc_artifact_vault/public
chmod 755 /home/yourusername/pc_artifact_vault/storage
chmod 755 /home/yourusername/pc_artifact_vault/uploads_tmp
chmod 644 /home/yourusername/pc_artifact_vault/data/catalog.json
```

### 6. Verify .htaccess
The `public/.htaccess` is included and handles:
- Security headers (CSP, HSTS, X-Frame-Options, etc.)
- Disables PHP execution inside `storage/`
- Clean routing to `index.php`
- Streaming downloads with Range support

### 7. Test
Visit `https://yourdomain.com/api/health` -- should return JSON health check.
Visit `https://yourdomain.com/` -- should show the Executive Release Portal UI.

## API Endpoints

| Method | Endpoint | Auth | Description |
|--------|----------|------|-------------|
| GET | `/api/health` | Public | Health check |
| GET | `/api/artifacts` | Public | List with filters `?q=&platform=&channel=&app=` |
| GET | `/api/artifacts/{id}` | Public | Single artifact |
| GET | `/api/download/{id}` | Public | Stream file (Range, ETag, X-Checksum-SHA256) |
| POST | `/api/upload/init` | Admin | Start chunked upload |
| POST | `/api/upload/chunk` | Admin | Upload chunk |
| POST | `/api/upload/complete` | Admin | Finalize + SHA-256 verify |
| POST | `/api/artifacts/upload` | Admin | Single-shot multipart upload |
| DELETE | `/api/artifacts/{id}` | Admin | Delete artifact |

## Python CLI Publisher

```bash
python3 scripts/publish_artifact.py \
  --url https://yourdomain.com \
  --token your-admin-token \
  --file ./build/app-release.apk \
  --app "The Mesh Pit" \
  --version "1.2.3" \
  --channel stable \
  --platform android \
  --format apk \
  --devices "SM-S918,SM-S938" \
  --notes "Bug fixes and performance improvements"
```

## Running Tests

```bash
php -l src/*.php public/index.php
php tests/run_tests.php
python3 -m py_compile scripts/publish_artifact.py
```

## License

MIT License -- see [LICENSE](LICENSE).