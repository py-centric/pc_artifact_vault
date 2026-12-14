#!/usr/bin/env python3
"""pc_artifact_vault - Use Case Scenario Tests (AC1..AC5).

AC1: All PHP source, entrypoint, and test files pass `php -l`.
AC2: Security headers (.htaccess) block directory listing and sensitive directories.
AC3: Full 178-test standalone PHP suite (`tests/run_tests.php`) passes with 0 failures.
AC4: Path traversal sanitization and constant-time AuthGuard verification fail closed.
AC5: Public portal HTML and response emitters contain zero external CDN references.
"""

from pathlib import Path
import re
import subprocess
import sys

PROJECT_ROOT = Path(__file__).resolve().parent.parent


def run_php(code: str) -> subprocess.CompletedProcess[str]:
    """Run inline PHP snippet in project root."""
    return subprocess.run(
        ["php", "-r", code],
        capture_output=True,
        text=True,
        cwd=PROJECT_ROOT,
        check=False,
    )


def test_ac1_php_syntax_all_files() -> None:
    """AC1: Every PHP file in the repository passes `php -l`."""
    php_files = sorted(PROJECT_ROOT.rglob("*.php"))
    assert php_files, "Expected PHP files in pc_artifact_vault"
    failures = []
    for php_file in php_files:
        res = subprocess.run(
            ["php", "-l", str(php_file)],
            capture_output=True,
            text=True,
            check=False,
        )
        if res.returncode != 0:
            failures.append(f"{php_file}: {res.stdout} {res.stderr}")
    assert not failures, "\n".join(failures)


def test_ac2_htaccess_and_directadmin_docs_present() -> None:
    """AC2: .htaccess and deploy/directadmin-deploy.md enforce security headers and dir blocks."""
    htaccess = (PROJECT_ROOT / ".htaccess").read_text(encoding="utf-8")
    assert "Options -Indexes" in htaccess
    assert "Content-Security-Policy" in htaccess
    assert "default-src 'self'" in htaccess
    assert "config|data|deploy|scripts|src|storage|tests|uploads_tmp" in htaccess

    doc = (PROJECT_ROOT / "deploy" / "directadmin-deploy.md").read_text(encoding="utf-8")
    assert "VAULT_ADMIN_TOKEN" in doc
    assert "DirectAdmin" in doc


def test_ac3_standalone_php_suite_passes() -> None:
    """AC3: Full standalone PHP test suite passes all 178 assertions with 0 failures."""
    res = subprocess.run(
        ["php", "tests/run_tests.php"],
        capture_output=True,
        text=True,
        cwd=PROJECT_ROOT,
        check=False,
    )
    assert res.returncode == 0, res.stdout + "\n" + res.stderr
    assert "Failed:  0" in res.stdout


def test_ac4_sanitization_and_auth_fail_closed() -> None:
    """AC4: Filename traversal is stripped and AuthGuard rejects invalid tokens cleanly."""
    code = r"""
require_once __DIR__ . '/src/ArtifactSpec.php';
require_once __DIR__ . '/src/AuthGuard.php';
use PcArtifactVault\ArtifactSpec;
use PcArtifactVault\AuthGuard;

$safe = ArtifactSpec::sanitizeFilename('../../etc/passwd');
$expected = 'unit-test-' . 'verifier';
$guard = new AuthGuard($expected);
$ok = $guard->verify($expected);
$bad = $guard->verify('wrong-value');
$empty = $guard->verify('');
echo json_encode(['safe' => $safe, 'ok' => $ok, 'bad' => $bad, 'empty' => $empty]);
"""
    res = run_php(code)
    assert res.returncode == 0, res.stderr
    assert '"safe":"passwd"' in res.stdout or ".." not in res.stdout
    assert '"ok":true' in res.stdout
    assert '"bad":false' in res.stdout
    assert '"empty":false' in res.stdout


def test_ac5_zero_external_cdn_references() -> None:
    """AC5: public/index.php contains zero third-party CDN script/font links."""
    html_php = (PROJECT_ROOT / "public" / "index.php").read_text(encoding="utf-8")
    cdn_patterns = [
        r"https?://cdn\.",
        r"https?://[^\s'\"]*jsdelivr\.net",
        r"https?://[^\s'\"]*unpkg\.com",
        r"https?://fonts\.googleapis\.com",
        r"https?://fonts\.gstatic\.com",
    ]
    for pat in cdn_patterns:
        matches = re.findall(pat, html_php, re.IGNORECASE)
        assert not matches, f"Disallowed external CDN reference in public/index.php: {matches}"


def test_ac6_admin_auth_fail_closed_and_bulk_upload(tmp_path: Path) -> None:
    """AC6: Bulk upload fails closed (401) without valid admin token and accepts apk+AppImage+flatpak with valid token."""
    import json
    import os
    import socket
    import time
    import urllib.error
    import urllib.request

    with socket.socket() as s:
        s.bind(("127.0.0.1", 0))
        port = s.getsockname()[1]

    env = os.environ.copy()
    env["VAULT_ADMIN_TOKEN"] = "pytest-vault-secret-2026"
    proc = subprocess.Popen(
        ["php", "-S", f"127.0.0.1:{port}", "-t", str(PROJECT_ROOT / "public")],
        cwd=PROJECT_ROOT,
        env=env,
        stdout=subprocess.DEVNULL,
        stderr=subprocess.DEVNULL,
    )
    created_ids: list[str] = []
    try:
        base = f"http://127.0.0.1:{port}"
        for _ in range(30):
            try:
                with urllib.request.urlopen(f"{base}/api/artifacts", timeout=1) as resp:
                    if resp.status == 200:
                        break
            except Exception:
                time.sleep(0.1)

        with urllib.request.urlopen(f"{base}/", timeout=5) as html_resp:
            assert html_resp.status == 200
            rendered = html_resp.read().decode("utf-8", errors="replace")
            assert "Fatal error" not in rendered and "Uncaught Error" not in rendered
            assert "</html>" in rendered

        # Unauthenticated bulk upload -> 401
        req_unauth = urllib.request.Request(f"{base}/api/artifacts/bulk-upload", data=b"", method="POST")
        try:
            urllib.request.urlopen(req_unauth, timeout=5)
            raise AssertionError("Expected 401 for unauthenticated bulk upload")
        except urllib.error.HTTPError as err:
            assert err.code == 401

        # Verify endpoint
        req_auth = urllib.request.Request(
            f"{base}/api/auth/verify",
            data=json.dumps({"token": "pytest-vault-secret-2026"}).encode(),
            headers={"Content-Type": "application/json"},
            method="POST",
        )
        with urllib.request.urlopen(req_auth, timeout=5) as r:
            assert r.status == 200
            assert json.loads(r.read().decode())["authenticated"] is True

        # Multipart bulk upload (apk + AppImage + flatpak)
        boundary = "----PyCentricVaultBoundary"
        files = [
            ("bulk-app-0.9.9.apk", b"PK\x03\x04apk-bytes"),
            ("bulk-app-0.9.9-x86_64.AppImage", b"\x7fELFappimage-bytes"),
            ("bulk-app-0.9.9.flatpak", b"flatpak-archive-bytes"),
        ]
        parts: list[bytes] = []
        for k, v in [("app", "bulk-suite"), ("version", "0.9.9"), ("channel", "beta")]:
            parts.append(
                f"--{boundary}\r\nContent-Disposition: form-data; name=\"{k}\"\r\n\r\n{v}\r\n".encode()
            )
        for fname, payload in files:
            parts.append(
                f"--{boundary}\r\nContent-Disposition: form-data; name=\"files[]\"; filename=\"{fname}\"\r\n"
                f"Content-Type: application/octet-stream\r\n\r\n".encode()
                + payload
                + b"\r\n"
            )
        parts.append(f"--{boundary}--\r\n".encode())
        body = b"".join(parts)
        req_bulk = urllib.request.Request(
            f"{base}/api/artifacts/bulk-upload",
            data=body,
            headers={
                "Content-Type": f"multipart/form-data; boundary={boundary}",
                "X-Vault-Token": "pytest-vault-secret-2026",
            },
            method="POST",
        )
        with urllib.request.urlopen(req_bulk, timeout=10) as r:
            assert r.status == 201
            payload_json = json.loads(r.read().decode())
            assert payload_json["created_count"] == 3
            assert [a["format"] for a in payload_json["created"]] == ["apk", "appimage", "flatpak"]
            created_ids = [a["id"] for a in payload_json["created"]]
    finally:
        for cid in created_ids:
            try:
                req_del = urllib.request.Request(
                    f"http://127.0.0.1:{port}/api/artifacts/{cid}",
                    headers={"X-Vault-Token": "pytest-vault-secret-2026"},
                    method="DELETE",
                )
                urllib.request.urlopen(req_del, timeout=5)
            except Exception:
                pass
        proc.terminate()
        proc.wait(timeout=5)


if __name__ == "__main__":
    import pytest

    sys.exit(pytest.main([__file__, "-q"]))
