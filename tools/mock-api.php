<?php
// Nachbildung von POST /api/v1/llm/chat für Entwicklung und Lasttest.
// Start: PHP_CLI_SERVER_WORKERS=12 php -S 127.0.0.1:8099 tools/mock-api.php
declare(strict_types=1);

header('Content-Type: application/json');
if ($_SERVER['REQUEST_URI'] === '/api/v1/llm/models' && !empty($_SERVER['HTTP_X_CLIENT_ID'])) {
    exit('{"success":true,"data":[{"modelName":"gpt-4o","costs":[{"cost":0.00275,"costType":"input_tokens"},{"cost":0.011,"costType":"output_tokens"},{"cost":0.0055,"costType":"input_tokens"},{"cost":0.022,"costType":"output_tokens"},{"cost":0.0025,"costType":"per_tool_call"}],"outputTokenLimit":16384}]}');
}
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$store = (getenv('MOCK_DIR') ?: sys_get_temp_dir()) . '/mock-tai-' . md5((string) ($_SERVER['HTTP_X_CLIENT_ID'] ?? '')) . '.json';
if (str_starts_with($path, '/api/v1/tailored-ai')) { // Nachbildung von Tailored AI (Anlegen, Lesen, Ändern, Löschen)
    if (empty($_SERVER['HTTP_X_CLIENT_ID'])) { http_response_code(401); exit('{"success":false}'); }
    if ($_SERVER['HTTP_X_CLIENT_ID'] === getenv('MOCK_NO_TAI_CLIENT')) { http_response_code(403); exit('{"success":false,"message":"missing USE_API_TAILORED_AI"}'); }
    $all = is_file($store) ? json_decode(file_get_contents($store), true) : [];
    $id = trim(substr($path, strlen('/api/v1/tailored-ai')), '/');
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $limits = ['name' => 50, 'summary' => 100, 'systemPrompt' => 2000];
    $invalid = function (bool $needAll) use ($in, $limits): bool {
        foreach ($limits as $k => $max) {
            if (isset($in[$k]) ? (!is_string($in[$k]) || mb_strlen($in[$k]) > $max) : $needAll) { return true; }
        }
        return false;
    };
    $m = $_SERVER['REQUEST_METHOD'];
    if ($m === 'POST' && $id === '') {
        if ($invalid(true)) { http_response_code(400); exit('{"success":false,"message":"validation"}'); }
        $new = ['id' => bin2hex(random_bytes(8)), 'name' => $in['name'], 'summary' => $in['summary'], 'systemPrompt' => $in['systemPrompt'], 'knowledgeBases' => []];
        $all[$new['id']] = $new;
        file_put_contents($store, json_encode($all));
        http_response_code(201); exit(json_encode(['data' => $new]));
    }
    if ($m === 'GET' && $id === '') { exit(json_encode(['data' => array_values($all)])); }
    if (!isset($all[$id])) { http_response_code(404); exit('{"success":false,"message":"not found"}'); }
    if ($m === 'GET') { exit(json_encode(['data' => $all[$id]])); }
    if ($m === 'PUT') {
        if ($invalid(false)) { http_response_code(400); exit('{"success":false,"message":"validation"}'); }
        $all[$id] = array_intersect_key($in, $limits) + $all[$id];
        file_put_contents($store, json_encode($all));
        exit(json_encode(['data' => $all[$id]]));
    }
    if ($m === 'DELETE') { unset($all[$id]); file_put_contents($store, json_encode($all)); exit('{"success":true}'); }
    http_response_code(405); exit('{}');
}
if ($_SERVER['REQUEST_URI'] !== '/api/v1/llm/chat' || empty($_SERVER['HTTP_X_CLIENT_ID']) || empty($_SERVER['HTTP_X_CLIENT_SECRET'])) {
    http_response_code(401);
    exit('{"success":false,"message":"unauthorized"}');
}
// Zum Testen eines Ausfalls: MOCK_FAIL_CLIENT=<client_id> lehnt diesen Zugang ab.
if ($_SERVER['HTTP_X_CLIENT_ID'] === getenv('MOCK_FAIL_CLIENT')) {
    http_response_code(403);
    exit('{"success":false,"message":"cost limit reached"}');
}
$body = json_decode(file_get_contents('php://input'), true);
$messages = $body['messages'] ?? [];
foreach ($messages as $m) { // wie die echte API: keine Rolle "system"
    if (!in_array($m['role'] ?? '', ['user', 'assistant'], true)) {
        http_response_code(400);
        exit('{"success":false,"message":"role: Input should be \'user\' or \'assistant\'"}');
    }
}
$tai = null;
if (isset($body['tailoredAiId'])) { // wie die echte API: Systemprompt der Tailored AI wird angewendet, unbekannte ID gibt 404
    $all = is_file($store) ? json_decode(file_get_contents($store), true) : [];
    $tai = $all[$body['tailoredAiId']] ?? null;
    if ($tai === null) { http_response_code(404); exit('{"success":false,"message":"Tailored AI not found"}'); }
}
file_put_contents((getenv('MOCK_DIR') ?: sys_get_temp_dir()) . '/mock-chat.log', json_encode([
    'client' => $_SERVER['HTTP_X_CLIENT_ID'], 'tai' => $body['tailoredAiId'] ?? null, 'sys' => $tai['systemPrompt'] ?? null,
    'first' => mb_substr($messages[0]['content'] ?? '', 0, 60)], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
$last = end($messages)['content'] ?? '';
$parts = explode("Wunsch des Teams:\n", $last);
$wish = htmlspecialchars(mb_substr(end($parts), 0, 120));
sleep((int) (getenv('MOCK_DELAY') ?: 3));

$html = <<<HTML
<!doctype html>
<html lang="de"><head><meta charset="utf-8"><title>Mock-Spiel</title>
<style>body{font-family:system-ui;text-align:center;padding:2rem;background:#101830;color:#fff}button{font-size:1.1rem;margin:.3rem;padding:.6rem 1rem}</style></head>
<body><h1>🚀 Testspiel</h1><p>Wunsch: {$wish}</p><p id="s">Ihr steht vor einer Luke.</p>
<button onclick="go('Ein freundlicher Roboter winkt.')">Öffnen</button><button onclick="go('Ihr hört ein Piepsen.')">Warten</button>
<script>function go(t){document.getElementById('s').textContent=t}</script></body></html>
HTML;

echo json_encode([
    'success' => true,
    'data' => [
        'model' => $body['model'] ?? 'mock', 'role' => 'assistant', 'finishReason' => 'stop',
        'content' => "Hier ist euer Testspiel. Was soll hinter der Luke passieren?\n\n```html\n{$html}\n```",
        'usage' => ['promptTokens' => 500, 'completionTokens' => 300, 'totalTokens' => 800],
    ],
]);
