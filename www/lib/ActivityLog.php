<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/UserContext.php';

final class ActivityLog {
  /**
   * How the current request arrived, when it is not a page: 'api' (a direct
   * call to www/api/) or 'mcp' (an AI agent's tool call). The API's front
   * door sets these for the length of a request; every entry written
   * meanwhile carries them, so no management method has to pass them along.
   * Left null, an entry is 'web', or 'cron' when PHP runs from the command
   * line (a scheduled job, a script).
   */
  public static ?string $via = null;
  /** The api_tokens row behind an 'api' or 'mcp' request. */
  public static ?int $apiTokenId = null;

  public const VIA_LABELS = ['web' => 'Web', 'api' => 'API', 'mcp' => 'MCP', 'cron' => 'Scheduled job'];

  private static function pdo(): \PDO {
    return pdo();
  }

  /** web, api, mcp or cron for an entry written now. */
  public static function currentVia(): string {
    if (self::$via !== null && isset(self::VIA_LABELS[self::$via])) {
      return self::$via;
    }
    return PHP_SAPI === 'cli' ? 'cron' : 'web';
  }

  /**
   * Whether activity_log has the via / api_token_id columns yet. They come
   * with a migration, and the log must keep working on an install where the
   * code has been deployed and the migration not applied yet.
   */
  private static ?bool $hasViaColumns = null;
  private static function hasViaColumns(): bool {
    if (self::$hasViaColumns === null) {
      try {
        self::$hasViaColumns = (bool)self::pdo()->query("SHOW COLUMNS FROM activity_log LIKE 'via'")->fetch();
      } catch (\Throwable $e) {
        self::$hasViaColumns = false;
      }
    }
    return self::$hasViaColumns;
  }

  /**
   * Write an activity entry to DB and append to a line-delimited log file.
   * IMPORTANT:
   * - Do not perform any extra queries here (e.g., to look up names/emails).
   * - Callers should pass only metadata they already have.
   *
   * @param ?UserContext $ctx  The actor context (may be null for system actions)
   * @param string       $actionType  Application-defined action identifier (e.g. 'user.update_profile')
   * @param array        $metadata  Arbitrary key-value pairs to json_encode and store
   */
  public static function log(?\UserContext $ctx, string $actionType, array $metadata = []): void {
    // Normalize
    $action = trim((string)$actionType);
    if ($action === '') return;

    $userId = $ctx ? (int)$ctx->id : null;

    // When the actor is a developer using "login as", attribute the action to
    // the impersonated user but record who was really behind the keyboard.
    if ($ctx && $ctx->impersonatorId !== null && !isset($metadata['impersonator_user_id'])) {
      $metadata['impersonator_user_id'] = (int)$ctx->impersonatorId;
    }

    $via = self::currentVia();
    $tokenId = in_array($via, ['api', 'mcp'], true) ? self::$apiTokenId : null;

    // Store in DB. The first statement records how the action arrived; the
    // second is the same row without that, for an install whose activity_log
    // does not have those columns yet (migration pending).
    $json = json_encode($metadata, JSON_UNESCAPED_SLASHES);
    foreach ([true, false] as $withVia) {
      try {
        $st = self::pdo()->prepare($withVia
          ? "INSERT INTO activity_log (user_id, action_type, json_metadata, created_at, via, api_token_id)
             VALUES (:user_id, :action_type, :json_metadata, NOW(), :via, :api_token_id)"
          : "INSERT INTO activity_log (user_id, action_type, json_metadata, created_at)
             VALUES (:user_id, :action_type, :json_metadata, NOW())"
        );
        if ($userId === null) {
          $st->bindValue(':user_id', null, \PDO::PARAM_NULL);
        } else {
          $st->bindValue(':user_id', $userId, \PDO::PARAM_INT);
        }
        $st->bindValue(':action_type', $action, \PDO::PARAM_STR);
        $st->bindValue(':json_metadata', $json, \PDO::PARAM_STR);
        if ($withVia) {
          $st->bindValue(':via', $via, \PDO::PARAM_STR);
          if ($tokenId === null) {
            $st->bindValue(':api_token_id', null, \PDO::PARAM_NULL);
          } else {
            $st->bindValue(':api_token_id', $tokenId, \PDO::PARAM_INT);
          }
        }
        $st->execute();
        break;
      } catch (\Throwable $e) {
        // Swallow DB errors to avoid breaking main flows
      }
    }

    // Append to file as JSON line (best effort)
    try {
      $logDir = dirname(__DIR__) . '/logs';
      if (!is_dir($logDir)) {
        @mkdir($logDir, 0775, true);
      }
      $logPath = $logDir . '/activity.log';

      $payload = [
        'ts' => gmdate('c'),
        'user_id' => $userId,
        'action' => $action,
        'meta' => $metadata,
      ];
      if ($via !== 'web') {
        $payload['via'] = $via;
        if ($tokenId !== null) {
          $payload['api_token_id'] = $tokenId;
        }
      }
      $line = json_encode($payload, JSON_UNESCAPED_SLASHES) . PHP_EOL;
      @file_put_contents($logPath, $line, FILE_APPEND | LOCK_EX);
    } catch (\Throwable $e) {
      // Best effort only
    }
  }

  /**
   * Retrieve recent activity with optional filters.
   * Filters:
   * - user_id: ?int
   * - action_type: ?string
   * - since: ?string (Y-m-d or Y-m-d H:i:s)
   * - until: ?string (Y-m-d or Y-m-d H:i:s)
   * - via: ?string (web, api, mcp, cron)
   * Each row also carries via, api_token_id and api_token_name.
   */
  public static function list(array $filters = [], int $limit = 50, int $offset = 0): array {
    $limit = max(1, min(500, (int)$limit));
    $offset = max(0, (int)$offset);

    $where = [];
    $params = [];

    if (isset($filters['user_id']) && $filters['user_id'] !== null && $filters['user_id'] !== '') {
      $where[] = 'user_id = :user_id';
      $params[':user_id'] = (int)$filters['user_id'];
    }
    if (isset($filters['action_type']) && trim((string)$filters['action_type']) !== '') {
      $where[] = 'action_type = :action_type';
      $params[':action_type'] = trim((string)$filters['action_type']);
    }
    if (isset($filters['since']) && trim((string)$filters['since']) !== '') {
      $where[] = 'created_at >= :since';
      $params[':since'] = trim((string)$filters['since']);
    }
    if (isset($filters['until']) && trim((string)$filters['until']) !== '') {
      $where[] = 'created_at <= :until';
      $params[':until'] = trim((string)$filters['until']);
    }
    if (isset($filters['via']) && trim((string)$filters['via']) !== '' && self::hasViaColumns()) {
      $where[] = 'via = :via';
      $params[':via'] = trim((string)$filters['via']);
    }

    // via and the token's name, where the install has them (see hasViaColumns).
    $sql = self::hasViaColumns()
      ? 'SELECT id, created_at, user_id, action_type, json_metadata, via, api_token_id,
                (SELECT t.name FROM api_tokens t WHERE t.id = activity_log.api_token_id) AS api_token_name
         FROM activity_log'
      : "SELECT id, created_at, user_id, action_type, json_metadata, 'web' AS via, NULL AS api_token_id, NULL AS api_token_name
         FROM activity_log";
    if (!empty($where)) {
      $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY id DESC LIMIT ' . $limit . ' OFFSET ' . $offset;

    $st = self::pdo()->prepare($sql);
    foreach ($params as $k => $v) {
      $st->bindValue($k, $v, is_int($v) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
    }
    $st->execute();
    $rows = $st->fetchAll() ?: [];

    // Optionally decode JSON for convenience (non-breaking)
    foreach ($rows as &$r) {
      $meta = (string)($r['json_metadata'] ?? '');
      $r['metadata'] = $meta !== '' ? json_decode($meta, true) : null;
    }

    return $rows;
  }

  /**
   * Count total activities matching filters (for pagination).
   * Filters: user_id, action_type, since, until
   */
  public static function count(array $filters = []): int {
    $where = [];
    $params = [];

    if (isset($filters['user_id']) && $filters['user_id'] !== null && $filters['user_id'] !== '') {
      $where[] = 'user_id = :user_id';
      $params[':user_id'] = (int)$filters['user_id'];
    }
    if (isset($filters['action_type']) && trim((string)$filters['action_type']) !== '') {
      $where[] = 'action_type = :action_type';
      $params[':action_type'] = trim((string)$filters['action_type']);
    }
    if (isset($filters['since']) && trim((string)$filters['since']) !== '') {
      $where[] = 'created_at >= :since';
      $params[':since'] = trim((string)$filters['since']);
    }
    if (isset($filters['until']) && trim((string)$filters['until']) !== '') {
      $where[] = 'created_at <= :until';
      $params[':until'] = trim((string)$filters['until']);
    }
    if (isset($filters['via']) && trim((string)$filters['via']) !== '' && self::hasViaColumns()) {
      $where[] = 'via = :via';
      $params[':via'] = trim((string)$filters['via']);
    }

    $sql = 'SELECT COUNT(*) AS c FROM activity_log';
    if (!empty($where)) {
      $sql .= ' WHERE ' . implode(' AND ', $where);
    }

    $st = self::pdo()->prepare($sql);
    foreach ($params as $k => $v) {
      $st->bindValue($k, $v, is_int($v) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
    }
    $st->execute();
    $row = $st->fetch();
    return (int)($row['c'] ?? 0);
  }

  /**
   * List distinct action types for UI filters.
   * Returns array of strings sorted ascending.
   */
  public static function distinctActionTypes(): array {
    $st = self::pdo()->query('SELECT DISTINCT action_type FROM activity_log ORDER BY action_type ASC');
    $rows = $st->fetchAll() ?: [];
    $out = [];
    foreach ($rows as $r) {
      $v = trim((string)($r['action_type'] ?? ''));
      if ($v !== '') $out[] = $v;
    }
    return $out;
  }
}
