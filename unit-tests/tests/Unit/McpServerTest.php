<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../www/api/_lib/McpServer.php';

/**
 * The MCP server (docs/api-spec.md §5): the API's endpoints offered to a
 * person's AI agent as tools, with no rules of its own.
 */
final class McpServerTest extends TestCase
{
    private UserContext $admin;
    private string $log;

    protected function setUp(): void
    {
        test_reset_all();
        $this->admin = fx_admin_ctx();
        $this->log = sys_get_temp_dir() . '/bcm_api_test_' . bin2hex(random_bytes(4)) . '.log';
        ApiLog::setFileForTesting($this->log);
    }

    protected function tearDown(): void
    {
        ApiLog::setFileForTesting(null);
        @unlink($this->log);
        // Locations are reference rows test_reset_all() keeps; take back the ones made here.
        pdo()->exec("DELETE FROM locations WHERE name IN ('Annex', 'By hand', 'By API', 'By agent', 'By hand again')");
    }

    /** @return array{0: array, 1: string} what the entry point hands McpServer::handle: the token's row and user, and the raw token */
    private function connect(array|string $scopes = '*'): array
    {
        $raw = ApiTokens::create($this->admin, 'test', 'header', $scopes)['token'];
        return [ApiTokens::findValidByToken($raw), $raw];
    }

    private function rpc(array $auth, string $raw, string $method, array $params = [], bool $readOnly = false): ?array
    {
        return McpServer::handle(['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => $params], $auth, $raw, $readOnly);
    }

    public function testEveryEndpointButTheFileOnesIsOneToolNamedForItsFile(): void
    {
        $keys = McpServer::toolKeys();
        $this->assertCount(count(Api::registry()) - count(McpServer::NOT_TOOLS), $keys);
        $this->assertSame('lessons/cancel_lesson', $keys['cancel_lesson']);
        $this->assertArrayNotHasKey('upload_lesson_file', $keys);
        $this->assertArrayNotHasKey('download_lesson_material', $keys);
        foreach (McpServer::NOT_TOOLS as $key) {
            $this->assertArrayHasKey($key, Api::registry(), 'a file endpoint left out of the tools must still exist');
        }
        foreach (array_keys($keys) as $name) {
            $this->assertMatchesRegularExpression('/^[a-z0-9_]{1,64}$/', $name);
        }
    }

    public function testAToolsSchemaIsItsEndpointsParameters(): void
    {
        $schema = McpServer::inputSchema(Api::registry()['lessons/cancel_lesson']['params']);
        $this->assertSame(['id', 'reason'], $schema['required']);
        $this->assertSame(['type' => 'string', 'enum' => ['teacher', 'rebook_planned', 'parent_24h', 'parent_late']], $schema['properties']['reason']);
        $this->assertSame(['type' => 'boolean'], $schema['properties']['rebookable']);
        $this->assertFalse($schema['additionalProperties']);

        $schema = McpServer::inputSchema(Api::registry()['reservations/create_reservation']['params']);
        $this->assertNotContains('semester_id', $schema['required'], 'an omitted semester is the current one');
        $this->assertSame('integer', $schema['properties']['semester_id']['type']);
        $this->assertStringContainsString('Sunday', $schema['properties']['day_of_week']['description']);
        $this->assertStringContainsString('HH:MM', $schema['properties']['start_time']['description']);

        $paged = McpServer::inputSchema(Api::registry()['students/list_students']['params']);
        $this->assertArrayHasKey('limit', $paged['properties']);
        $this->assertArrayNotHasKey('page', $paged['properties']);
        $this->assertStringContainsString('cents', McpServer::inputSchema(Api::registry()['billing/record_payment']['params'])['properties']['amount_cents']['description']);
        $this->assertSame('array', McpServer::inputSchema(Api::registry()['leads/convert_lead']['params'])['properties']['students']['type']);
        // An endpoint with no parameters still gets an object schema.
        $this->assertSame('{"type":"object","properties":{},"additionalProperties":false}', json_encode(McpServer::inputSchema([])));
    }

    public function testTheToolListIsWhatTheTokenMayDo(): void
    {
        $user = UserManagement::findById($this->admin->id);
        $all = array_column(McpServer::tools($user, '*'), null, 'name');
        // An admin who is not a developer gets everything but the logs.
        $this->assertArrayHasKey('record_payment', $all);
        $this->assertArrayHasKey('run_query', $all);
        $this->assertArrayNotHasKey('list_activity', $all);

        $read = array_column(McpServer::tools($user, 'read'), null, 'name');
        $this->assertArrayHasKey('list_students', $read);
        $this->assertArrayHasKey('validate_import', $read, 'checking a CSV changes nothing');
        $this->assertArrayNotHasKey('record_payment', $read);
        $this->assertArrayNotHasKey('run_query', $read, 'SQL is its own choice');
        foreach ($read as $tool) {
            $this->assertTrue($tool['annotations']['readOnlyHint'], $tool['name']);
        }

        // ?mode=read: a full-access token offered only the tools that change nothing.
        $readMode = array_column(McpServer::tools($user, '*', true), 'name');
        $this->assertContains('run_query', $readMode);
        $this->assertNotContains('cancel_lesson', $readMode);

        // What a client needs to know before it lets a tool run.
        $this->assertTrue($all['cancel_lesson']['annotations']['destructiveHint']);
        $this->assertTrue($all['delete_reservation']['annotations']['destructiveHint']);
        $this->assertFalse($all['record_payment']['annotations']['destructiveHint']);
        $this->assertTrue($all['send_account_invite']['annotations']['openWorldHint'], 'it emails a person');
        $this->assertTrue($all['create_user']['annotations']['openWorldHint'], 'it can send the set-your-password email');
        $this->assertFalse($all['cancel_lesson']['annotations']['openWorldHint'], 'cancelling emails nobody');

        // Someone who is not an admin would be offered no admin tools.
        $parent = UserManagement::findById(fx_user('Pat', 'Parent'));
        $family = array_column(McpServer::tools($parent, '*'), 'name');
        $this->assertContains('get_lesson', $family);
        $this->assertNotContains('list_students', $family);
        $this->assertNotContains('record_payment', $family);
    }

    public function testInitializeDescribesTheServerAndHowToWorkHere(): void
    {
        [$auth, $raw] = $this->connect();
        $result = $this->rpc($auth, $raw, 'initialize', ['protocolVersion' => '2025-03-26'])['result'];
        $this->assertSame('2025-03-26', $result['protocolVersion']);
        $this->assertSame('bcm-portal', $result['serverInfo']['name']);
        $this->assertArrayHasKey('tools', $result['capabilities']);
        foreach (['get_site_info', 'MONEY', 'expected_total_cents', 'request_id', 'EMAIL', 'children'] as $word) {
            $this->assertStringContainsString($word, $result['instructions']);
        }
        $this->assertSame(McpServer::PROTOCOL_VERSIONS[0], $this->rpc($auth, $raw, 'initialize', ['protocolVersion' => '1999-01-01'])['result']['protocolVersion']);

        $this->assertNull(McpServer::handle(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $auth, $raw), 'a notification gets no answer');
        $this->assertSame(-32601, $this->rpc($auth, $raw, 'no/such/method')['error']['code']);
        $this->assertSame(-32600, McpServer::handle('nonsense', $auth, $raw)['error']['code']);
        $this->assertSame([], $this->rpc($auth, $raw, 'resources/list')['result']['resources']);
    }

    public function testAToolCallRunsTheEndpointAsTheTokensUser(): void
    {
        [$auth, $raw] = $this->connect();
        $result = $this->rpc($auth, $raw, 'tools/call', ['name' => 'create_location', 'arguments' => ['name' => 'Annex', 'address' => '1 Elm St']])['result'];
        $this->assertFalse($result['isError']);
        $data = json_decode($result['content'][0]['text'], true);
        $this->assertSame('Annex', $data['location']['name']);
        $this->assertNotNull(LocationManagement::find($data['location']['id']));

        // The management layer's refusals come back as tool errors the agent can read.
        $missing = $this->rpc($auth, $raw, 'tools/call', ['name' => 'cancel_lesson', 'arguments' => ['id' => 424242, 'reason' => 'teacher']])['result'];
        $this->assertTrue($missing['isError']);
        $this->assertSame('not_found: Lesson not found.', $missing['content'][0]['text']);
        $bad = $this->rpc($auth, $raw, 'tools/call', ['name' => 'create_location', 'arguments' => []])['result'];
        $this->assertStringStartsWith('bad_request: Missing required parameter: name', $bad['content'][0]['text']);
        $this->assertStringStartsWith('not_found:', $this->rpc($auth, $raw, 'tools/call', ['name' => 'no_such_tool'])['result']['content'][0]['text']);
        $this->assertStringStartsWith('not_found:', $this->rpc($auth, $raw, 'tools/call', ['name' => 'upload_lesson_file', 'arguments' => ['lesson_id' => 1]])['result']['content'][0]['text'],
            'the file endpoints are not tools');
    }

    public function testAReadOnlyConnectionAndAReadOnlyTokenBothRefuseWrites(): void
    {
        [$auth, $raw] = $this->connect();
        $refused = $this->rpc($auth, $raw, 'tools/call', ['name' => 'create_location', 'arguments' => ['name' => 'Annex']], true)['result'];
        $this->assertTrue($refused['isError']);
        $this->assertStringContainsString('read-only', $refused['content'][0]['text']);

        [$readAuth, $readRaw] = $this->connect('read');
        $refused = $this->rpc($readAuth, $readRaw, 'tools/call', ['name' => 'create_location', 'arguments' => ['name' => 'Annex']])['result'];
        $this->assertStringStartsWith('scope_required:', $refused['content'][0]['text']);
        $this->assertSame(0, (int)pdo()->query("SELECT COUNT(*) FROM locations WHERE name = 'Annex'")->fetchColumn());

        // A revoked token stops mid-conversation.
        ApiTokens::revoke($this->admin, (int)$auth['token']['id']);
        $after = $this->rpc($auth, $raw, 'tools/call', ['name' => 'list_locations'])['result'];
        $this->assertStringStartsWith('not_authenticated:', $after['content'][0]['text']);
    }
}
