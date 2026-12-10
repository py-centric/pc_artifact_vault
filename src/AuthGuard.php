<?php
/**
 * pc_artifact_vault -- AuthGuard
 * Constant-time Bearer token / X-Vault-Token verification.
 */

declare(strict_types=1);

namespace PcArtifactVault;

class AuthGuard
{
    private string $adminToken;

    /**
     * @param string $adminToken Expected admin token (from env or config)
     */
    public function __construct(string $adminToken)
    {
        $this->adminToken = $adminToken;
    }

    /**
     * Create AuthGuard from environment variable or config array.
     *
     * @param array<string, mixed>|null $config Optional config array with 'admin_token' key
     * @throws \RuntimeException if no token configured
     */
    public static function fromEnv(?array $config = null): self
    {
        $token = $config['admin_token'] ?? $_ENV['VAULT_ADMIN_TOKEN'] ?? getenv('VAULT_ADMIN_TOKEN') ?? '';

        if ($token === '') {
            throw new \RuntimeException("Admin token not configured. Set VAULT_ADMIN_TOKEN env var or config/vault_config.php");
        }

        return new self($token);
    }

    /**
     * Extract token from request headers.
     * Checks Authorization: Bearer <token> and X-Vault-Token: <token>
     *
     * @return string|null token or null if not present
     */
    public static function extractToken(): ?string
    {
        // Check Authorization: Bearer
        $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (str_starts_with($authHeader, 'Bearer ')) {
            return substr($authHeader, 7);
        }

        // Check X-Vault-Token
        $vaultToken = $_SERVER['HTTP_X_VAULT_TOKEN'] ?? '';
        if ($vaultToken !== '') {
            return $vaultToken;
        }

        return null;
    }

    /**
     * Verify token using constant-time comparison.
     *
     * @param string|null $providedToken Token from request (null = not provided)
     * @return bool true if valid
     */
    public function verify(?string $providedToken): bool
    {
        if ($providedToken === null) {
            return false;
        }

        // Constant-time comparison using hash_equals
        // hash_equals requires both strings to be same length, so we hash both first
        // This prevents timing attacks even on token length
        $expectedHash = hash('sha256', $this->adminToken);
        $providedHash = hash('sha256', $providedToken);

        return hash_equals($expectedHash, $providedHash);
    }

    /**
     * Verify token and throw on failure.
     *
     * @param string|null $providedToken Token from request
     * @throws \RuntimeException if token invalid or missing
     */
    public function requireAuth(?string $providedToken): void
    {
        if (!$this->verify($providedToken)) {
            throw new \RuntimeException("Invalid or missing authentication token");
        }
    }

    /**
     * Middleware-style check for use in routing.
     * Returns true if authenticated, false otherwise (sets 401 header).
     */
    public function check(): bool
    {
        $token = self::extractToken();
        if ($this->verify($token)) {
            return true;
        }

        http_response_code(401);
        header('Content-Type: application/json');
        header('WWW-Authenticate: Bearer realm="pc_artifact_vault"');
        echo json_encode([
            'error' => 'unauthorized',
            'message' => 'Valid admin token required. Provide via Authorization: Bearer <token> or X-Vault-Token header.',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return false;
    }
}