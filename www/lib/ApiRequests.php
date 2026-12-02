<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';

/**
 * Makes an API write that posts money safe to send twice
 * (docs/api-spec.md §3.2). The caller makes up a request_id for each entry
 * it means to post. The first call claims the id, runs, and stores its
 * answer; the same call sent again (a program retrying after a timeout) is
 * given that stored answer and posts nothing.
 */
class ApiRequests {
    private static function pdo(): PDO {
        return pdo();
    }

    public static function paramsHash(array $params): string {
        ksort($params);
        return hash('sha256', (string)json_encode($params));
    }

    /**
     * Claim a request id before running the write. Returns null when this is
     * the first time (go ahead), or the stored answer (an array) when the
     * same request already completed. Throws ConflictException when the id
     * was used for something else, or its first attempt has not finished.
     */
    public static function claim(int $userId, string $requestId, string $endpoint, array $params): ?array {
        $requestId = trim($requestId);
        if ($requestId === '' || mb_strlen($requestId) > 100) {
            throw new InvalidArgumentException('request_id must be 1 to 100 characters: any text you make up, different for each entry you mean to post.');
        }
        $hash = self::paramsHash($params);
        try {
            self::pdo()->prepare('INSERT INTO api_requests (user_id, request_id, endpoint, params_hash, response_json) VALUES (?,?,?,?,?)')
                ->execute([$userId, $requestId, $endpoint, $hash, '']);
            return null;
        } catch (PDOException $e) {
            if ((string)$e->getCode() !== '23000') {
                throw $e;
            }
        }
        $st = self::pdo()->prepare('SELECT endpoint, params_hash, response_json FROM api_requests WHERE user_id = ? AND request_id = ?');
        $st->execute([$userId, $requestId]);
        $row = $st->fetch();
        if (!$row) {
            throw new ConflictException('That request_id could not be claimed. Try again.');
        }
        if ($row['endpoint'] !== $endpoint || $row['params_hash'] !== $hash) {
            throw new ConflictException('That request_id was already used for a different request. Use a new request_id for a new entry.');
        }
        if ((string)$row['response_json'] === '') {
            throw new ConflictException('The first request with that request_id has not finished. Check the ledger before trying again.');
        }
        $stored = json_decode((string)$row['response_json'], true);
        return is_array($stored) ? $stored : [];
    }

    /** Keep the answer of a claimed request that succeeded. */
    public static function complete(int $userId, string $requestId, array $response): void {
        self::pdo()->prepare('UPDATE api_requests SET response_json = ? WHERE user_id = ? AND request_id = ?')
            ->execute([(string)json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $userId, trim($requestId)]);
    }

    /** Let go of a claimed request that failed, so the caller can fix it and send it again. */
    public static function release(int $userId, string $requestId): void {
        self::pdo()->prepare("DELETE FROM api_requests WHERE user_id = ? AND request_id = ? AND response_json = ''")
            ->execute([$userId, trim($requestId)]);
    }
}
