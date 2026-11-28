<?php

// Fake Ollama. /api/chat checks the request shape the extension must send and answers
// with a fenced transcription, like the real model sometimes does. Until /api/pull has
// been called it answers 404 "model not found", like a fresh Ollama volume.

const PULLED = '/tmp/stub-model-pulled';

$request = json_decode(file_get_contents('php://input'), true);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_URI'] === '/api/tags') {
    echo json_encode(['models' => []]); // what the admin stats see: nothing "pulled" here

    return;
}

if ($_SERVER['REQUEST_URI'] === '/api/pull') {
    touch(PULLED);
    echo json_encode(['status' => 'success']);

    return;
}

if (!file_exists(PULLED)) {
    http_response_code(404);
    echo json_encode(['error' => "model '{$request['model']}' not found"]);

    return;
}

$image = base64_decode($request['messages'][0]['images'][0] ?? '', true);

$ok = $_SERVER['REQUEST_URI'] === '/api/chat'
    && $request['think'] === false
    && $request['stream'] === false
    && $image !== false
    && str_starts_with($image, "\x89PNG");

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
