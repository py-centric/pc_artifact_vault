#!/usr/bin/env python3
"""
pc_artifact_vault -- Python CLI Publisher
Standalone stdlib-only script for chunked upload + SHA-256 verification.
"""

import sys
import os
import json
import hashlib
import argparse
import mimetypes
from pathlib import Path
from urllib import request, parse, error
from typing import Dict, Any, Optional, List, Tuple


CHUNK_SIZE = 5 * 1024 * 1024  # 5 MB default chunk size
MAX_FILE_SIZE = 500 * 1024 * 1024  # 500 MB


class VaultPublisher:
    def __init__(self, base_url: str, token: str, chunk_size: int = CHUNK_SIZE, timeout: int = 300):
        self.base_url = base_url.rstrip('/')
        self.token = token
        self.chunk_size = chunk_size
        self.timeout = timeout
        self.session_headers = {
            'Authorization': f'Bearer {token}',
            'User-Agent': 'pc_artifact_vault-publisher/1.0',
        }

    def _request(self, method: str, path: str, data: Optional[bytes] = None, headers: Optional[Dict[str, str]] = None, json_body: Optional[Dict] = None) -> Tuple[int, Dict]:
        url = f'{self.base_url}{path}'
        req_headers = self.session_headers.copy()
        if headers:
            req_headers.update(headers)

        body = None
        if json_body is not None:
            body = json.dumps(json_body).encode('utf-8')
            req_headers['Content-Type'] = 'application/json'
        elif data is not None:
            body = data

        req = request.Request(url, data=body, headers=req_headers, method=method)

        try:
            with request.urlopen(req, timeout=self.timeout) as resp:
                resp_data = resp.read()
                if resp_data:
                    return resp.status, json.loads(resp_data.decode('utf-8'))
                return resp.status, {}
        except error.HTTPError as e:
            err_body = e.read()
            try:
                err_json = json.loads(err_body.decode('utf-8'))
                msg = err_json.get('message', err_json.get('error', f'HTTP {e.code}'))
            except (json.JSONDecodeError, UnicodeDecodeError):
                msg = f'HTTP {e.code}: {err_body.decode("utf-8", errors="replace")[:200]}'
            raise RuntimeError(msg) from e
        except Exception as e:
            raise RuntimeError(f'Request failed: {e}') from e

    def compute_sha256(self, file_path: Path) -> str:
        """Compute SHA-256 hash of file."""
        hasher = hashlib.sha256()
        with file_path.open('rb') as f:
            for chunk in iter(lambda: f.read(8192), b''):
                hasher.update(chunk)
        return hasher.hexdigest()

    def validate_file(self, file_path: Path, format_hint: Optional[str] = None) -> str:
        """Validate file exists, size, and detect format from extension."""
        if not file_path.is_file():
            raise FileNotFoundError(f'File not found: {file_path}')

        size = file_path.stat().st_size
        if size == 0:
            raise ValueError('File is empty')
        if size > MAX_FILE_SIZE:
            raise ValueError(f'File too large: {size} bytes (max {MAX_FILE_SIZE})')

        # Detect format from extension
        suffix = file_path.suffix.lower()
        if suffix == '.gz' and file_path.suffixes[-2:] == ['.tar', '.gz']:
            ext = '.tar.gz'
        else:
            ext = suffix

        format_map = {
            '.apk': 'apk', '.aab': 'aab', '.appimage': 'appimage', '.flatpak': 'flatpak',
            '.deb': 'deb', '.rpm': 'rpm', '.exe': 'exe', '.msi': 'msi',
            '.dmg': 'dmg', '.pkg': 'pkg', '.zip': 'zip', '.tar.gz': 'tar.gz',
        }

        detected = format_map.get(ext)
        if format_hint:
            if format_hint not in format_map.values():
                raise ValueError(f'Invalid format: {format_hint}')
            return format_hint
        if not detected:
            raise ValueError(f'Cannot detect format from extension: {ext}. Use --format to specify.')
        return detected

    def init_upload(self, meta: Dict) -> Dict:
        """Initialize chunked upload session."""
        status, data = self._request('POST', '/api/upload/init', json_body=meta)
        if status != 200:
            raise RuntimeError(f'Init failed: {data}')
        return data

    def upload_chunk(self, upload_id: str, chunk_index: int, chunk_data: bytes) -> Dict:
        """Upload a single chunk."""
        path = f'/api/upload/chunk?upload_id={parse.quote(upload_id)}&chunk_index={chunk_index}'
        status, data = self._request('POST', path, data=chunk_data, headers={'Content-Type': 'application/octet-stream'})
        if status != 200:
            raise RuntimeError(f'Chunk {chunk_index} failed: {data}')
        return data

    def complete_upload(self, upload_id: str) -> Dict:
        """Finalize upload and create artifact."""
        status, data = self._request('POST', '/api/upload/complete', json_body={'upload_id': upload_id})
        if status != 200:
            raise RuntimeError(f'Completion failed: {data}')
        return data

    def publish(self, file_path: Path, app: str, version: str, channel: str,
                format_: Optional[str], devices: List[str], notes: Optional[str]) -> Dict:
        """Full publish workflow: validate, chunked upload, verify."""
        print(f'📦 Publishing {file_path.name}...')

        # Validate
        fmt = self.validate_file(file_path, format_)
        print(f'   Format: {fmt}')
        print(f'   Size: {file_path.stat().st_size:,} bytes')

        # Compute SHA-256
        print('   Computing SHA-256...', end=' ', flush=True)
        sha256 = self.compute_sha256(file_path)
        print(f'{sha256}')

        # Prepare metadata
        meta = {
            'filename': file_path.name,
            'totalSize': file_path.stat().st_size,
            'totalChunks': (file_path.stat().st_size + self.chunk_size - 1) // self.chunk_size,
            'sha256': sha256,
            'app': app,
            'version': version,
            'channel': channel,
            'format': fmt,
            'devices': devices,
            'notes': notes,
        }

        # Init upload
        print('   Initializing upload session...')
        init_data = self.init_upload(meta)
        upload_id = init_data['uploadId']
        print(f'   Upload ID: {upload_id}')

        # Upload chunks
        total_chunks = meta['totalChunks']
        print(f'   Uploading {total_chunks} chunk(s)...')

        with file_path.open('rb') as f:
            for i in range(total_chunks):
                chunk = f.read(self.chunk_size)
                if not chunk:
                    break
                self.upload_chunk(upload_id, i, chunk)
                progress = ((i + 1) / total_chunks) * 100
                bar_len = 30
                filled = int(bar_len * (i + 1) / total_chunks)
                bar = '█' * filled + '░' * (bar_len - filled)
                print(f'\r   [{bar}] {progress:.1f}%', end='', flush=True)

        print()  # newline after progress bar

        # Complete
        print('   Finalizing and verifying...')
        result = self.complete_upload(upload_id)

        artifact = result.get('artifact', {})
        print(f'   ✅ Published: {artifact.get("app")} {artifact.get("version")} ({artifact.get("channel")})')
        print(f'   📁 ID: {artifact.get("id")}')
        print(f'   🔗 Download: {self.base_url}/api/download/{artifact.get("id")}')

        return result


def parse_args() -> argparse.Namespace:
    parser = argparse.ArgumentParser(
        description='pc_artifact_vault CLI Publisher -- Chunked upload with SHA-256 verification',
        formatter_class=argparse.RawDescriptionHelpFormatter,
        epilog="""
Examples:
  # Basic publish (format auto-detected from extension)
  python3 publish_artifact.py --url https://vault.example.com --token $TOKEN \\
    --file ./build/app-release.apk --app "My App" --version 1.2.3 --channel stable

  # Explicit format with device tags and notes
  python3 publish_artifact.py --url https://vault.example.com --token $TOKEN \\
    --file ./dist/app.AppImage --app "My App" --version 1.2.3 --channel beta \\
    --format appimage --devices "x86_64,arm64" --notes "Bug fixes"

  # Windows EXE with custom chunk size
  python3 publish_artifact.py --url https://vault.example.com --token $TOKEN \\
    --file ./dist/app.exe --app "My App" --version 2.0.0 --channel nightly \\
    --format exe --chunk-size 10485760

Environment variables:
  VAULT_URL       Base URL of the vault (e.g. https://vault.example.com)
  VAULT_TOKEN     Admin token for authentication
""")
    parser.add_argument('--url', default=os.environ.get('VAULT_URL'),
                        help='Base URL of pc_artifact_vault (or set VAULT_URL env)')
    parser.add_argument('--token', default=os.environ.get('VAULT_TOKEN'),
                        help='Admin token (or set VAULT_TOKEN env)')
    parser.add_argument('--file', required=True, help='Path to installer file')
    parser.add_argument('--app', required=True, help='Application name')
    parser.add_argument('--version', required=True, help='Semantic version (e.g. 1.2.3, 2.0.0-beta.1)')
    parser.add_argument('--channel', required=True, choices=['stable', 'beta', 'nightly'],
                        help='Release channel')
    parser.add_argument('--format', choices=['apk', 'aab', 'appimage', 'flatpak', 'deb', 'rpm',
                        'exe', 'msi', 'dmg', 'pkg', 'zip', 'tar.gz'],
                        help='Installer format (auto-detected from extension if omitted)')
    parser.add_argument('--devices', default='',
                        help='Comma-separated device tags (e.g. "SM-S918,SM-S938,x86_64")')
    parser.add_argument('--notes', default='', help='Release notes (Markdown supported)')
    parser.add_argument('--chunk-size', type=int, default=CHUNK_SIZE,
                        help=f'Chunk size in bytes (default: {CHUNK_SIZE})')
    parser.add_argument('--timeout', type=int, default=300,
                        help='Request timeout in seconds (default: 300)')
    parser.add_argument('--verify', action='store_true',
                        help='Verify download after upload (GET /api/download/{id})')

    return parser.parse_args()


def main() -> int:
    args = parse_args()

    if not args.url:
        print('Error: --url or VAULT_URL environment variable required', file=sys.stderr)
        return 1
    if not args.token:
        print('Error: --token or VAULT_TOKEN environment variable required', file=sys.stderr)
        return 1

    file_path = Path(args.file).resolve()
    devices = [d.strip() for d in args.devices.split(',') if d.strip()] if args.devices else []
    notes = args.notes if args.notes else None

    try:
        publisher = VaultPublisher(args.url, args.token, args.chunk_size, args.timeout)
        result = publisher.publish(file_path, args.app, args.version, args.channel,
                                   args.format, devices, notes)

        if args.verify:
            artifact_id = result.get('artifact', {}).get('id')
            if artifact_id:
                print('   Verifying download...')
                verify_url = f'{args.url}/api/download/{artifact_id}'
                # Just HEAD request to verify
                req = request.Request(verify_url, method='HEAD')
                req.add_header('Authorization', f'Bearer {args.token}')
                with request.urlopen(req, timeout=30) as resp:
                    if resp.status == 200:
                        print(f'   ✅ Download verified (Content-Length: {resp.headers.get("Content-Length")})')
                    else:
                        print(f'   ⚠️  Download verification returned HTTP {resp.status}')

        return 0

    except FileNotFoundError as e:
        print(f'Error: {e}', file=sys.stderr)
        return 1
    except ValueError as e:
        print(f'Error: {e}', file=sys.stderr)
        return 1
    except RuntimeError as e:
        print(f'Error: {e}', file=sys.stderr)
        return 1
    except KeyboardInterrupt:
        print('\nCancelled by user', file=sys.stderr)
        return 130
    except Exception as e:
        print(f'Unexpected error: {e}', file=sys.stderr)
        return 1


if __name__ == '__main__':
    sys.exit(main())