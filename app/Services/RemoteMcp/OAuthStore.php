<?php

declare(strict_types=1);

namespace App\Services\RemoteMcp;

use PDO;
use RuntimeException;
use Throwable;

/**
 * SQLite persistence for the remote MCP OAuth flow, in its own file outside the workspace database.
 * Stores only sha256 hashes of request ids, codes and tokens. Ported from Sessioneer's OAuthStore.
 */
final class OAuthStore
{
    public const int MAX_LOCKOUT_FAILURES = 5;

    public const int MAX_ATTEMPTS_PER_REQUEST = 3;

    public const int WRITE_RATE_WINDOW = 600;

    private const int FAILURE_WINDOW = 900;

    private const int REGISTRATION_WINDOW = 3600;

    private const int MAX_REGISTRATIONS_PER_HOUR = 20;

    private const int MAX_CLIENTS = 100;

    private const int MAX_PENDING_AUTH_REQUESTS = 200;

    private const int STALE_CLIENT_SECONDS = 3600;

    private ?PDO $pdo = null;

    public static function path(): string
    {
        return RemoteMcpConfig::stateDir().'/oauth.sqlite';
    }

    private function db(): PDO
    {
        if ($this->pdo instanceof PDO) {
            return $this->pdo;
        }
        $dir = RemoteMcpConfig::stateDir();
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('MCP state directory is unavailable');
        }
        @chmod($dir, 0700);
        $path = self::path();
        // SQLite creates the -wal and -shm files later itself, so a chmod of the main file alone misses them.
        $umask = umask(0077);
        try {
            $pdo = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            @chmod($path, 0600);
            $pdo->exec('PRAGMA busy_timeout=1000');
            $pdo->exec('PRAGMA journal_mode=WAL');
        } finally {
            umask($umask);
        }
        $this->schema($pdo);

        return $this->pdo = $pdo;
    }

    private function schema(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS clients (client_id TEXT PRIMARY KEY, client_name TEXT, redirect_uris TEXT NOT NULL, issued_at INTEGER NOT NULL)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS auth_requests (request_id_hash TEXT PRIMARY KEY, client_id TEXT NOT NULL, redirect_uri TEXT NOT NULL, code_challenge TEXT NOT NULL, state TEXT, resource TEXT, expires_at INTEGER NOT NULL, used INTEGER NOT NULL DEFAULT 0, attempts INTEGER NOT NULL DEFAULT 0)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS codes (id INTEGER PRIMARY KEY AUTOINCREMENT, code_hash TEXT NOT NULL UNIQUE, client_id TEXT NOT NULL, redirect_uri TEXT NOT NULL, code_challenge TEXT NOT NULL, expires_at INTEGER NOT NULL, used INTEGER NOT NULL DEFAULT 0, scope TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS tokens (token_hash TEXT PRIMARY KEY, kind TEXT NOT NULL, client_id TEXT NOT NULL, family_id INTEGER NOT NULL, expires_at INTEGER NOT NULL, revoked INTEGER NOT NULL DEFAULT 0, used INTEGER NOT NULL DEFAULT 0, scope TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS failures (at INTEGER NOT NULL)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS registrations (at INTEGER NOT NULL)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS rate (at REAL NOT NULL)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS write_rate (at INTEGER NOT NULL)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS ip_hits (bucket TEXT NOT NULL, ip_hash TEXT NOT NULL, at INTEGER NOT NULL)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS ip_hits_lookup ON ip_hits (bucket, ip_hash, at)');
    }

    private function secret(int $bytes): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    /**
     * Runs $work inside BEGIN IMMEDIATE, so concurrent web workers serialise on the store.
     *
     * @template T
     *
     * @param  callable(PDO): T  $work
     * @return T
     */
    private function immediate(callable $work): mixed
    {
        $pdo = $this->db();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $result = $work($pdo);
            $pdo->exec('COMMIT');

            return $result;
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    private static function count(PDO $pdo, string $table): int
    {
        $statement = $pdo->query('SELECT COUNT(*) FROM '.$table);

        return $statement === false ? 0 : (int) $statement->fetchColumn();
    }

    // -- clients ----------------------------------------------------------------------------

    /** @return array{client_name: ?string, redirect_uris: list<string>}|null */
    public function client(string $clientId): ?array
    {
        $statement = $this->db()->prepare('SELECT client_name, redirect_uris FROM clients WHERE client_id = ?');
        $statement->execute([$clientId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (! is_array($row)) {
            return null;
        }
        $uris = json_decode((string) $row['redirect_uris'], true);

        return [
            'client_name' => is_string($row['client_name']) ? $row['client_name'] : null,
            'redirect_uris' => is_array($uris) ? array_values(array_map(strval(...), $uris)) : [],
        ];
    }

    /**
     * Registers a client atomically; returns 'rate' or 'cap' when a limit is hit, else null.
     *
     * @param  list<string>  $redirectUris
     */
    public function registerClient(string $clientId, int $issuedAt, array $redirectUris, ?string $clientName): ?string
    {
        return $this->immediate(static function (PDO $pdo) use ($clientId, $issuedAt, $redirectUris, $clientName): ?string {
            $pdo->prepare('DELETE FROM registrations WHERE at < ?')->execute([$issuedAt - self::REGISTRATION_WINDOW]);
            if (self::count($pdo, 'registrations') >= self::MAX_REGISTRATIONS_PER_HOUR) {
                return 'rate';
            }
            // Registration is open to anyone, so a full table must not lock the owner out for good:
            // a client older than an hour with no live token and no pending request is dropped first.
            $pdo->prepare(
                'DELETE FROM clients WHERE issued_at < ?'
                .' AND client_id NOT IN (SELECT client_id FROM tokens WHERE revoked = 0 AND expires_at >= ?)'
                .' AND client_id NOT IN (SELECT client_id FROM auth_requests WHERE expires_at >= ?)'
            )->execute([$issuedAt - self::STALE_CLIENT_SECONDS, $issuedAt, $issuedAt]);
            if (self::count($pdo, 'clients') >= self::MAX_CLIENTS) {
                return 'cap';
            }
            $pdo->prepare('INSERT INTO clients (client_id, client_name, redirect_uris, issued_at) VALUES (?, ?, ?, ?)')
                ->execute([$clientId, $clientName, (string) json_encode($redirectUris), $issuedAt]);
            $pdo->prepare('INSERT INTO registrations (at) VALUES (?)')->execute([$issuedAt]);

            return null;
        });
    }

    // -- auth requests ----------------------------------------------------------------------

    /** @param array{request_id_hash: string, client_id: string, redirect_uri: string, code_challenge: string, state: ?string, resource: ?string, expires_at: int} $request */
    public function createAuthRequest(array $request, int $now): bool
    {
        $pdo = $this->db();
        // Any registered client can open the form, so this unauthenticated write prunes and is capped.
        $pdo->prepare('DELETE FROM auth_requests WHERE expires_at < ?')->execute([$now]);
        // Used codes outlive their 60 s so a late replay still revokes the tokens issued from them.
        $pdo->prepare('DELETE FROM codes WHERE expires_at < ?')->execute([$now - RemoteMcpConfig::refreshTtl()]);
        $pdo->prepare('DELETE FROM tokens WHERE expires_at < ?')->execute([$now]);
        if (self::count($pdo, 'auth_requests') >= self::MAX_PENDING_AUTH_REQUESTS) {
            return false;
        }
        $pdo->prepare('INSERT INTO auth_requests (request_id_hash, client_id, redirect_uri, code_challenge, state, resource, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$request['request_id_hash'], $request['client_id'], $request['redirect_uri'], $request['code_challenge'], $request['state'], $request['resource'], $request['expires_at']]);

        return true;
    }

    /** @return array{client_id: string, redirect_uri: string, code_challenge: string, state: ?string, resource: ?string, expires_at: int, used: int}|null */
    public function findAuthRequest(string $hash): ?array
    {
        $statement = $this->db()->prepare('SELECT client_id, redirect_uri, code_challenge, state, resource, expires_at, used FROM auth_requests WHERE request_id_hash = ?');
        $statement->execute([$hash]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return ! is_array($row) ? null : [
            'client_id' => (string) $row['client_id'],
            'redirect_uri' => (string) $row['redirect_uri'],
            'code_challenge' => (string) $row['code_challenge'],
            'state' => is_string($row['state']) ? $row['state'] : null,
            'resource' => is_string($row['resource']) ? $row['resource'] : null,
            'expires_at' => (int) $row['expires_at'],
            'used' => (int) $row['used'],
        ];
    }

    public function consumeAuthRequest(string $hash): void
    {
        $this->db()->prepare('UPDATE auth_requests SET used = 1 WHERE request_id_hash = ?')->execute([$hash]);
    }

    // -- codes ------------------------------------------------------------------------------

    public function issueCode(string $codeHash, string $clientId, string $redirectUri, string $codeChallenge, int $expiresAt, string $scope): void
    {
        $this->db()->prepare('INSERT INTO codes (code_hash, client_id, redirect_uri, code_challenge, expires_at, scope) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$codeHash, $clientId, $redirectUri, $codeChallenge, $expiresAt, $scope]);
    }

    // -- failures (global passphrase lockout) ----------------------------------------------

    public function recentFailures(int $now): int
    {
        return $this->immediate(static function (PDO $pdo) use ($now): int {
            $pdo->prepare('DELETE FROM failures WHERE at < ?')->execute([$now - self::FAILURE_WINDOW]);

            return self::count($pdo, 'failures');
        });
    }

    /**
     * Reserves one passphrase attempt before it is checked, so concurrent submissions cannot exceed the caps.
     * The reservation is a failure row until releaseAttempt() removes it after a correct approval.
     *
     * @return array{status: 'ok'|'locked'|'invalid', failure_id?: int, attempts?: int}
     */
    public function reserveAttempt(string $requestHash, int $now): array
    {
        return $this->immediate(static function (PDO $pdo) use ($requestHash, $now): array {
            $pdo->prepare('DELETE FROM failures WHERE at < ?')->execute([$now - self::FAILURE_WINDOW]);
            if (self::count($pdo, 'failures') >= self::MAX_LOCKOUT_FAILURES) {
                return ['status' => 'locked'];
            }
            $statement = $pdo->prepare('SELECT attempts FROM auth_requests WHERE request_id_hash = ? AND used = 0 AND expires_at > ?');
            $statement->execute([$requestHash, $now]);
            $attempts = $statement->fetchColumn();
            if ($attempts === false || (int) $attempts >= self::MAX_ATTEMPTS_PER_REQUEST) {
                return ['status' => 'invalid'];
            }
            $pdo->prepare('UPDATE auth_requests SET attempts = attempts + 1 WHERE request_id_hash = ?')->execute([$requestHash]);
            $pdo->prepare('INSERT INTO failures (at) VALUES (?)')->execute([$now]);

            return ['status' => 'ok', 'failure_id' => (int) $pdo->lastInsertId(), 'attempts' => (int) $attempts + 1];
        });
    }

    public function releaseAttempt(int $failureId): void
    {
        $this->db()->prepare('DELETE FROM failures WHERE rowid = ?')->execute([$failureId]);
    }

    // -- code exchange / refresh rotation --------------------------------------------------

    /** @return array{ok: bool, access_token?: string, refresh_token?: string, scope?: string, error?: string} */
    public function exchangeCode(string $codeHash, string $clientId, string $redirectUri, string $verifierChallenge, int $now): array
    {
        return $this->immediate(function (PDO $pdo) use ($codeHash, $clientId, $redirectUri, $verifierChallenge, $now): array {
            $statement = $pdo->prepare('SELECT id, client_id, redirect_uri, code_challenge, expires_at, used, scope FROM codes WHERE code_hash = ?');
            $statement->execute([$codeHash]);
            $code = $statement->fetch(PDO::FETCH_ASSOC);
            if (! is_array($code)) {
                return ['ok' => false, 'error' => 'invalid_grant'];
            }
            $codeId = (int) $code['id'];
            if ((int) $code['used'] !== 0) {
                // Reusing a code revokes every token ever issued from it.
                $pdo->prepare('UPDATE tokens SET revoked = 1 WHERE family_id = ?')->execute([$codeId]);

                return ['ok' => false, 'error' => 'invalid_grant'];
            }
            if ((int) $code['expires_at'] <= $now || (string) $code['client_id'] !== $clientId || (string) $code['redirect_uri'] !== $redirectUri) {
                return ['ok' => false, 'error' => 'invalid_grant'];
            }
            if (! hash_equals((string) $code['code_challenge'], $verifierChallenge)) {
                return ['ok' => false, 'error' => 'invalid_grant'];
            }
            $pdo->prepare('UPDATE codes SET used = 1 WHERE id = ?')->execute([$codeId]);
            $scope = (string) $code['scope'];
            [$access, $refresh] = $this->insertTokens($pdo, $clientId, $codeId, $now, $scope);

            return ['ok' => true, 'access_token' => $access, 'refresh_token' => $refresh, 'scope' => $scope];
        });
    }

    /** @return array{ok: bool, access_token?: string, refresh_token?: string, scope?: string, error?: string} */
    public function rotateRefresh(string $refreshHash, string $clientId, int $now): array
    {
        return $this->immediate(function (PDO $pdo) use ($refreshHash, $clientId, $now): array {
            $statement = $pdo->prepare('SELECT kind, client_id, family_id, expires_at, revoked, used, scope FROM tokens WHERE token_hash = ?');
            $statement->execute([$refreshHash]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            if (! is_array($row) || (string) $row['kind'] !== 'refresh' || (int) $row['revoked'] !== 0 || (string) $row['client_id'] !== $clientId) {
                return ['ok' => false, 'error' => 'invalid_grant'];
            }
            $familyId = (int) $row['family_id'];
            if ((int) $row['used'] !== 0) {
                // Presenting an already-rotated refresh token revokes the whole family.
                $pdo->prepare('UPDATE tokens SET revoked = 1 WHERE family_id = ?')->execute([$familyId]);

                return ['ok' => false, 'error' => 'invalid_grant'];
            }
            if ((int) $row['expires_at'] <= $now) {
                return ['ok' => false, 'error' => 'invalid_grant'];
            }
            $pdo->prepare('UPDATE tokens SET used = 1 WHERE token_hash = ?')->execute([$refreshHash]);
            $scope = (string) $row['scope'];
            [$access, $refresh] = $this->insertTokens($pdo, $clientId, $familyId, $now, $scope);

            return ['ok' => true, 'access_token' => $access, 'refresh_token' => $refresh, 'scope' => $scope];
        });
    }

    /** @return array{client_id: string, scope: string}|null */
    public function authenticateToken(string $hash, int $now): ?array
    {
        $statement = $this->db()->prepare('SELECT client_id, kind, revoked, expires_at, scope FROM tokens WHERE token_hash = ?');
        $statement->execute([$hash]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (! is_array($row) || (string) $row['kind'] !== 'access' || (int) $row['revoked'] !== 0 || (int) $row['expires_at'] <= $now) {
            return null;
        }

        return ['client_id' => (string) $row['client_id'], 'scope' => (string) $row['scope']];
    }

    /** @return array{string, string} the plaintext access and refresh tokens */
    private function insertTokens(PDO $pdo, string $clientId, int $familyId, int $now, string $scope): array
    {
        $access = $this->secret(32);
        $refresh = $this->secret(32);
        $statement = $pdo->prepare('INSERT INTO tokens (token_hash, kind, client_id, family_id, expires_at, revoked, used, scope) VALUES (?, ?, ?, ?, ?, 0, 0, ?)');
        $statement->execute([hash('sha256', $access), 'access', $clientId, $familyId, $now + RemoteMcpConfig::accessTtl(), $scope]);
        $statement->execute([hash('sha256', $refresh), 'refresh', $clientId, $familyId, $now + RemoteMcpConfig::refreshTtl(), $scope]);

        return [$access, $refresh];
    }

    // -- rate limits (rolling windows, shared across web workers) --------------------------

    /** Counts one /mcp request unless the rolling 60 s limit is already reached; true when counted. */
    public function reserveRequest(float $now): bool
    {
        return $this->immediate(static function (PDO $pdo) use ($now): bool {
            $pdo->prepare('DELETE FROM rate WHERE at < ?')->execute([$now - 60]);
            if (self::count($pdo, 'rate') >= RemoteMcpConfig::rateLimit()) {
                return false;
            }
            $pdo->prepare('INSERT INTO rate (at) VALUES (?)')->execute([$now]);

            return true;
        });
    }

    /** Counts one write tool call unless the rolling window's limit is already reached; true when counted. */
    public function reserveWrite(int $now): bool
    {
        return $this->immediate(static function (PDO $pdo) use ($now): bool {
            $pdo->prepare('DELETE FROM write_rate WHERE at <= ?')->execute([$now - self::WRITE_RATE_WINDOW]);
            if (self::count($pdo, 'write_rate') >= RemoteMcpConfig::writeRateLimit()) {
                return false;
            }
            $pdo->prepare('INSERT INTO write_rate (at) VALUES (?)')->execute([$now]);

            return true;
        });
    }

    /**
     * Counts one request from $ip in $bucket unless $limit requests already ran in the rolling window;
     * true when counted. Only a hash of the IP is stored.
     */
    public function reserveForIp(string $bucket, string $ip, int $limit, int $window, int $now): bool
    {
        $ipHash = hash('sha256', $ip);

        return $this->immediate(static function (PDO $pdo) use ($bucket, $ipHash, $limit, $window, $now): bool {
            $pdo->prepare('DELETE FROM ip_hits WHERE bucket = ? AND at <= ?')->execute([$bucket, $now - $window]);
            $statement = $pdo->prepare('SELECT COUNT(*) FROM ip_hits WHERE bucket = ? AND ip_hash = ?');
            $statement->execute([$bucket, $ipHash]);
            if ((int) $statement->fetchColumn() >= $limit) {
                return false;
            }
            $pdo->prepare('INSERT INTO ip_hits (bucket, ip_hash, at) VALUES (?, ?, ?)')->execute([$bucket, $ipHash, $now]);

            return true;
        });
    }
}
