<?php

declare(strict_types=1);

if ($_SERVER['REQUEST_METHOD'] === 'GET' && $_SERVER['REQUEST_URI'] === '/health') {
    header('Content-Type: text/plain');
    echo 'upload-resource-fixture';

    return;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $_SERVER['REQUEST_URI'] !== '/v1/default/knowledge-banks/manuals/files/ingest') {
    http_response_code(404);

    return;
}

$file = $_FILES['files'] ?? null;

if ($file === null || $file['error'] !== UPLOAD_ERR_OK) {
    http_response_code(400);
    echo '{"detail":"Synthetic upload missing or incomplete"}';

    return;
}

header('Content-Type: application/json');
header('X-Upload-Sha256: ' . hash_file('sha256', $file['tmp_name']));
header('X-Upload-Size: ' . filesize($file['tmp_name']));
http_response_code(202);
echo '{"document_ids":["manual"],"operation_ids":["operation"],"unchanged_document_ids":[]}';
