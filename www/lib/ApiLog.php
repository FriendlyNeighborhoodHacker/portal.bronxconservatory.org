<?php
declare(strict_types=1);

/**
 * The API request log (docs/api-spec.md §5.3): one JSON object per line, one
 * line per request, written when the response is sent.
 *
 * Never logged: tokens, the Authorization header, query strings (which is
 * where a connector token travels), request bodies. (The SQL API adds the
 * statement it ran, since there the body is the whole action.) This is separate from the activity_log table, which
 * the management layer keeps writing for every change.
 */
class ApiLog {
    private static float $startedAt = 0.0;
    private static ?int $userId = null;
    private static ?int $tokenId = null;
    private static array $extra = [];

    public static function begin(): void {
        self::$startedAt = microtime(true);
        self::$userId = null;
        self::$tokenId = null;
        self::$extra = [];
    }

    public static function setActor(?int $userId, ?int $tokenId): void {
        self::$userId = $userId;
        self::$tokenId = $tokenId;
    }

    /** Add a field to this request's line (the SQL API's statement). */
    public static function note(string $key, string $value): void {
        self::$extra[$key] = mb_substr($value, 0, 4000);
    }

    private static ?string $fileForTesting = null;

    /** Tests send the log somewhere disposable (null restores the real file). */
    public static function setFileForTesting(?string $path): void {
        self::$fileForTesting = $path;
    }

    /** API_LOG_FILE from config.local.php, else logs/api.log beside the other application logs (never served over HTTP). */
    public static function logFile(): string {
        if (self::$fileForTesting !== null) {
            return self::$fileForTesting;
        }
        if (defined('API_LOG_FILE') && trim((string)API_LOG_FILE) !== '') {
            return (string)API_LOG_FILE;
        }
        return dirname(__DIR__) . '/logs/api.log';
    }

    /** The line for a request: what write() appends. $status is 'ok' or the error code. */
    public static function lineFor(string $status, string $errorMessage = ''): array {
        $line = [
            'ts' => date('c'),
            'method' => (string)($_SERVER['REQUEST_METHOD'] ?? ''),
            'path' => (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: ''),
            'status' => $status,
            'user_id' => self::$userId,
            'token_id' => self::$tokenId,
            'latency_ms' => self::$startedAt > 0 ? (int)round((microtime(true) - self::$startedAt) * 1000) : null,
            'ip' => self::clientIp(),
            'user_agent' => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200),
        ] + self::$extra;
        if ($status !== 'ok' && $errorMessage !== '') {
            $line['error'] = mb_substr($errorMessage, 0, 500);
        }
        return $line;
    }

    public static function write(string $status, string $errorMessage = ''): void {
        try {
            $file = self::logFile();
            if (!is_dir(dirname($file))) {
                @mkdir(dirname($file), 0775, true);
            }
            @file_put_contents($file, json_encode(self::lineFor($status, $errorMessage), JSON_UNESCAPED_SLASHES) . PHP_EOL, FILE_APPEND | LOCK_EX);
        } catch (\Throwable $e) {
            // The log is best effort; a full disk must not fail the request.
        }
    }

    public static function clientIp(): string {
        $forwarded = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
        if ($forwarded !== '') {
            return trim(explode(',', $forwarded)[0]);
        }
        return (string)($_SERVER['REMOTE_ADDR'] ?? '');
    }
}
