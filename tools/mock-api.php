<?php
// Nachbildung von POST /api/v1/llm/chat für Entwicklung und Lasttest.
// Start: PHP_CLI_SERVER_WORKERS=12 php -S 127.0.0.1:8099 tools/mock-api.php
declare(strict_types=1);

header('Content-Type: application/json');
if ($_SERVER['REQUEST_URI'] === '/api/v1/llm/models' && !empty($_SERVER['HTTP_X_CLIENT_ID'])) {
    exit('{"success":true,"data":[{"modelName":"gpt-4o","outputTokenLimit":16384}]}');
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
