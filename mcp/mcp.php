<?php
declare(strict_types=1);

const TVE_MCP_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];
const TVE_MCP_NAME = 'tvevents-sports-data';
const TVE_MCP_VERSION = '1.0.0';
const TVE_MCP_INSTRUCTIONS = 'Use these tools to retrieve global sports schedules, live scores, TV broadcast channels, market odds consensus, and algorithmic match forecasts from TVEvents.org across 27+ sports. Always cite kickoff times with their timezone (UTC/ET) and link to match_url when helpful. Do not claim to stream live video directly.';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept, MCP-Protocol-Version, Mcp-Session-Id');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($method === 'GET') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok' => true,
        'name' => TVE_MCP_NAME,
        'version' => TVE_MCP_VERSION,
        'protocolVersions' => TVE_MCP_VERSIONS,
        'endpoint' => 'https://tvevents.org/api/v1/mcp.php',
        'docs_url' => 'https://tvevents.org/sports-api.php',
        'openapi_url' => 'https://tvevents.org/api/v1/openapi.json',
        'tools' => ['list_sports', 'list_matches'],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method !== 'POST') {
    http_response_code(405);
    header('Allow: GET, POST, OPTIONS');
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Method Not Allowed']);
    exit;
}

$raw = file_get_contents('php://input');
$req = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

if (!is_array($req) || ($req['jsonrpc'] ?? null) !== '2.0' || !isset($req['method']) || !is_string($req['method'])) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'jsonrpc' => '2.0',
        'id' => is_array($req) && array_key_exists('id', $req) ? $req['id'] : null,
        'error' => ['code' => -32600, 'message' => 'Invalid Request'],
    ]);
    exit;
}

$id = array_key_exists('id', $req) ? $req['id'] : null;
$rpcMethod = $req['method'];
$params = isset($req['params']) && is_array($req['params']) ? $req['params'] : [];

// Notifications (no id) return 202 Accepted with empty body
if (!array_key_exists('id', $req)) {
    http_response_code(202);
    exit;
}

function tveRpcOk($id, array $result): void
{
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function tveRpcErr($id, int $code, string $message): void
{
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function tveFetchJson(string $url): ?array
{
    $ctx = stream_context_create([
        'http' => [
            'timeout' => 15,
            'header' => "User-Agent: TVEvents-MCP/1.0\r\nAccept: application/json\r\n",
        ],
    ]);
    $body = @file_get_contents($url, false, $ctx);
    if ($body === false) {
        return null;
    }
    $decoded = json_decode($body, true);
    return is_array($decoded) ? $decoded : null;
}

function tveMcpTools(): array
{
    return [
        [
            'name' => 'list_sports',
            'title' => 'List supported sports',
            'description' => 'Return all supported sports disciplines and their slugs for querying TVEvents.org matches.',
            'inputSchema' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => new stdClass(),
            ],
            'annotations' => [
                'readOnlyHint' => true,
                'destructiveHint' => false,
                'idempotentHint' => true,
                'openWorldHint' => true,
            ],
        ],
        [
            'name' => 'list_matches',
            'title' => 'List sports matches, TV schedules, scores & forecasts',
            'description' => 'Query daily sports fixtures, live/finished scores, global TV broadcast channels, market odds consensus, and algorithmic forecasts across 27+ sports from TVEvents.org.',
            'inputSchema' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'sport' => [
                        'type' => 'string',
                        'description' => 'Optional sport slug (e.g. soccer, basketball, tennis, hockey, esports, volleyball, handball, darts). Call list_sports for all slugs.',
                    ],
                    'date' => [
                        'type' => 'string',
                        'description' => 'Optional date: today, tomorrow, yesterday, or YYYY-MM-DD.',
                    ],
                    'status' => [
                        'type' => 'string',
                        'enum' => ['upcoming', 'live', 'finished'],
                        'description' => 'Optional match status filter.',
                    ],
                    'league' => [
                        'type' => 'string',
                        'description' => 'Optional league or competition name filter (partial match supported).',
                    ],
                    'team' => [
                        'type' => 'string',
                        'description' => 'Optional team or player name filter (partial case-insensitive match on home_team or away_team).',
                    ],
                    'limit' => [
                        'type' => 'integer',
                        'minimum' => 1,
                        'maximum' => 50,
                        'default' => 20,
                        'description' => 'Maximum number of matches to return (1-50, default 20).',
                    ],
                ],
            ],
            'annotations' => [
                'readOnlyHint' => true,
                'destructiveHint' => false,
                'idempotentHint' => true,
                'openWorldHint' => true,
            ],
        ],
    ];
}

if ($rpcMethod === 'initialize') {
    $reqVer = isset($params['protocolVersion']) && is_string($params['protocolVersion']) ? $params['protocolVersion'] : TVE_MCP_VERSIONS[0];
    $ver = in_array($reqVer, TVE_MCP_VERSIONS, true) ? $reqVer : TVE_MCP_VERSIONS[0];
    tveRpcOk($id, [
        'protocolVersion' => $ver,
        'serverInfo' => ['name' => TVE_MCP_NAME, 'version' => TVE_MCP_VERSION],
        'capabilities' => ['tools' => new stdClass()],
        'instructions' => TVE_MCP_INSTRUCTIONS,
    ]);
}

if ($rpcMethod === 'ping') {
    tveRpcOk($id, []);
}

if ($rpcMethod === 'tools/list') {
    tveRpcOk($id, ['tools' => tveMcpTools()]);
}

if ($rpcMethod === 'tools/call') {
    $toolName = isset($params['name']) && is_string($params['name']) ? $params['name'] : '';
    $args = isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : [];

    if ($toolName === 'list_sports') {
        $data = tveFetchJson('https://tvevents.org/api/v1/sports');
        if ($data === null) {
            tveRpcOk($id, [
                'isError' => true,
                'content' => [['type' => 'text', 'text' => 'Failed to fetch sports list from TVEvents API.']],
            ]);
        }
        tveRpcOk($id, [
            'structuredContent' => $data,
            'content' => [['type' => 'text', 'text' => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]],
        ]);
    }

    if ($toolName === 'list_matches') {
        $limit = isset($args['limit']) ? max(1, min(50, (int)$args['limit'])) : 20;
        $teamFilter = isset($args['team']) ? trim((string)$args['team']) : '';

        $qs = [];
        foreach (['sport', 'date', 'status', 'league'] as $k) {
            if (isset($args[$k]) && trim((string)$args[$k]) !== '') {
                $qs[$k] = trim((string)$args[$k]);
            }
        }
        // Fetch more if filtering by team client-side
        $qs['limit'] = $teamFilter !== '' ? 200 : $limit;

        $apiUrl = 'https://tvevents.org/api/v1/matches' . (!empty($qs) ? ('?' . http_build_query($qs)) : '');
        $data = tveFetchJson($apiUrl);
        if ($data === null) {
            tveRpcOk($id, [
                'isError' => true,
                'content' => [['type' => 'text', 'text' => 'Failed to fetch matches from TVEvents API.']],
            ]);
        }

        $matches = isset($data['matches']) && is_array($data['matches']) ? $data['matches'] : [];
        if ($teamFilter !== '') {
            $needle = mb_strtolower($teamFilter, 'UTF-8');
            $matches = array_values(array_filter($matches, static function ($m) use ($needle): bool {
                $h = mb_strtolower((string)($m['home_team'] ?? ''), 'UTF-8');
                $a = mb_strtolower((string)($m['away_team'] ?? ''), 'UTF-8');
                return strpos($h, $needle) !== false || strpos($a, $needle) !== false;
            }));
            $matches = array_slice($matches, 0, $limit);
        }

        $payload = [
            'source' => 'https://tvevents.org/',
            'docs_url' => 'https://tvevents.org/sports-api.php',
            'returned' => count($matches),
            'matches' => $matches,
        ];
        tveRpcOk($id, [
            'structuredContent' => $payload,
            'content' => [['type' => 'text', 'text' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]],
        ]);
    }

    tveRpcErr($id, -32602, 'Unknown tool: ' . $toolName);
}

tveRpcErr($id, -32601, 'Method not found: ' . $rpcMethod);
