<?php
declare(strict_types=1);

require_once __DIR__ . '/api.php';

/**
 * The MCP server (docs/api-spec.md §5): the API, offered to a person's AI
 * agent as tools. It adds no rules of its own. Each endpoint in the registry
 * becomes one tool, named for its file (lessons/cancel_lesson.php is the
 * tool cancel_lesson), described by the registry's summary, with the
 * registry's parameters as its input schema. Calling a tool runs that
 * endpoint, as the token's user, through the same Api::run a direct HTTP
 * request goes through, so permissions, validation, the activity log and the
 * request log are the API's own; the logs say the call came by "mcp".
 *
 * It speaks MCP's "streamable HTTP" transport in its simplest form: the
 * client POSTs JSON-RPC messages to www/mcp/index.php and each answer comes
 * back as JSON in the response. Nothing is kept between requests.
 */
final class McpServer {
    public const SERVER_NAME = 'bcm-portal';
    public const SERVER_VERSION = '1.0.0';
    /** Protocol revisions this server answers; the first is offered to a client that asks for one it does not know. */
    public const PROTOCOL_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];

    /** Endpoints that move files, which a tool call cannot carry. They stay in the HTTP API. */
    public const NOT_TOOLS = ['lessons/upload_lesson_file', 'lessons/download_lesson_material'];

    /** JSON parameters whose shape is known, for clients that want exact schemas. */
    private const JSON_SHAPES = [
        'days' => ['type' => 'array', 'description' => 'One entry per weekday the location meets on.', 'items' => ['type' => 'object', 'properties' => [
            'day_of_week' => ['type' => 'integer', 'description' => '0 = Sunday ... 6 = Saturday'],
            'start_time' => ['type' => 'string', 'description' => 'HH:MM'], 'end_time' => ['type' => 'string', 'description' => 'HH:MM']],
            'required' => ['day_of_week', 'start_time', 'end_time']]],
        'students' => ['type' => 'array', 'description' => 'One entry per student on the lead to place or adjust; leave a student out to create them with defaults and no slot.', 'items' => ['type' => 'object', 'properties' => [
            'lead_student_id' => ['type' => 'integer', 'description' => 'From get_lead.'],
            'instrument_id' => ['type' => 'integer'],
            'date_of_birth' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
            'slot' => ['type' => 'object', 'description' => 'The weekly slot to book for this student.', 'properties' => [
                'teacher_user_id' => ['type' => 'integer'], 'location_id' => ['type' => 'integer'],
                'day_of_week' => ['type' => 'integer', 'description' => '0 = Sunday ... 6 = Saturday'],
                'start_time' => ['type' => 'string', 'description' => 'HH:MM'], 'duration_minutes' => ['type' => 'integer'],
                'semester_id' => ['type' => 'integer', 'description' => 'Defaults to the semester the family registered for, else the current one.']],
                'required' => ['teacher_user_id', 'location_id', 'day_of_week', 'start_time']]],
            'required' => ['lead_student_id']]],
        'mapping' => ['type' => 'object', 'description' => 'Optional: {"CSV column header": "field"} to override how columns are matched.'],
    ];

    /** 'cancel_lesson' => 'lessons/cancel_lesson' for every endpoint offered as a tool. */
    public static function toolKeys(): array {
        $out = [];
        foreach (array_keys(Api::registry()) as $key) {
            if (!in_array($key, self::NOT_TOOLS, true)) {
                $out[substr($key, strrpos($key, '/') + 1)] = $key;
            }
        }
        return $out;
    }

    /** True when calling the endpoint changes nothing: a GET, or a POST that only needs a read scope (a validation, a query). */
    public static function isReadOnly(array $entry): bool {
        return $entry['method'] === 'GET' || in_array($entry['scope'], ['read', 'sql:read', 'logs:read'], true);
    }

    /** The JSON Schema for an endpoint's parameters. */
    public static function inputSchema(array $params): array {
        $properties = [];
        $required = [];
        foreach ($params as $name => $type) {
            if ($type === 'page') {
                $properties['limit'] = ['type' => 'integer', 'description' => 'How many to return (default ' . Api::DEFAULT_LIMIT . ', maximum ' . Api::MAX_LIMIT . ').'];
                $properties['offset'] = ['type' => 'integer', 'description' => 'How many to skip, for the next page.'];
                continue;
            }
            $optional = str_ends_with($type, '?');
            $base = rtrim($type, '?');
            $properties[$name] = match (true) {
                $base === 'semester' => ['type' => 'integer', 'description' => 'A semester id. Leave out for the current semester.'],
                $base === 'int' => ['type' => 'integer'] + self::hint($name),
                $base === 'bool' => ['type' => 'boolean'],
                $base === 'date' => ['type' => 'string', 'description' => 'A date, YYYY-MM-DD.'],
                $base === 'time' => ['type' => 'string', 'description' => 'A time of day, HH:MM on the 24-hour clock.'],
                $base === 'ints' => ['type' => 'array', 'items' => ['type' => 'integer']],
                $base === 'strs' => ['type' => 'array', 'items' => ['type' => 'string']],
                $base === 'json' => self::JSON_SHAPES[$name] ?? ['type' => 'object'],
                str_starts_with($base, 'str:') => ['type' => 'string', 'enum' => explode('|', substr($base, 4))],
                default => ['type' => 'string'],
            };
            if (!$optional && $base !== 'semester') {
                $required[] = $name;
            }
        }
        $schema = ['type' => 'object', 'properties' => $properties ?: new stdClass(), 'additionalProperties' => false];
        if ($required) {
            $schema['required'] = $required;
        }
        return $schema;
    }

    /** What a number means, where its name alone does not say. */
    private static function hint(string $name): array {
        return match (true) {
            $name === 'day_of_week' => ['description' => '0 = Sunday ... 6 = Saturday'],
            str_ends_with($name, '_cents') => ['description' => 'Whole cents (1250 = $12.50).'],
            $name === 'duration_minutes' => ['description' => 'Length in minutes (30, 60, ...).'],
            default => [],
        };
    }

    /**
     * The tools a token may use: every endpoint its user and scopes allow.
     * $readOnly leaves out the ones that change anything.
     */
    public static function tools(array $user, string $tokenScopes, bool $readOnly = false): array {
        $tools = [];
        foreach (self::toolKeys() as $name => $key) {
            $entry = Api::registry()[$key];
            if (!Api::mayCall($entry, $user, $tokenScopes)) continue;
            $reads = self::isReadOnly($entry);
            if ($readOnly && !$reads) continue;
            $tools[] = [
                'name' => $name,
                'title' => ucfirst(str_replace('_', ' ', $name)),
                'description' => $entry['summary'],
                'inputSchema' => self::inputSchema($entry['params']),
                'annotations' => [
                    'readOnlyHint' => $reads,
                    'destructiveHint' => !$reads && (bool)preg_match('/^(delete_|remove_|cancel_)/', $name),
                    'idempotentHint' => $reads,
                    'openWorldHint' => str_contains($entry['scope'], 'email:send') || str_contains($entry['summary'], 'EMAIL'),   // reaches people outside the system
                ],
            ];
        }
        return $tools;
    }

    /** What the agent is told when it connects. */
    public static function instructions(): string {
        return implode("\n", [
            'These tools are the Bronx Conservatory of Music\'s portal: its semesters, locations, teachers, students and their families, the weekly schedule and the lessons on the calendar, each family\'s charges and payments, and the leads from the public forms. They read and change the live data, as the person this connection belongs to and with exactly that person\'s permissions. Everything you do is recorded under their name, marked as done through MCP.',
            '',
            '- Start with get_site_info (is this the real site or a DEV copy? does email really go out? what is the current semester?) and get_me (who am I acting as, what may I do). A read-only connection has no tools that change anything.',
            '- Wherever a tool takes semester_id, leaving it out means the current semester.',
            '- Find things before changing them: list_students and search_students (q matches a student\'s or a parent\'s name), list_teachers, list_leads. Tools take numeric ids from those results. Never guess an id.',
            '- People are not duplicated: create_student and create_teacher answer "conflict" when someone of that name exists. Look at the matches before sending allow_duplicate.',
            '- A reservation is a standing weekly slot, the plan; lessons are the dated events it generates when it is confirmed. Editing the plan reshapes future lessons only. To change one week, use the lesson tools (move_lesson, cancel_lesson, set_lesson_substitute).',
            '- To book a student: list_open_slots or check_slot, then create_reservation (pending, nothing charged), then preview_reservation_status and set_reservation_status to confirm.',
            '- MONEY. A tool whose description says MONEY posts to a family\'s ledger. Before any of them: call its preview_ tool, show the person the lines and the total, and only when they agree send the preview\'s expected_total_cents back. If the answer is "conflict", the figures changed: preview and show them again. Tools that take request_id are safe to send twice with the same request_id; never change the request_id to get past an error, or the family is charged or credited twice.',
            '- Amounts are whole cents (1250 = $12.50). A positive balance is money the family owes; negative is credit. Nothing here charges a card.',
            '- EMAIL. A tool whose description says EMAIL sends a real email to a family or a teacher (unless get_site_info says mail is redirected). Say who will be emailed and wait for a yes. Nothing else sends email: converting a lead, scheduling, substitutes and cancellations are all silent.',
            '- cancel_lesson cannot be undone, and the reason decides whether the student is owed a make-up. delete_ tools for people only hide them (restore_user undoes it); a deleted reservation loses its future lessons.',
            '- For many rows at once use the CSV imports: validate_import shows what each row would do and changes nothing; commit_import does it.',
            '- An update changes only the fields you send; a field sent as an empty string is cleared.',
            '- A failed call answers with a code and a sentence saying why (forbidden, not_found, validation_failed, conflict, scope_required). Read it and tell the person; do not retry it unchanged.',
            '- These records are about children and their families. Use what you read for the task at hand, and repeat no more of it than the task needs.',
        ]);
    }

    /**
     * Answer one JSON-RPC message. $auth is ApiTokens::findValidByToken's
     * result for the caller; $rawToken is passed on to the endpoint a tool
     * call runs. Returns the response, or null for a notification.
     */
    public static function handle(mixed $message, array $auth, string $rawToken, bool $readOnly = false): ?array {
        if (!is_array($message) || ($message['jsonrpc'] ?? '') !== '2.0' || !is_string($message['method'] ?? null)) {
            return self::error(is_array($message) ? ($message['id'] ?? null) : null, -32600, 'Not a JSON-RPC 2.0 request.');
        }
        $id = $message['id'] ?? null;
        $isNotification = !array_key_exists('id', $message);
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        $scopes = (string)$auth['token']['scopes'];

        switch ($message['method']) {
            case 'initialize':
                $asked = (string)($params['protocolVersion'] ?? '');
                return self::result($id, [
                    'protocolVersion' => in_array($asked, self::PROTOCOL_VERSIONS, true) ? $asked : self::PROTOCOL_VERSIONS[0],
                    'capabilities' => ['tools' => ['listChanged' => false]],
                    'serverInfo' => ['name' => self::SERVER_NAME, 'title' => Settings::siteTitle(), 'version' => self::SERVER_VERSION],
                    'instructions' => self::instructions(),
                ]);
            case 'ping':
                return self::result($id, new stdClass());
            case 'tools/list':
                return self::result($id, ['tools' => self::tools($auth['user'], $scopes, $readOnly)]);
            case 'tools/call':
                return self::result($id, self::callTool((string)($params['name'] ?? ''), is_array($params['arguments'] ?? null) ? $params['arguments'] : [], $rawToken, $readOnly));
            case 'resources/list':
                return self::result($id, ['resources' => []]);
            case 'resources/templates/list':
                return self::result($id, ['resourceTemplates' => []]);
            case 'prompts/list':
                return self::result($id, ['prompts' => []]);
        }
        if ($isNotification || str_starts_with($message['method'], 'notifications/')) {
            return null;   // notifications/initialized, notifications/cancelled, ...: nothing to answer
        }
        return self::error($id, -32601, 'Method not found: ' . $message['method']);
    }

    /**
     * Run the endpoint behind a tool and wrap its envelope as a tool result:
     * the data as JSON text, or the error's code and message with isError.
     * An unknown tool or a refused one is a tool error too, so the agent
     * reads the reason instead of the client reporting a protocol failure.
     */
    public static function callTool(string $name, array $arguments, string $rawToken, bool $readOnly = false): array {
        $key = self::toolKeys()[$name] ?? null;
        if ($key === null) {
            return self::toolError('not_found', 'There is no tool named "' . $name . '".');
        }
        if ($readOnly && !self::isReadOnly(Api::registry()[$key])) {
            return self::toolError('forbidden', 'This connection is read-only; "' . $name . '" changes data.');
        }
        $envelope = Api::call($key, $arguments, $rawToken, 'mcp');
        if (empty($envelope['ok'])) {
            return self::toolError((string)$envelope['error']['code'], (string)$envelope['error']['message']);
        }
        return ['content' => [['type' => 'text', 'text' => (string)json_encode($envelope['data'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]], 'isError' => false];
    }

    private static function toolError(string $code, string $message): array {
        return ['content' => [['type' => 'text', 'text' => $code . ': ' . $message]], 'isError' => true];
    }

    public static function result(mixed $id, mixed $result): array {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    public static function error(mixed $id, int $code, string $message): array {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
