<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/UserContext.php';
require_once __DIR__ . '/ActivityLog.php';

/**
 * API tokens (docs/api-spec.md §2): how a program, or a person's AI agent,
 * calls www/api/ and www/mcp/ as that person.
 *
 * Two rules sit behind everything here:
 *  - A token belongs to a real user and acts as that user, with that user's
 *    permissions. There are no bot or service accounts.
 *  - A person makes their own tokens. Nobody makes one for someone else.
 *
 * `scopes` can narrow one token: '*' narrows nothing, and a list leaves the
 * token only those powers (never more than its user has). New tokens are
 * read-only unless full access is chosen. Only the SHA-256 of a token is
 * stored, so a token can be shown exactly once, when it is made.
 */
class ApiTokens {

    /** Every scope a token can be narrowed to, with what it allows. */
    public const SCOPES = [
        'read' => 'Read everything the person may see (not the logs, not SQL)',
        'people:write' => 'Students, teachers, parents, users, instruments and family links',
        'users:admin' => 'Who is an admin or a developer',
        'schedule:write' => 'Reservations (not confirming them), hold blocks, lessons, attendance, notes, materials',
        'billing:write' => 'Anything that posts to a ledger: confirming a reservation, payments, scholarships, credits, fees',
        'leads:write' => 'Leads and uncompleted forms',
        'semesters:write' => 'Semesters, fees, locations, class days and dates, teacher assignments',
        'content:write' => 'Announcements, email templates, settings',
        'imports:write' => 'Committing a CSV import',
        'email:send' => 'Sending email: invites, password resets, test sends',
        'logs:read' => 'The activity log and the email log (developers only)',
        'sql:read' => 'Read-only SQL queries (admins only)',
    ];

    /** How a token is presented. Only a 'url' token is accepted in the MCP address. */
    public const KINDS = [
        'header' => 'Header token: sent as "Authorization: Bearer", by a client that can send a header',
        'url' => 'Connector token: part of the MCP address, for a client that can only be given a URL. It must expire.',
    ];

    /** A connector token's life when none is asked for, and the longest it may be given. */
    public const URL_TOKEN_DEFAULT_DAYS = 30;
    public const URL_TOKEN_MAX_DAYS = 90;

    private static function pdo(): PDO {
        return pdo();
    }

    public static function hashToken(string $rawToken): string {
        return hash('sha256', $rawToken);
    }

    /**
     * Who may have tokens at all. Admins only, to begin with: this is the one
     * line to change when API access opens to teachers, parents and students
     * (docs/api-spec.md §6, phase 5). Takes a users row.
     */
    public static function mayHaveTokens(?array $user): bool {
        return $user !== null && empty($user['is_deleted']) && !empty($user['is_admin']);
    }

    /**
     * '*' or a space-separated list of known scopes, in SCOPES order. A list
     * that names '*' is '*'. An empty list is refused: a token that can do
     * nothing is a mistake, not a choice.
     */
    public static function normalizeScopes(array|string $scopes): string {
        $list = is_array($scopes) ? $scopes : (preg_split('/[\s,]+/', trim($scopes)) ?: []);
        $list = array_values(array_filter(array_map('trim', array_map('strval', $list)), fn($s) => $s !== ''));
        if (in_array('*', $list, true)) {
            return '*';
        }
        if (!$list) {
            throw new InvalidArgumentException('Choose what the token may do: read only, or full access.');
        }
        $unknown = array_diff($list, array_keys(self::SCOPES));
        if ($unknown) {
            throw new InvalidArgumentException('Unknown scope: ' . implode(', ', $unknown) . '.');
        }
        return implode(' ', array_values(array_intersect(array_keys(self::SCOPES), $list)));
    }

    /** Whether a token's scopes allow an endpoint's scope ('a+b' needs both). */
    public static function scopesAllow(string $tokenScopes, string $needed): bool {
        $have = preg_split('/\s+/', trim($tokenScopes)) ?: [];
        if (in_array('*', $have, true)) {
            return true;
        }
        foreach (preg_split('/\s*\+\s*/', $needed) ?: [] as $one) {
            if ($one !== '' && !in_array($one, $have, true)) {
                return false;
            }
        }
        return true;
    }

    /** "Read only", "Read only + SQL", "Full access", or the list itself. */
    public static function describeScopes(string $scopes): string {
        return match ($scopes) {
            '*' => 'Full access',
            'read' => 'Read only',
            'read sql:read' => 'Read only + SQL',
            default => $scopes,
        };
    }

    /**
     * Make a token for the signed-in person ($ctx): it will act as them.
     * Returns ['id' => int, 'token' => string], the only time the token is
     * available.
     *
     * $kind: 'header' or 'url' (KINDS). $scopes: '*', or a list / string of
     * SCOPES; 'read' by default. $expiresAt: 'Y-m-d' or 'Y-m-d H:i:s', or
     * null for no expiry; a 'url' token always expires (30 days when none is
     * given, 90 at most).
     */
    public static function create(?UserContext $ctx, string $name, string $kind = 'header', array|string $scopes = 'read', ?string $expiresAt = null): array {
        $user = self::requireTokenHolder($ctx);
        $name = trim($name);
        if ($name === '') {
            throw new InvalidArgumentException('Give the token a name that says what it is for.');
        }
        if (!isset(self::KINDS[$kind])) {
            throw new InvalidArgumentException('Unknown kind of token.');
        }
        $scopes = self::normalizeScopes($scopes);

        $secondsFromNow = null;
        if ($expiresAt !== null && trim($expiresAt) !== '') {
            $text = trim($expiresAt);
            // A bare date means "through that day".
            $ts = strtotime(preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) ? $text . ' 23:59:59' : $text);
            if ($ts === false || $ts <= time()) {
                throw new InvalidArgumentException('The expiry must be a date in the future.');
            }
            $secondsFromNow = $ts - time();
        }
        if ($kind === 'url') {
            $secondsFromNow ??= self::URL_TOKEN_DEFAULT_DAYS * 86400;
            if ($secondsFromNow > self::URL_TOKEN_MAX_DAYS * 86400 + 86400) {
                throw new InvalidArgumentException('A connector token can last ' . self::URL_TOKEN_MAX_DAYS . ' days at most.');
            }
        }

        $id = self::insert((int)$user['id'], $kind, $name, $scopes, $secondsFromNow, $raw);
        ActivityLog::log($ctx, 'api_token.create', [
            'token_id' => $id, 'name' => $name, 'kind' => $kind, 'scopes' => $scopes, 'expires_at' => self::find($id)['expires_at'],
        ]);
        return ['id' => $id, 'token' => $raw];
    }

    /**
     * Replace one of your own tokens with a new one of the same name, kind
     * and scopes, lasting as long as the old one was made to; the old token
     * stops working. Returns ['id' => int, 'token' => string].
     */
    public static function renew(?UserContext $ctx, int $tokenId): array {
        $user = self::requireTokenHolder($ctx);
        $old = self::find($tokenId);
        if (!$old || (int)$old['user_id'] !== (int)$user['id']) {
            throw new NotFoundException('Token not found.');
        }
        if ($old['revoked_at'] !== null) {
            throw new InvalidArgumentException('That token was revoked. Make a new one instead.');
        }
        $secondsFromNow = null;
        if ($old['expires_at'] !== null) {
            $secondsFromNow = max(86400, strtotime((string)$old['expires_at']) - strtotime((string)$old['created_at']));
        }
        if ($old['kind'] === 'url') {
            $secondsFromNow = min($secondsFromNow ?? self::URL_TOKEN_DEFAULT_DAYS * 86400, self::URL_TOKEN_MAX_DAYS * 86400);
        }
        $id = self::insert((int)$user['id'], (string)$old['kind'], (string)$old['name'], (string)$old['scopes'], $secondsFromNow, $raw);
        self::pdo()->prepare('UPDATE api_tokens SET revoked_at = NOW() WHERE id = ? AND revoked_at IS NULL')->execute([$tokenId]);
        ActivityLog::log($ctx, 'api_token.renew', ['token_id' => $id, 'replaces_token_id' => $tokenId, 'name' => $old['name']]);
        return ['id' => $id, 'token' => $raw];
    }

    /** Stop a token working, for good: your own, or anyone's if you are a developer. */
    public static function revoke(?UserContext $ctx, int $tokenId): void {
        if (!$ctx) {
            throw new ForbiddenException('Login required');
        }
        $token = self::find($tokenId);
        if (!$token) {
            throw new NotFoundException('Token not found.');
        }
        if ((int)$token['user_id'] !== $ctx->id && !self::isDeveloper($ctx)) {
            throw new ForbiddenException('That token is not yours to revoke.');
        }
        self::pdo()->prepare('UPDATE api_tokens SET revoked_at = NOW() WHERE id = ? AND revoked_at IS NULL')->execute([$tokenId]);
        ActivityLog::log($ctx, 'api_token.revoke', ['token_id' => $tokenId, 'token_user_id' => (int)$token['user_id'], 'name' => $token['name']]);
    }

    /** One token row (never the token itself, which is not stored). */
    public static function find(int $tokenId): ?array {
        $st = self::pdo()->prepare('SELECT id, user_id, kind, name, scopes, created_at, last_used_at, expires_at, revoked_at FROM api_tokens WHERE id = ? LIMIT 1');
        $st->execute([$tokenId]);
        return $st->fetch() ?: null;
    }

    /** A person's tokens: the working ones first, newest first. */
    public static function listForUser(int $userId): array {
        $st = self::pdo()->prepare(
            'SELECT id, user_id, kind, name, scopes, created_at, last_used_at, expires_at, revoked_at,
                    (revoked_at IS NULL AND (expires_at IS NULL OR expires_at > NOW())) AS is_active
             FROM api_tokens WHERE user_id = ? ORDER BY is_active DESC, created_at DESC, id DESC'
        );
        $st->execute([$userId]);
        return $st->fetchAll();
    }

    /** Every token with whose it is, for the developers' list. Developers only. */
    public static function listAll(?UserContext $ctx): array {
        if (!$ctx || !self::isDeveloper($ctx)) {
            throw new ForbiddenException('Developers only');
        }
        return self::pdo()->query(
            'SELECT t.id, t.user_id, t.kind, t.name, t.scopes, t.created_at, t.last_used_at, t.expires_at, t.revoked_at,
                    (t.revoked_at IS NULL AND (t.expires_at IS NULL OR t.expires_at > NOW())) AS is_active,
                    u.first_name, u.last_name, u.email, u.is_admin, u.is_deleted
             FROM api_tokens t INNER JOIN users u ON u.id = t.user_id
             ORDER BY is_active DESC, t.created_at DESC, t.id DESC'
        )->fetchAll();
    }

    /**
     * The token row and its user for a presented token, or null when the
     * token is unknown, revoked or expired, or its user may no longer have
     * tokens (deleted, or no longer an admin). $presentedInUrl: the token
     * came in the MCP address, which only a 'url' (connector) token may.
     * Returns ['token' => row, 'user' => users row].
     */
    public static function findValidByToken(string $rawToken, bool $presentedInUrl = false): ?array {
        $rawToken = trim($rawToken);
        if ($rawToken === '') {
            return null;
        }
        $st = self::pdo()->prepare(
            'SELECT id, user_id, kind, name, scopes, created_at, last_used_at, expires_at, revoked_at FROM api_tokens
             WHERE token_hash = ? AND revoked_at IS NULL AND (expires_at IS NULL OR expires_at > NOW()) LIMIT 1'
        );
        $st->execute([self::hashToken($rawToken)]);
        $token = $st->fetch();
        if (!$token || ($presentedInUrl && $token['kind'] !== 'url')) {
            return null;
        }
        require_once __DIR__ . '/UserManagement.php';
        $user = UserManagement::findById((int)$token['user_id']);
        if (!self::mayHaveTokens($user)) {
            return null;
        }
        return ['token' => $token, 'user' => $user];
    }

    /** Record that a token was used, at most once every five minutes. */
    public static function touch(int $tokenId): void {
        self::pdo()->prepare('UPDATE api_tokens SET last_used_at = NOW() WHERE id = ? AND (last_used_at IS NULL OR last_used_at < NOW() - INTERVAL 5 MINUTE)')->execute([$tokenId]);
    }

    /** Is this person an admin who is also a developer (Admin > Maintenance)? */
    public static function isDeveloper(UserContext $ctx): bool {
        require_once __DIR__ . '/UserManagement.php';
        $user = UserManagement::findById($ctx->id);
        return $user && empty($user['is_deleted']) && !empty($user['is_admin']) && !empty($user['is_developer']);
    }

    // ── internals ─────────────────────────────────────────────────────────

    /** The signed-in person's users row, if they may have tokens. */
    private static function requireTokenHolder(?UserContext $ctx): array {
        if (!$ctx) {
            throw new ForbiddenException('Login required');
        }
        require_once __DIR__ . '/UserManagement.php';
        $user = UserManagement::findById($ctx->id);
        if (!self::mayHaveTokens($user)) {
            throw new ForbiddenException('API access is for admins only at the moment.');
        }
        return $user;
    }

    /** Insert a new token row; the raw token comes back in $raw. The expiry is on the database's clock. */
    private static function insert(int $userId, string $kind, string $name, string $scopes, ?int $secondsFromNow, ?string &$raw): int {
        $raw = bin2hex(random_bytes(32));
        self::pdo()->prepare(
            'INSERT INTO api_tokens (user_id, kind, name, token_hash, scopes, expires_at)
             VALUES (?,?,?,?,?, IF(? IS NULL, NULL, NOW() + INTERVAL ? SECOND))'
        )->execute([$userId, $kind, mb_substr($name, 0, 100), self::hashToken($raw), $scopes, $secondsFromNow, $secondsFromNow]);
        return (int)self::pdo()->lastInsertId();
    }
}
