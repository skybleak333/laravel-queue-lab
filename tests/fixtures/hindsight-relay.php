<?php

// Relay only async retain for the synthetic bank made by the test.
$path = '/v1/default/banks/'.getenv('LAB_HINDSIGHT_BANK').'/memories';
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $_SERVER['REQUEST_URI'] !== $path) {
    http_response_code(404);

    return true;
}

$upstream = getenv('LAB_HINDSIGHT_UPSTREAM');
if (! is_string($upstream) || ! preg_match('~^http://127\.0\.0\.1:[1-9][0-9]{0,4}$~D', $upstream)) {
    http_response_code(500);

    return true;
}

$request = json_decode(file_get_contents('php://input'), true, flags: JSON_THROW_ON_ERROR);
$workerId = $request['operation_id'] ?? null;
if (($request['async'] ?? null) !== true || ! is_string($workerId)) {
    http_response_code(422);

    return true;
}

if (getenv('LAB_HINDSIGHT_OMIT_OPERATION_ID') === '1') {
    unset($request['operation_id']);
}

$upstreamRequest = curl_init($upstream.$path);
curl_setopt_array($upstreamRequest, [
    CURLOPT_POSTFIELDS => json_encode($request, JSON_THROW_ON_ERROR),
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 5,
]);
$body = curl_exec($upstreamRequest);
$status = curl_getinfo($upstreamRequest, CURLINFO_RESPONSE_CODE);
if (! is_string($body) || $status < 200 || $status >= 300) {
    http_response_code($status >= 400 ? $status : 502);
    echo is_string($body) ? $body : curl_error($upstreamRequest);

    return true;
}

$receipt = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
$log = getenv('LAB_HINDSIGHT_RELAY_LOG');
$loseReceipt = getenv('LAB_HINDSIGHT_KEEP_RECEIPTS') !== '1' && ! is_file($log);
file_put_contents($log, json_encode([
    'worker_id' => $workerId,
    'forwarded_id' => $request['operation_id'] ?? null,
    'accepted_id' => $receipt['operation_id'] ?? null,
    'receipt_lost' => $loseReceipt,
], JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX);

$release = getenv('LAB_HINDSIGHT_RELEASE_RECEIPT');
if ($loseReceipt && is_string($release) && $release !== '') {
    $deadline = microtime(true) + 8;
    while (! is_file($release) && microtime(true) < $deadline) {
        usleep(20_000);
        clearstatcache(true, $release);
    }

    return true;
}

http_response_code($status);
header('Content-Type: application/json');
header('Content-Length: '.strlen($body));
// Hindsight has accepted the append. Laravel sees only a truncated HTTP response.
echo $loseReceipt ? substr($body, 0, 1) : $body;

return true;
