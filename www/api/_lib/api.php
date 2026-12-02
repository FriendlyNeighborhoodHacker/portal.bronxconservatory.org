<?php
declare(strict_types=1);

/**
 * The API's front door (docs/api-spec.md). Every endpoint file under
 * www/api/ is its own entry point and does exactly this:
 *
 *     require_once __DIR__ . '/../_lib/api.php';
 *     Api::run(__FILE__, function (UserContext $ctx, array $p): array {
 *         return ['lesson' => ApiSerialize::lesson(ApiViews::need(LessonManagement::getLesson($p['id']), 'Lesson'))];
 *     });
 *
 * Api::run looks the endpoint up in the registry (registry.php: its HTTP
 * method, scope, who may call it, and its parameters), authenticates the
 * token, reads and checks the parameters into $p, runs the handler, and
 * answers with the envelope: always HTTP 200, {ok:true,data} or
 * {ok:false,error:{code,message}}.
 *
 * The rules themselves (who may write what, what is valid) live in the
 * management classes in www/lib/, exactly as for the web pages. A token acts
 * as the person it belongs to, with that person's permissions.
 */

if (!defined('BCM_API_REQUEST')) {
    define('BCM_API_REQUEST', true);   // config.php: no session, no cookie
}
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../settings.php';
require_once __DIR__ . '/../../mailer.php';
foreach ([
    'Application', 'ActivityLog', 'EmailLog', 'ApiTokens', 'ApiRequests', 'ApiLog', 'KeywordSearch', 'CsvImport', 'ImportFlows',
    'UserManagement', 'StudentTeacherManagement', 'InstrumentCatalog', 'LocationManagement', 'SemesterManagement',
    'ScheduleConflicts', 'ReservationManagement', 'HoldBlockManagement', 'ScheduleGridData', 'Billing', 'LessonManagement',
    'NotesManagement', 'ResourceManagement', 'AnnouncementManagement', 'EmailTemplateManagement', 'LeadManagement',
    'InquiryManagement', 'SqlReadOnly', 'Files',
] as $__class) {
    require_once __DIR__ . '/../../lib/' . $__class . '.php';
}
unset($__class);
require_once __DIR__ . '/ApiSerialize.php';
require_once __DIR__ . '/ApiViews.php';

/** An API-level refusal with its machine code (spec §1). */
final class ApiException extends RuntimeException {
    public function __construct(public readonly string $errorCode, string $message) {
        parent::__construct($message);
    }
}

/** Carries the envelope out of Api::run when a test or Api::call asked for it instead of an HTTP response. */
final class ApiCaptured extends Exception {
    public function __construct(public readonly array $envelope) {
        parent::__construct('captured');
    }
}

/** What a handler returns to send a file instead of the envelope (a lesson material download). */
final class ApiFile {
    public function __construct(public readonly string $data, public readonly string $contentType, public readonly string $filename) {}
}

final class Api {
    public const DEFAULT_LIMIT = 50;
    public const MAX_LIMIT = 500;
    public const VERSION = 1;

    /** When true, the envelope is thrown as ApiCaptured instead of printed (Api::call, tests). */
    private static bool $capture = false;
    /** 'mcp' while the MCP server is running an endpoint for a tool call; otherwise a request is 'api'. */
    private static ?string $via = null;
    private static ?array $registry = null;
    private static ?array $currentToken = null;
    private static ?array $currentUser = null;
    private static ?array $bag = null;

    /** Every endpoint: 'area/file' => ['method','scope','access','summary','params' => [name => type]]. */
    public static function registry(): array {
        if (self::$registry === null) {
            $out = [];
            foreach (require __DIR__ . '/registry.php' as $key => [$method, $scope, $access, $summary, $params]) {
                $out[$key] = ['method' => $method, 'scope' => $scope, 'access' => $access, 'summary' => $summary, 'params' => $params];
            }
            self::$registry = $out;
        }
        return self::$registry;
    }

    /** 'lessons/get_lesson' for .../www/api/lessons/get_lesson.php. */
    public static function keyForFile(string $file): string {
        $root = dirname(__DIR__);
        $relative = ltrim(substr(realpath($file) ?: $file, strlen(realpath($root) ?: $root)), '/');
        return preg_replace('/\.php$/', '', $relative) ?? $relative;
    }

    /** The token row the request presented (name, kind, scopes, expires_at). */
    public static function currentToken(): ?array {
        return self::$currentToken;
    }

    /** The users row of the caller. */
    public static function currentUser(): ?array {
        return self::$currentUser;
    }

    /**
     * A scope an endpoint needs only some of the time (sending the invite
     * when creating a user, posting charges when converting a paid lead):
     * refuse unless the token holds it.
     */
    public static function requireScope(string $scope, string $why): void {
        $scopes = (string)(self::$currentToken['scopes'] ?? '');
        if (!ApiTokens::scopesAllow($scopes, $scope)) {
            throw new ApiException('scope_required', $why . " This token does not have the \"{$scope}\" scope.");
        }
    }

    /** Is the caller an admin who is also a developer (the logs)? */
    public static function callerIsDeveloper(): bool {
        $user = self::$currentUser;
        return $user !== null && !empty($user['is_admin']) && !empty($user['is_developer']);
    }

    /**
     * May this user, with this token's scopes, call this registry entry at
     * all? The finer rules (this lesson's teacher, this student's parent)
     * are the management classes'.
     */
    public static function mayCall(array $entry, array $user, string $tokenScopes): bool {
        if ($entry['access'] === 'admin' && empty($user['is_admin'])) {
            return false;
        }
        if ($entry['access'] === 'developer' && (empty($user['is_admin']) || empty($user['is_developer']))) {
            return false;
        }
        return ApiTokens::scopesAllow($tokenScopes, $entry['scope']);
    }

    public static function run(string $file, callable $handler): void {
        ApiLog::begin();
        if (self::$via !== null) {
            ApiLog::note('via', self::$via);   // a tool call through the MCP server
        }
        self::$currentToken = self::$currentUser = null;
        ActivityLog::$via = self::$via ?? 'api';
        ActivityLog::$apiTokenId = null;
        $claimedRequestId = null;
        $ctx = null;
        try {
            $key = self::keyForFile($file);
            $entry = self::registry()[$key] ?? null;
            if ($entry === null) {
                throw new ApiException('not_found', "No such endpoint: {$key}.");
            }
            if (strcasecmp((string)($_SERVER['REQUEST_METHOD'] ?? ''), $entry['method']) !== 0) {
                throw new ApiException('bad_request', 'This endpoint requires a ' . $entry['method'] . ' request.');
            }
            Application::init();
            $ctx = self::authenticate($entry['scope']);
            if ($entry['access'] === 'admin' && !$ctx->admin) {
                throw new ForbiddenException('Admins only');
            }
            if ($entry['access'] === 'developer' && !self::callerIsDeveloper()) {
                throw new ForbiddenException('Developers only');
            }
            $params = self::readParams($entry['params']);

            // A write that posts money is safe to send twice (spec §3.2): the
            // same request_id gets the first answer back and posts nothing.
            if (isset($entry['params']['request_id'])) {
                $replay = ApiRequests::claim($ctx->id, (string)$params['request_id'], $key, $params);
                if ($replay !== null) {
                    self::respond(['ok' => true, 'data' => $replay + ['replayed' => true]], 'ok');
                }
                $claimedRequestId = (string)$params['request_id'];
            }

            $data = $handler($ctx, $params);
            if ($data instanceof ApiFile) {
                self::respondWithFile($data);
            }
            if ($claimedRequestId !== null) {
                ApiRequests::complete($ctx->id, $claimedRequestId, $data);
                $claimedRequestId = null;
                $data += ['replayed' => false];
            }
            self::respond(['ok' => true, 'data' => $data], 'ok');
        } catch (ApiCaptured $e) {
            throw $e;
        } catch (\Throwable $e) {
            if ($claimedRequestId !== null && $ctx !== null) {
                try {
                    ApiRequests::release($ctx->id, $claimedRequestId);
                } catch (\Throwable $ignored) {
                    // The claim stays; the next attempt is told it has not finished.
                }
            }
            [$code, $message, $logMessage] = self::errorFor($e);
            self::respond(['ok' => false, 'error' => ['code' => $code, 'message' => $message]], $code, $logMessage);
        }
    }

    /**
     * The code and message an exception becomes (spec §1, §2.6), and the
     * message for the request log. A database or PHP error answers with a
     * plain sentence; what actually happened goes to the log only.
     */
    public static function errorFor(\Throwable $e): array {
        return match (true) {
            $e instanceof ApiException => [$e->errorCode, $e->getMessage(), $e->getMessage()],
            $e instanceof ForbiddenException => ['forbidden', $e->getMessage(), $e->getMessage()],
            $e instanceof NotFoundException => ['not_found', $e->getMessage(), $e->getMessage()],
            $e instanceof ConflictException => ['conflict', $e->getMessage(), $e->getMessage()],
            $e instanceof \PDOException, $e instanceof \Error
                => ['server_error', 'Something went wrong on the server. Nothing may have been saved; look before trying again.',
                    get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine()],
            default => ['validation_failed', $e->getMessage(), $e->getMessage()],
        };
    }

    private static function finish(string $logStatus, string $logMessage): void {
        ApiLog::write($logStatus, $logMessage);
        ActivityLog::$via = null;
        ActivityLog::$apiTokenId = null;
    }

    private static function respond(array $envelope, string $logStatus, string $logMessage = ''): never {
        self::finish($logStatus, $logMessage);
        if (self::$capture) {
            throw new ApiCaptured($envelope);
        }
        if (!headers_sent()) {
            http_response_code(200);
            header('Content-Type: application/json');
            header('Cache-Control: no-store');
        }
        echo json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    private static function respondWithFile(ApiFile $file): never {
        self::finish('ok', '');
        if (self::$capture) {
            throw new ApiCaptured(['ok' => false, 'error' => ['code' => 'bad_request', 'message' => 'This endpoint returns a file; call it over HTTP.']]);
        }
        if (!headers_sent()) {
            http_response_code(200);
            header('Content-Type: ' . ($file->contentType !== '' ? $file->contentType : 'application/octet-stream'));
            header('Content-Length: ' . strlen($file->data));
            header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', $file->filename) . '"');
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
        }
        echo $file->data;
        exit;
    }

    // ── Authentication (spec §2) ───────────────────────────────────────────

    public static function bearerToken(): string {
        $header = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if ($header === '' && function_exists('getallheaders')) {
            foreach (getallheaders() ?: [] as $name => $value) {
                if (strcasecmp((string)$name, 'Authorization') === 0) {
                    $header = (string)$value;
                }
            }
        }
        return preg_match('/^Bearer\s+(\S+)\s*$/i', $header, $m) ? $m[1] : '';
    }

    /**
     * The caller, from the Bearer token. A token can do what its user can do
     * on the site; a token that lists scopes must also hold this endpoint's.
     * The API takes a token in the Authorization header only, never in the
     * URL (the MCP server alone accepts a connector token there).
     */
    private static function authenticate(string $scope): UserContext {
        $raw = self::bearerToken();
        if ($raw === '') {
            throw new ApiException('not_authenticated', 'Send the API token as "Authorization: Bearer <token>".');
        }
        $found = ApiTokens::findValidByToken($raw);
        if ($found === null) {
            throw new ApiException('not_authenticated', 'That token is unknown, expired or revoked.');
        }
        self::$currentToken = $found['token'];
        self::$currentUser = $found['user'];
        ApiLog::setActor((int)$found['user']['id'], (int)$found['token']['id']);
        if (!ApiTokens::scopesAllow((string)$found['token']['scopes'], $scope)) {
            throw new ApiException('scope_required', "This token does not have the \"{$scope}\" scope. It was made as: "
                . ApiTokens::describeScopes((string)$found['token']['scopes']) . '. Its owner can make a token with more access on their profile (API Access).');
        }
        ApiTokens::touch((int)$found['token']['id']);
        ActivityLog::$apiTokenId = (int)$found['token']['id'];
        $ctx = new UserContext((int)$found['user']['id'], !empty($found['user']['is_admin']));
        UserContext::set($ctx);
        return $ctx;
    }

    // ── Parameters (spec §1) ───────────────────────────────────────────────

    /** Query string, form body and JSON body merged; explicit query/form values win. */
    private static function bag(): array {
        if (self::$bag === null) {
            $bag = array_merge($_GET, $_POST);
            if (stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== false) {
                $decoded = json_decode((string)file_get_contents('php://input'), true);
                if (is_array($decoded)) {
                    $bag += $decoded;
                }
            }
            self::$bag = $bag;
        }
        return self::$bag;
    }

    /**
     * Read the endpoint's declared parameters. Types: int, str, bool, date
     * (YYYY-MM-DD), time (HH:MM, 24-hour), ints (a JSON array of integers, or
     * 1,2,3), strs (a JSON array of strings), json (a JSON array or object),
     * "str:a|b|c" (one of); a trailing ? makes it optional. "semester" is an
     * optional semester id that defaults to the current semester. "page" adds
     * limit and offset. An optional parameter that was not sent is absent
     * from the result, so an update changes only what was sent; one sent
     * empty is '' (str) or null (int, bool, date, time): "clear this".
     */
    public static function readParams(array $spec, ?array $bag = null): array {
        $bag ??= self::bag();
        $out = [];
        foreach ($spec as $name => $type) {
            if ($type === 'page') {
                $limit = self::toInt($bag['limit'] ?? self::DEFAULT_LIMIT, 'limit') ?? self::DEFAULT_LIMIT;
                $offset = self::toInt($bag['offset'] ?? 0, 'offset') ?? 0;
                if ($limit < 0 || $offset < 0) {
                    throw new ApiException('bad_request', 'limit and offset must not be negative.');
                }
                $out['limit'] = max(1, min(self::MAX_LIMIT, $limit));
                $out['offset'] = $offset;
                continue;
            }
            $optional = str_ends_with($type, '?');
            $base = rtrim($type, '?');
            $sent = array_key_exists($name, $bag);
            $value = $sent ? $bag[$name] : null;
            $blank = !$sent || $value === null || (is_string($value) && trim($value) === '');
            if ($base === 'semester') {
                $out[$name] = self::semesterId($blank ? null : self::toInt($value, $name));
                continue;
            }
            if ($blank && !$optional) {
                throw new ApiException('bad_request', "Missing required parameter: {$name}.");
            }
            if (!$sent) {
                continue;
            }
            $out[$name] = match (true) {
                $base === 'int' => $blank ? null : self::toInt($value, $name),
                $base === 'bool' => $blank ? null : self::toBool($value, $name),
                $base === 'date' => $blank ? null : self::toDate($value, $name),
                $base === 'time' => $blank ? null : self::toTime($value, $name),
                $base === 'ints' => self::toIntList($value, $name),
                $base === 'strs' => self::toStringList($value, $name),
                $base === 'json' => self::toJson($value, $name),
                str_starts_with($base, 'str:') => self::toChoice($value, explode('|', substr($base, 4)), $name, $blank),
                default => is_scalar($value) ? trim((string)$value) : throw new ApiException('bad_request', "Parameter {$name} must be text."),
            };
        }
        return $out;
    }

    /** The semester an omitted semester_id means: the one the site treats as current. */
    private static function semesterId(?int $id): int {
        if ($id !== null) {
            if (!SemesterManagement::find($id)) {
                throw new NotFoundException('Semester not found.');
            }
            return $id;
        }
        $semester = SemesterManagement::resolveDefaultSemester();
        if (!$semester) {
            throw new NotFoundException('No semester has been set up yet.');
        }
        return (int)$semester['id'];
    }

    private static function toInt(mixed $value, string $name): ?int {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\s*-?\d+\s*$/', $value)) {
            return (int)trim($value);
        }
        throw new ApiException('bad_request', "Parameter {$name} must be a whole number.");
    }

    private static function toBool(mixed $value, string $name): bool {
        if (is_bool($value)) {
            return $value;
        }
        $text = strtolower(trim((string)(is_scalar($value) ? $value : '')));
        if (in_array($text, ['1', 'true', 'yes', 'on'], true)) return true;
        if (in_array($text, ['0', 'false', 'no', 'off', ''], true)) return false;
        throw new ApiException('bad_request', "Parameter {$name} must be 1 or 0.");
    }

    private static function toDate(mixed $value, string $name): string {
        $text = trim((string)(is_scalar($value) ? $value : ''));
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $text);
        if (!$d || $d->format('Y-m-d') !== $text) {
            throw new ApiException('bad_request', "Parameter {$name} must be a date, YYYY-MM-DD.");
        }
        return $text;
    }

    private static function toTime(mixed $value, string $name): string {
        $text = trim((string)(is_scalar($value) ? $value : ''));
        if (!preg_match('/^(\d{1,2}):(\d{2})(:\d{2})?$/', $text, $m) || (int)$m[1] > 23 || (int)$m[2] > 59) {
            throw new ApiException('bad_request', "Parameter {$name} must be a time of day, HH:MM on the 24-hour clock (14:30).");
        }
        return sprintf('%02d:%02d', (int)$m[1], (int)$m[2]);
    }

    private static function toIntList(mixed $value, string $name): array {
        if (is_string($value)) {
            $text = trim($value);
            $value = $text === '' ? [] : (str_starts_with($text, '[') ? json_decode($text, true) : explode(',', $text));
        }
        if (!is_array($value)) {
            throw new ApiException('bad_request', "Parameter {$name} must be a JSON array of numbers, like [1,2,3].");
        }
        return array_values(array_map(fn($v) => self::toInt(is_string($v) ? trim($v) : $v, $name) ?? 0, $value));
    }

    private static function toStringList(mixed $value, string $name): array {
        if (is_string($value)) {
            $text = trim($value);
            $value = $text === '' ? [] : (str_starts_with($text, '[') ? json_decode($text, true) : [$text]);
        }
        if (!is_array($value)) {
            throw new ApiException('bad_request', "Parameter {$name} must be a JSON array of text, like [\"Piano\",\"Violin\"].");
        }
        return array_values(array_map(function ($v) use ($name) {
            if (!is_scalar($v)) {
                throw new ApiException('bad_request', "Parameter {$name} must be a JSON array of text.");
            }
            return trim((string)$v);
        }, $value));
    }

    private static function toJson(mixed $value, string $name): array {
        if (is_string($value)) {
            $value = trim($value) === '' ? [] : json_decode($value, true);
        }
        if (!is_array($value)) {
            throw new ApiException('bad_request', "Parameter {$name} must be JSON (an array or an object).");
        }
        return $value;
    }

    private static function toChoice(mixed $value, array $choices, string $name, bool $blank): string {
        $text = $blank ? '' : trim((string)(is_scalar($value) ? $value : ''));
        if ($text !== '' && !in_array($text, $choices, true)) {
            throw new ApiException('bad_request', "Parameter {$name} must be one of: " . implode(', ', $choices) . '.');
        }
        return $text;
    }

    /** Just the parameters that were sent, from a list of names: what an update should change. */
    public static function only(array $params, array $names): array {
        return array_intersect_key($params, array_flip($names));
    }

    // ── In-process calls ───────────────────────────────────────────────────

    /**
     * Run an endpoint without an HTTP request of its own and return its
     * envelope. $token is the raw API token; the endpoint authenticates and
     * checks it exactly as it would over HTTP. The MCP server (McpServer)
     * runs every tool call this way, passing $via = 'mcp' so the request log
     * and the activity log say so.
     */
    public static function call(string $key, array $params = [], string $token = '', ?string $via = null): array {
        $entry = self::registry()[$key] ?? null;
        $saved = [$_GET, $_POST, $_SERVER, self::$capture, self::$via];
        $_GET = $_POST = [];
        if (($entry['method'] ?? 'GET') === 'POST') {
            $_POST = $params;
        } else {
            $_GET = $params;
        }
        $_SERVER['REQUEST_METHOD'] = $entry['method'] ?? 'GET';
        $_SERVER['REQUEST_URI'] = '/api/' . $key . '.php';
        $_SERVER['HTTP_AUTHORIZATION'] = $token === '' ? '' : 'Bearer ' . $token;
        unset($_SERVER['CONTENT_TYPE'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
        self::$bag = null;
        self::$capture = true;
        self::$via = $via;
        try {
            if ($entry === null) {
                return ['ok' => false, 'error' => ['code' => 'not_found', 'message' => "No such endpoint: {$key}."]];
            }
            (static function (string $__file): void { include $__file; })(dirname(__DIR__) . '/' . $key . '.php');
            return ['ok' => false, 'error' => ['code' => 'server_error', 'message' => 'The endpoint returned without answering.']];
        } catch (ApiCaptured $captured) {
            return $captured->envelope;
        } finally {
            [$_GET, $_POST, $_SERVER, self::$capture, self::$via] = $saved;
            self::$bag = null;
        }
    }
}
