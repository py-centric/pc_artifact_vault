# Deploying `pc_artifact_vault` on HostAfrica DirectAdmin (Reseller Starter)

`pc_artifact_vault` is a zero-framework, zero-CDN PHP 8.2+ release artifact server using flat-file JSON metadata and local chunked upload assembly. It requires zero Node.js processes and zero databases on shared hosting.

## 1. Prerequisites on HostAfrica DirectAdmin

- Plan: HostAfrica DirectAdmin Reseller Starter (or any shared hosting account with PHP 8.2+).
- Web server: Apache 2.4 with `mod_headers` and `mod_rewrite` enabled.
- PHP Version: 8.2 or 8.3 (set `PHP_VER = 82` or higher in DirectAdmin Domain Setup).
- Required PHP extensions: standard core only (`json`, `hash`, `openssl`). Zero external Composer or CDN dependencies.

## 2. Directory Layout and DocumentRoot

Option A (Recommended - DocumentRoot pointed directly to `public/`):
1. Upload the repository contents outside `public_html` (for example `/home/<user>/apps/pc_artifact_vault/`).
2. Point the domain or subdomain DocumentRoot to `/home/<user>/apps/pc_artifact_vault/public`, or symlink `public_html -> ../apps/pc_artifact_vault/public`.
3. Copy root `.htaccess` or apply its security headers inside `public/.htaccess` as well so direct downloads remain protected.

Option B (Standard `public_html` root):
1. Deploy files into `/home/<user>/domains/<domain>/public_html/`.
2. The root `.htaccess` blocks direct HTTP requests to `config/`, `data/`, `deploy/`, `scripts/`, `src/`, `storage/`, `tests/`, and `uploads_tmp/` while routing requests into `public/index.php`.

## 3. Configure Environment & Secrets

Create `config/vault_config.php` or configure environment variables in Apache / DirectAdmin FastCGI:

- `VAULT_ADMIN_TOKEN`: Strong random 32+ byte Bearer / `X-Vault-Token` secret (`openssl rand -hex 32`). Never commit tokens to Git.
- `VAULT_STORAGE_PATH`: Writable directory outside web-browsable paths (`../storage`).
- `VAULT_CATALOG_PATH`: Path to `catalog.json` (`../data/catalog.json`).
- `VAULT_UPLOAD_TMP_PATH`: Staging directory for chunked uploads (`../uploads_tmp`).

Set directory permissions so PHP can write catalog and uploaded release binaries:

```bash
chmod 750 storage data uploads_tmp
```

## 4. Upload Limits (PHP INI / `.user.ini`)

For APK, AppImage, deb, rpm, exe, or dmg release uploads, raise PHP body limits to match your chunk size (5 MB chunks by default allow arbitrary total artifact sizes via chunked upload without hitting large single-POST limits):

```ini
upload_max_filesize = 32M
post_max_size = 34M
max_execution_time = 120
display_errors = Off
```

## 5. Verification After Deploy

1. Confirm PHP syntax cleanly on the target host:
   `php -l public/index.php`
2. Run the standalone 178-assertion PHP test suite:
   `php tests/run_tests.php`
3. Verify unauthenticated write requests fail closed with HTTP 401/403 while `GET /` renders the zero-CDN HTML5 portal.
4. Confirm direct GET requests to `/data/catalog.json`, `/config/vault_config.php`, and `/tests/run_tests.php` return HTTP 403 Forbidden.
