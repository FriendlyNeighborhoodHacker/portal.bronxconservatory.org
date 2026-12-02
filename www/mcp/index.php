<?php
declare(strict_types=1);
// The MCP endpoint: POST JSON-RPC here (docs/api-spec.md §5). Every tool is an API endpoint;
// McpServer explains how. The caller is a person, by one of their API tokens (Profile > API Access):
//   Authorization: Bearer <token>
// or, only where MCP_ALLOW_URL_TOKEN is true in config.local.php, and only with a token made as
// a "connector token" (which always expires):  /mcp/index.php?token=<token>
// for a client that can be given nothing but a URL. A token in a URL is written to the web
// server's access log, so this is a stopgap; see the spec.
// ?mode=read offers only the tools that change nothing.
require_once __DIR__ . '/../api/_lib/McpServer.php';

$respond = function (int $status, ?array $body, array $headers = []): never {
    http_response_code($status);
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    foreach ($headers as $header) header($header);
    if ($body !== null) {
        header('Content-Type: application/json');
        echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
};

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method !== 'POST') {
    // No server-initiated stream is offered, which the transport says to answer with 405.
    $respond(405, McpServer::error(null, -32000, 'POST JSON-RPC messages to this address.'), ['Allow: POST']);
}

Application::init();
$token = Api::bearerToken();
$inUrl = false;
if ($token === '' && defined('MCP_ALLOW_URL_TOKEN') && MCP_ALLOW_URL_TOKEN === true) {
    $token = trim((string)($_GET['token'] ?? ''));
    $inUrl = $token !== '';
}
$auth = $token !== '' ? ApiTokens::findValidByToken($token, $inUrl) : null;
if ($auth === null) {
    ApiLog::begin();
    ApiLog::note('via', 'mcp');
    ApiLog::write('not_authenticated', $token === '' ? 'no token' : ($inUrl ? 'unknown, expired or revoked token, or not a connector token' : 'unknown, expired or revoked token'));
    $respond(401, McpServer::error(null, -32001, 'Send one of your API tokens as "Authorization: Bearer <token>".'), ['WWW-Authenticate: Bearer realm="BCM Portal API"']);
}
ApiTokens::touch((int)$auth['token']['id']);

$payload = json_decode((string)file_get_contents('php://input'), true);
if ($payload === null) {
    $respond(400, McpServer::error(null, -32700, 'The request body is not JSON.'));
}
$readOnly = ($_GET['mode'] ?? '') === 'read';
$batch = is_array($payload) && array_is_list($payload);
$responses = [];
foreach ($batch ? $payload : [$payload] as $message) {
    $rpcMethod = is_array($message) ? (string)($message['method'] ?? '') : '';
    if ($rpcMethod !== 'tools/call') {
        // A tool call writes its own request-log line, as the endpoint it runs; log the rest here.
        ApiLog::begin();
        ApiLog::setActor((int)$auth['user']['id'], (int)$auth['token']['id']);
        ApiLog::note('via', 'mcp');
        ApiLog::note('rpc', $rpcMethod);
    }
    try {
        $response = McpServer::handle($message, $auth, $token, $readOnly);
    } catch (\Throwable $e) {
        $response = McpServer::error(is_array($message) ? ($message['id'] ?? null) : null, -32603, 'Something went wrong on the server.');
    }
    if ($rpcMethod !== 'tools/call') {
        ApiLog::write(isset($response['error']) ? 'rpc_error' : 'ok', (string)($response['error']['message'] ?? ''));
    }
    if ($response !== null) {
        $responses[] = $response;
    }
}
if (!$responses) {
    $respond(202, null);   // only notifications: accepted, nothing to say
}
$respond(200, $batch ? $responses : $responses[0]);
