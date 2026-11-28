<?php

// Fake Ollama /api/chat. Checks the request shape the extension must send and answers
// with a fenced transcription, like the real model sometimes does.

$request = json_decode(file_get_contents('php://input'), true);
$image = base64_decode($request['messages'][0]['images'][0] ?? '', true);

$ok = $_SERVER['REQUEST_URI'] === '/api/chat'
    && $request['think'] === false
    && $request['stream'] === false
    && $image !== false
    && str_starts_with($image, "\x89PNG");

header('Content-Type: application/json');

if (!$ok) {
    http_response_code(400);
    echo json_encode(['error' => 'stub: unexpected request']);

    return;
}

[$width, $height] = getimagesize('data://image/png;base64,'.base64_encode($image));

echo json_encode([
    'message' => ['role' => 'assistant', 'content' => "```markdown\n# Naskenovaný doklad\n\nslonodokument {$width}x{$height}\n```"],
    'done_reason' => 'stop',
]);
