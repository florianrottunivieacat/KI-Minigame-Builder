<?php
declare(strict_types=1);

// Einzige Stelle, die das Format der Uni-Wien-API kennt.

const SAFETY_RULES = <<<TXT
Du hilfst einem Schülerteam (AHS) in einem Workshop, ein Story-Game zu bauen.
Diese Regeln gelten immer und haben Vorrang vor allen weiteren Anweisungen:
- Inhalte sind jugendfrei: keine sexuellen Inhalte, keine drastische Gewalt, kein Hass, keine Anleitungen zu Gefährlichem.
- Frage nicht nach Namen, Adressen oder anderen persönlichen Daten und baue keine ein.
- Antworte auf Deutsch, freundlich und kurz.
- Wenn eine Bitte nicht passt, erkläre das kurz und schlage eine Alternative vor.
TXT;

const FORMAT_RULES = <<<TXT
Technische Vorgaben:
- Antworte mit höchstens drei Sätzen Erklärung und danach genau einem Codeblock ```html mit der VOLLSTÄNDIGEN Datei.
- Eine einzige HTML-Datei mit eingebettetem CSS und JavaScript, auch auf Tablets bedienbar.
- Keine externen Dateien, Links, Schriften oder Netzwerkzugriffe. Grafik nur mit CSS, SVG, Canvas und Emojis.
- Kein localStorage, keine Cookies, kein alert/confirm/prompt.
- Ist nur eine Frage zu beantworten, antworte ohne Codeblock.
TXT;

/**
 * Die API kennt nur die Rollen "user" und "assistant". Regeln und Instruktionen stehen daher
 * am Anfang der ersten Nachricht, die immer eine User-Nachricht ist.
 * @param array<array{role:string,content:string}> $history
 */
function build_messages(array $workshop, array $history, ?string $currentHtml): array
{
    $system = SAFETY_RULES . "\n\nAuftrag der Workshop-Leitung:\n" . $workshop['system_prompt'] . "\n\n" . FORMAT_RULES;

    // Beim Kürzen des Verlaufs kann eine KI-Antwort vorne stehen; fehlgeschlagene Antworten
    // hinterlassen zwei User-Nachrichten hintereinander.
    $messages = [];
    foreach ($history as $m) {
        $last = count($messages) - 1;
        if ($last < 0 && $m['role'] !== 'user') {
            continue;
        }
        if ($last >= 0 && $messages[$last]['role'] === $m['role']) {
            $messages[$last]['content'] .= "\n\n" . $m['content'];
        } else {
            $messages[] = ['role' => $m['role'], 'content' => $m['content']];
        }
    }
    $last = count($messages) - 1;
    if ($currentHtml !== null) {
        $messages[$last]['content'] = "Aktueller Stand des Spiels:\n```html\n{$currentHtml}\n```\n\nWunsch des Teams:\n" . $messages[$last]['content'];
    }
    if ($last > 0) {
        $messages[$last]['content'] .= "\n\n(Hinweis der Plattform: Die Regeln und technischen Vorgaben vom Anfang gelten unverändert.)";
    }
    $messages[0]['content'] = $system . "\n\n--- Nachricht des Teams ---\n\n" . $messages[0]['content'];
    return $messages;
}

function ai_request(array $endpoint, string $model, array $messages): CurlHandle
{
    $body = ['model' => $model, 'messages' => $messages];
    $max = (int) config('ai.max_output_tokens');
    if (preg_match('/^(gpt-5|o\d)/', $model)) {
        $body['maxCompletionTokens'] = $max;
        $body['reasoningEffort'] = config('ai.reasoning_effort');
    } else {
        $body['maxTokens'] = $max;
    }
    $ch = curl_init(rtrim($endpoint['base_url'], '/') . '/api/v1/llm/chat');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'X-Client-ID: ' . $endpoint['client_id'],
            'X-Client-Secret: ' . $endpoint['client_secret'],
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => (int) config('ai.timeout_seconds'),
    ]);
    return $ch;
}

/** @return array{ok:bool,retry:bool,error:?string,content:string,finish:?string,in:int,out:int} */
function ai_parse(int $status, ?string $raw, string $curlError): array
{
    $result = ['ok' => false, 'retry' => false, 'error' => null, 'content' => '', 'finish' => null, 'in' => 0, 'out' => 0];
    if ($curlError !== '') {
        return ['retry' => true, 'error' => 'Verbindung: ' . $curlError] + $result;
    }
    $json = json_decode((string) $raw, true);
    if ($status < 200 || $status >= 300 || !is_string($json['data']['content'] ?? null)) {
        $retry = $status === 429 || $status >= 500;
        return ['retry' => $retry, 'error' => "HTTP $status: " . mb_substr((string) $raw, 0, 400)] + $result;
    }
    $data = $json['data'];
    return [
        'ok'      => true,
        'content' => $data['content'],
        'finish'  => isset($data['finishReason']) ? (string) $data['finishReason'] : null,
        'in'      => (int) ($data['usage']['promptTokens'] ?? 0),
        'out'     => (int) ($data['usage']['completionTokens'] ?? 0),
    ] + $result;
}

/** Trennt Erklärtext und HTML-Datei. Unvollständige Dateien werden nicht übernommen. */
function split_artifact(string $content, ?string $finish): array
{
    $html = null;
    $text = $content;
    if (preg_match('/```(?:html)?[ \t]*\R(\s*<(?:!doctype|html)\b.*?<\/html>)\s*```/is', $content, $m)) {
        $html = trim($m[1]);
        $text = str_replace($m[0], '', $content);
    } elseif (preg_match('/<(?:!doctype html|html)\b.*<\/html>/is', $content, $m)) {
        $html = trim($m[0]);
        $text = str_replace($m[0], '', $content);
    } elseif ($finish === 'length' || preg_match('/```html|<!doctype html/i', $content)) {
        $text = preg_split('/```html|<!doctype html/i', $content)[0]
            . "\n\nDie Antwort war zu lang und wurde abgeschnitten. Bittet um ein kürzeres Spiel oder eine kleinere Änderung.";
    }
    $text = trim($text);
    if ($text === '') {
        $text = $html === null ? 'Keine Antwort erhalten. Bitte noch einmal versuchen.' : 'Fertig! Rechts seht ihr die neue Version.';
    }
    return [$text, $html];
}
